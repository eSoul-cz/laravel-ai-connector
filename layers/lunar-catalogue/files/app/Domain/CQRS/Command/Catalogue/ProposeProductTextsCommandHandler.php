<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Catalogue;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Application\Dto\Catalogue\ProposalResult;
use App\Domain\Catalogue\ChangeEntry;
use App\Domain\Catalogue\ChangeKind;
use App\Domain\Catalogue\InvalidCatalogueChange;
use App\Domain\Catalogue\ProductField;
use App\Domain\Catalogue\TextCleaner;
use App\Domain\CQRS\Catalogue\AttributeTexts;
use App\Domain\CQRS\Catalogue\CatalogueAccess;
use App\Domain\CQRS\Catalogue\ChangeAuthor;
use App\Domain\CQRS\Catalogue\PendingChangeWriter;
use App\Domain\CQRS\Catalogue\ProductFields;
use App\Domain\CQRS\Catalogue\ProductLookup;
use App\Domain\CQRS\Catalogue\ProductVersion;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Database\ConnectionInterface;
use LogicException;

#[HandlesCommand(ProposeProductTextsCommand::class)]
final readonly class ProposeProductTextsCommandHandler implements CommandHandlerInterface
{
    /** A deadlock between two first proposals for one product is retried: it can only be retried by the outermost transaction. */
    private const int ATTEMPTS = 3;

    public function __construct(
        private ConnectionInterface $db,
        private ConnectorPrincipalPolicy $principals,
        private PendingChangeWriter $writer,
    ) {}

    /**
     * @throws InvalidCatalogueChange every problem at once; nothing was recorded
     */
    public function handle(CommandInterface $command): ProposalResult
    {
        if ( ! $command instanceof ProposeProductTextsCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        CatalogueAccess::assertMayManage($command->author);

        if ($command->texts === []) {
            throw new InvalidCatalogueChange(['Nothing to propose: send at least one text.']);
        }

        $author = ChangeAuthor::of($command->author, $this->principals, $command->assistant);

        return $this->db->transaction(function () use ($command, $author): ProposalResult {
            $product = ProductLookup::product($command->productId);
            ProductVersion::assertCurrent($product, $command->version);
            $type = ProductLookup::typeOf($product);
            $language = ProductLookup::language($command->language);
            $problems = [];
            $entries = [];

            foreach ($command->texts as $name => $text) {
                $field = ProductField::tryFrom((string) $name);
                $handle = $field === null ? null : ProductFields::handle($field);

                if ($field === null || $handle === null) {
                    $problems[] = "The text {$name} is not one an assistant proposes here.";

                    continue;
                }

                $attribute = ProductFields::attributeFor($type, $field);

                if ($attribute === null) {
                    $problems[] = "Products of the type {$type->name} have no translated text attribute {$handle} for {$name}.";

                    continue;
                }

                if ( ! AttributeTexts::isTranslatable($product, $handle)) {
                    $problems[] = "The attribute {$handle} of this product is not a text per language, so {$name} is not proposed for it.";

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

                $entries[] = new ChangeEntry(
                    ChangeKind::Text,
                    $field,
                    $handle,
                    $language,
                    AttributeTexts::get($product, $handle, $language),
                    $clean,
                    $author->provider,
                    $author->id,
                    $author->name,
                    $author->assistant,
                    now()->toIso8601String(),
                );
            }

            if ($problems !== []) {
                throw new InvalidCatalogueChange($problems);
            }

            return $this->writer->record($product->id, $entries, $author);
        }, self::ATTEMPTS);
    }
}
