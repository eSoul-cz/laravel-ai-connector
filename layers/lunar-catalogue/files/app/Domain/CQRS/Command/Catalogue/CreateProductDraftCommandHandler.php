<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Catalogue;

use App\Application\Dto\Catalogue\DraftCreated;
use App\Domain\Catalogue\InvalidCatalogueChange;
use App\Domain\Catalogue\ProductField;
use App\Domain\Catalogue\TextCleaner;
use App\Domain\CQRS\Catalogue\AttributeTexts;
use App\Domain\CQRS\Catalogue\CatalogueAccess;
use App\Domain\CQRS\Catalogue\LunarModels;
use App\Domain\CQRS\Catalogue\ProductFields;
use App\Domain\CQRS\Catalogue\ProductLookup;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Database\ConnectionInterface;
use LogicException;
use Lunar\Admin\Events\ProductCollectionsUpdated;
use Lunar\Models\ProductVariant;
use Throwable;

#[HandlesCommand(CreateProductDraftCommand::class)]
final readonly class CreateProductDraftCommandHandler implements CommandHandlerInterface
{
    /** The status of a product nobody sees in the shop (Lunar's panel creates its products with it too). */
    public const string DRAFT = 'draft';

    public function __construct(private ConnectionInterface $db) {}

    /**
     * @throws InvalidCatalogueChange every problem at once; nothing was created
     */
    public function handle(CommandInterface $command): DraftCreated
    {
        if ( ! $command instanceof CreateProductDraftCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        CatalogueAccess::assertMayManage($command->author);

        if (ProductFields::handle(ProductField::Name) === null) {
            throw new LogicException('The catalogue has no attribute for the name of a product: set AI_CONNECTOR_CATALOGUE_NAME_ATTRIBUTE.');
        }

        $created = $this->db->transaction(function () use ($command): DraftCreated {
            $problems = [];
            $type = LunarModels::productType()::query()->with('mappedAttributes')->find($command->productTypeId);
            $taxClassExists = LunarModels::taxClass()::query()->whereKey($command->taxClassId)->exists();

            if ($type === null) {
                $problems[] = "There is no product type {$command->productTypeId}. Use list_product_types for the ids.";
            }

            if ( ! $taxClassExists) {
                $problems[] = "There is no tax class {$command->taxClassId}. Use list_product_types for the ids.";
            }

            $language = ProductLookup::language($command->language);
            $texts = [];

            foreach ($command->texts as $name => $text) {
                $field = ProductField::tryFrom((string) $name);
                $handle = $field === null ? null : ProductFields::handle($field);

                if ($field === null || $handle === null) {
                    $problems[] = "The text {$name} is not one an assistant sets here.";

                    continue;
                }

                $attribute = $type === null ? null : ProductFields::attributeFor($type, $field);

                if ($type !== null && $attribute === null) {
                    $problems[] = "Products of the type {$type->name} have no translated text attribute {$handle} for {$name}.";

                    continue;
                }

                if ($attribute === null) {
                    continue;
                }

                $clean = ProductFields::isRichText($attribute) ? TextCleaner::richText($text) : TextCleaner::plain($text);

                if ($field->isRequired() && $clean === '') {
                    $problems[] = "The {$name} cannot be empty.";

                    continue;
                }

                if (mb_strlen($clean) > $field->maxLength()) {
                    $problems[] = "The {$name} is longer than {$field->maxLength()} characters.";

                    continue;
                }

                if ($clean !== '') {
                    $texts[$handle] = $clean;
                }
            }

            if ( ! array_key_exists(ProductField::Name->value, $command->texts)) {
                $problems[] = 'A product needs a name.';
            }

            $collectionIds = [];

            try {
                $collectionIds = ProductLookup::collectionIds($command->collectionIds);
            } catch (InvalidCatalogueChange $invalid) {
                $problems = [...$problems, ...$invalid->problems];
            }

            if ($problems !== [] || $type === null) {
                throw new InvalidCatalogueChange($problems);
            }

            $class = LunarModels::product();
            $product = new $class(['product_type_id' => $type->id, 'status' => self::DRAFT]);

            foreach ($texts as $handle => $text) {
                AttributeTexts::put($product, $handle, $language, $text);
            }

            $product->save();

            // The panel's own creation does the same: a product has a variant, and the pages of the panel read it. It has no SKU (the
            // panel requires one, unique: a person sets it), no price and no stock: those are not the assistant's to set.
            $variant = $product->variants()->create(['tax_class_id' => $command->taxClassId, 'sku' => '']);
            $variantId = $variant instanceof ProductVariant ? $variant->id : throw new LogicException('The variant of the draft was not created.');

            if ($collectionIds !== []) {
                $product->collections()->attach($collectionIds);
            }

            return new DraftCreated($product->id, $variantId, $language);
        });

        if ($command->collectionIds !== []) {
            // The draft exists: a listener that fails (a search index that is down) is reported and does not turn the creation into a failure
            // that the assistant would repeat.
            try {
                ProductCollectionsUpdated::dispatch(ProductLookup::product($created->productId));
            } catch (Throwable $failure) {
                report($failure);
            }
        }

        return $created;
    }
}
