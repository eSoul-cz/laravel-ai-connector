<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Catalogue;

use App\Application\Dto\Catalogue\AppliedChange;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Applies a pending change to its product: every entry is written (the texts in their language only, the collections) or none, and the
 * change records who decided and when. Refused when it is not pending any more, when the product is gone, when the shop no longer holds what
 * an entry was based on (nothing is applied: discard it and ask for a new proposal), and for staff without the permission `catalog:manage-products`.
 *
 * @implements CommandInterface<AppliedChange>
 *
 * `revision` is the revision of the change the person was shown (`PendingChangeView::$revision`): a change that was modified since is refused
 * (`PendingChangeModified`), so only what the person reviewed is applied.
 */
final readonly class ApplyPendingChangeCommand implements CommandInterface
{
    public function __construct(
        public Authenticatable $actor,
        public int $changeId,
        public int $revision,
    ) {}
}
