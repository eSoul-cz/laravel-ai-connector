<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Catalogue;

use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\Catalogue\InvalidCatalogueChange;
use App\Domain\Catalogue\ProductField;
use App\Domain\CQRS\Catalogue\ProductFields;
use App\Domain\CQRS\Command\Catalogue\ProposeProductTextsCommand;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('propose_product_texts')]
#[Title('Propose the texts of a product')]
#[Description('Proposes new texts for an existing product in one language: the name, the description and the SEO title and description, any of them (the input lists the ones this shop offers). The change is stored in the pending change of the product, together with earlier proposals for other fields or languages; the shop is unchanged until a person applies it in the admin panel. A later proposal for the same field and language replaces the earlier one. Send the `version` that get_product returned for the product (a proposal for a product that changed since you read it is refused). Send only what changes; other languages stay as they are. Prices, stock, images and the status are not accepted. Every problem is reported, with nothing saved.')]
final class ProposeProductTextsTool extends CatalogueTool
{
    public function schema(JsonSchema $schema): array
    {
        $texts = [
            ProductField::Name->value => 'New name, at most ' . ProductField::Name->maxLength() . ' characters.',
            ProductField::Description->value => 'New description, at most ' . ProductField::Description->maxLength() . ' characters: plain text (a blank line starts a paragraph) or simple HTML (p, br, strong, em, ul, ol, li, h2 to h4, a with an href); anything else is removed. An empty text clears the description in this language.',
            ProductField::SeoTitle->value => 'New SEO title, about 50 to 60 characters, at most ' . ProductField::SeoTitle->maxLength() . '.',
            ProductField::SeoDescription->value => 'New SEO description (the snippet in search results), about 150 to 160 characters, at most ' . ProductField::SeoDescription->maxLength() . '.',
        ];
        $input = [
            'product_id' => $schema->integer()->description('Id of the product, from list_products.')->required(),
            'version' => $schema->string()->description('The `version` that get_product returned. The proposal is refused when the product changed after you read it: read it again and propose again.')->required(),
            'language' => $schema->string()->description('Code of the language of the texts, from list_languages (default: the default language of the shop).'),
        ];

        foreach (ProductFields::offered() as $field) {
            $input[$field->value] = $schema->string()->description($texts[$field->value]);
        }

        return $input;
    }

    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Propose;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        $fields = array_map(static fn (ProductField $field): string => $field->value, ProductFields::offered());

        if (($refused = $this->refuseUnknownArguments($request, ['product_id', 'version', 'language', ...$fields])) instanceof Response) {
            return $refused;
        }

        $request->validate([
            'product_id' => ['required', 'integer', 'min:1'],
            'version' => ['required', 'string', 'max:64'],
            'language' => ['nullable', 'string', 'max:20'],
            ...array_fill_keys($fields, ['sometimes', 'string']),
        ]);
        $texts = [];

        foreach ($fields as $field) {
            if (array_key_exists($field, $request->all())) {
                $texts[$field] = $request->string($field)->toString();
            }
        }

        if ($texts === []) {
            return Response::error('Nothing to propose: send at least one of ' . implode(', ', $fields) . '.');
        }

        $language = $request->get('language');

        try {
            $result = CommandBus::dispatch(new ProposeProductTextsCommand($user, $this->assistantName($user), $request->integer('product_id'), $request->string('version')->toString(), is_string($language) ? $language : null, $texts));
        } catch (InvalidCatalogueChange $invalid) {
            return $this->refusedProposal($invalid);
        }

        $this->touched('product', $result->productId);

        if ($result->changeId !== null) {
            $this->touched('pending_change', $result->changeId);
        }

        return Response::structured([
            'product_id' => $result->productId,
            'pending_change_id' => $result->changeId,
            'proposed' => $result->proposed,
            'unchanged' => $result->unchanged,
            'note' => $result->proposed === []
                ? 'No change: the shop already has these texts, so nothing was recorded.'
                : 'Proposed. The shop is unchanged: a person applies the change in the admin panel.',
        ]);
    }
}
