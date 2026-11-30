<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Catalogue;

use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\Catalogue\InvalidCatalogueChange;
use App\Domain\Catalogue\ProductField;
use App\Domain\CQRS\Catalogue\ProductFields;
use App\Domain\CQRS\Command\Catalogue\CreateProductDraftCommand;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('create_product_draft')]
#[Title('Create a draft product')]
#[Description('Creates a new product as a draft: nobody in the shop sees it until a person publishes it. It has to name its product type and its tax class (list_product_types shows both; nothing is guessed, ask the person when it is not clear), a name and, if you have them, the description, the SEO texts and the collections, in one language. The draft has one variant with the tax class and no SKU, price or stock: a person sets those, adds images and publishes it in the admin panel. Prices, stock, images and the status are not accepted. Every problem is reported, with nothing created.')]
final class CreateProductDraftTool extends CatalogueTool
{
    private const int MOST_COLLECTIONS = 100;

    public function schema(JsonSchema $schema): array
    {
        $input = [
            'name' => $schema->string()->description('The name of the product, at most ' . ProductField::Name->maxLength() . ' characters.')->required(),
            'product_type_id' => $schema->integer()->description('Id of the product type, from list_product_types.')->required(),
            'tax_class_id' => $schema->integer()->description('Id of the tax class, from list_product_types.')->required(),
            'language' => $schema->string()->description('Code of the language of the texts, from list_languages (default: the default language of the shop).'),
        ];
        $texts = [
            ProductField::Description->value => 'The description: plain text (a blank line starts a paragraph) or simple HTML (p, br, strong, em, ul, ol, li, h2 to h4, a with an href); anything else is removed. At most ' . ProductField::Description->maxLength() . ' characters.',
            ProductField::SeoTitle->value => 'The SEO title, about 50 to 60 characters, at most ' . ProductField::SeoTitle->maxLength() . '.',
            ProductField::SeoDescription->value => 'The SEO description, about 150 to 160 characters, at most ' . ProductField::SeoDescription->maxLength() . '.',
        ];

        foreach ($this->textFields() as $field) {
            $input[$field] = $schema->string()->description($texts[$field]);
        }

        $input['collection_ids'] = $schema->array()->items($schema->integer())->description('Ids of the collections the product belongs to, from list_collections: at most ' . self::MOST_COLLECTIONS . '.');

        return $input;
    }

    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Propose;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        $fields = $this->textFields();

        if (($refused = $this->refuseUnknownArguments($request, ['name', 'product_type_id', 'tax_class_id', 'language', ...$fields, 'collection_ids'])) instanceof Response) {
            return $refused;
        }

        $request->validate([
            'name' => ['required', 'string'],
            'product_type_id' => ['required', 'integer', 'min:1'],
            'tax_class_id' => ['required', 'integer', 'min:1'],
            'language' => ['nullable', 'string', 'max:20'],
            ...array_fill_keys($fields, ['sometimes', 'string']),
            'collection_ids' => ['sometimes', 'array', 'max:' . self::MOST_COLLECTIONS],
            'collection_ids.*' => ['integer', 'min:1'],
        ]);
        $texts = [ProductField::Name->value => $request->string('name')->toString()];

        foreach ($fields as $field) {
            if (array_key_exists($field, $request->all())) {
                $texts[$field] = $request->string($field)->toString();
            }
        }

        $language = $request->get('language');
        $ids = array_values(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, (array) $request->get('collection_ids', [])));

        try {
            $draft = CommandBus::dispatch(new CreateProductDraftCommand($user, $this->assistantName($user), $request->integer('product_type_id'), $request->integer('tax_class_id'), is_string($language) ? $language : null, $texts, $ids));
        } catch (InvalidCatalogueChange $invalid) {
            return $this->refusedProposal($invalid);
        }

        $this->touched('product', $draft->productId);

        return Response::structured([
            'product_id' => $draft->productId,
            'variant_id' => $draft->variantId,
            'status' => 'draft',
            'language' => $draft->language,
            'note' => 'Created as a draft: nobody in the shop sees it. A person sets its SKU, price and stock, adds images and publishes it in the admin panel.',
        ]);
    }

    /**
     * The optional texts the project offers.
     *
     * @return list<string>
     */
    private function textFields(): array
    {
        return array_values(array_filter(
            array_map(static fn (ProductField $field): string => $field->value, ProductFields::offered()),
            static fn (string $field): bool => $field !== ProductField::Name->value,
        ));
    }
}
