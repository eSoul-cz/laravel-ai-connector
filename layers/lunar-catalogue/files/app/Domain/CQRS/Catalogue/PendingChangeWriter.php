<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Catalogue;

use App\Application\Dto\Catalogue\ProposalResult;
use App\Domain\Catalogue\ChangeEntry;
use App\Domain\Catalogue\PendingChangeStatus;
use App\Infrastructure\Models\CataloguePendingChange;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Puts the entries of a proposal into the open pending change of the product, and opens one when there is none: a product has one open
 * change, and a later proposal is merged into it. An entry for a field and language that is there is replaced (it is based on what the
 * shop holds now); an entry that equals what the shop holds is nothing to propose, so it withdraws the earlier entry of its key; when
 * nothing is left, the change is withdrawn altogether. Nothing here touches the product.
 */
final readonly class PendingChangeWriter
{
    public function __construct(private ConnectionInterface $db) {}

    /** @param  list<ChangeEntry>  $entries */
    public function record(int $productId, array $entries, ChangeAuthor $author): ProposalResult
    {
        try {
            return $this->db->transaction(fn (): ProposalResult => $this->merge($productId, $entries, $author));
        } catch (UniqueConstraintViolationException) {
            // Another proposal opened the change of this product between our read and our insert: merge into that one.
            return $this->db->transaction(fn (): ProposalResult => $this->merge($productId, $entries, $author));
        }
    }

    /** @param  list<ChangeEntry>  $entries */
    private function merge(int $productId, array $entries, ChangeAuthor $author): ProposalResult
    {
        $change = CataloguePendingChange::query()->where('open_product_id', $productId)->lockForUpdate()->first();
        $stored = $change instanceof CataloguePendingChange ? $change->changes : [];
        $proposed = [];
        $unchanged = [];

        foreach ($entries as $entry) {
            $key = $entry->key();

            if ($entry->alreadyHolds($entry->from)) {
                unset($stored[$key]);
                $unchanged[] = $key;

                continue;
            }

            $stored[$key] = $entry->toArray();
            $proposed[] = $key;
        }

        if ($stored === []) {
            // Everything proposed is what the shop holds: an open change that was only this is withdrawn.
            $change?->forceFill(['status' => PendingChangeStatus::Discarded, 'open_product_id' => null, 'changes' => [], 'revision' => $change->revision + 1, 'decided_at' => now()])->save();

            return new ProposalResult($productId, null, [], $unchanged);
        }

        if ($change instanceof CataloguePendingChange) {
            $change->forceFill(['changes' => $stored, 'revision' => $change->revision + 1])->save();
        } else {
            $change = new CataloguePendingChange();
            $change->forceFill([
                'product_id' => $productId,
                'open_product_id' => $productId,
                'status' => PendingChangeStatus::Pending,
                'changes' => $stored,
                'revision' => 1,
                'author_provider' => $author->provider,
                'author_id' => $author->id,
                'author_name' => $author->name,
                'assistant' => $author->assistant,
            ])->save();
        }

        return new ProposalResult($productId, $change->id, $proposed, $unchanged);
    }
}
