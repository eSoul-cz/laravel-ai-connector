<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Catalogue;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Application\Dto\Catalogue\ProposalResult;
use App\Domain\Catalogue\ChangeEntry;
use App\Domain\Catalogue\ChangeKind;
use App\Domain\Catalogue\InvalidCatalogueChange;
use App\Domain\CQRS\Catalogue\CatalogueAccess;
use App\Domain\CQRS\Catalogue\ChangeAuthor;
use App\Domain\CQRS\Catalogue\LiveValues;
use App\Domain\CQRS\Catalogue\PendingChangeWriter;
use App\Domain\CQRS\Catalogue\ProductLookup;
use App\Domain\CQRS\Catalogue\ProductVersion;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Database\ConnectionInterface;
use LogicException;

#[HandlesCommand(ProposeProductCollectionsCommand::class)]
final readonly class ProposeProductCollectionsCommandHandler implements CommandHandlerInterface
{
    /** A deadlock between two first proposals for one product is retried: it can only be retried by the outermost transaction. */
    private const int ATTEMPTS = 3;

    public function __construct(
        private ConnectionInterface $db,
        private ConnectorPrincipalPolicy $principals,
        private PendingChangeWriter $writer,
    ) {}

    /**
     * @throws InvalidCatalogueChange
     */
    public function handle(CommandInterface $command): ProposalResult
    {
        if ( ! $command instanceof ProposeProductCollectionsCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        CatalogueAccess::assertMayManage($command->author);

        $author = ChangeAuthor::of($command->author, $this->principals, $command->assistant);

        return $this->db->transaction(function () use ($command, $author): ProposalResult {
            $product = ProductLookup::product($command->productId);
            ProductVersion::assertCurrent($product, $command->version);
            $ids = ProductLookup::collectionIds($command->collectionIds);

            return $this->writer->record($product->id, [new ChangeEntry(
                ChangeKind::Collections,
                null,
                null,
                null,
                LiveValues::collectionIds($product),
                $ids,
                $author->provider,
                $author->id,
                $author->name,
                $author->assistant,
                now()->toIso8601String(),
            )], $author);
        }, self::ATTEMPTS);
    }
}
