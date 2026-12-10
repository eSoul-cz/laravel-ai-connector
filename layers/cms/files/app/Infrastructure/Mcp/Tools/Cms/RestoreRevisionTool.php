<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Cms;

use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\PageRevisionNotRestorable;
use App\Domain\Cms\RevisionSource;
use App\Domain\CQRS\Command\Cms\RestorePageRevisionCommand;
use App\Domain\CQRS\Query\Cms\GetPageRevisionQuery;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('restore_revision')]
#[Title('Propose going back to an earlier revision')]
#[Description('Proposes the title, address (slug), description and blocks of an earlier revision of a page as its pending revision. It is always a proposal that a person accepts or rejects in the admin, never a write to the live page, whether the page is published or not; the history is kept. It is refused for a deleted page, for a revision that still waits for approval, when the content no longer matches the block types, or when it would move the address of a published page.')]
final class RestoreRevisionTool extends CmsTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'revision_id' => $schema->integer()->description('Id of the revision, from list_revisions.')->required(),
        ];
    }

    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Propose;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        if (($refused = $this->refuseUnknownArguments($request, ['revision_id'])) instanceof Response) {
            return $refused;
        }

        $request->validate(['revision_id' => ['required', 'integer', 'min:1']]);
        $revisionId = $request->integer('revision_id');

        if (QueryBus::execute(new GetPageRevisionQuery($revisionId)) === null) {
            return Response::error('There is no revision with this id. Use list_revisions for the ids.');
        }

        try {
            $saved = CommandBus::dispatch(new RestorePageRevisionCommand($revisionId, RevisionSource::Assistant, $this->author($user), $this->assistantName($user)));
        } catch (InvalidPageContent $invalid) {
            return $this->refusedContent($invalid);
        } catch (PageRevisionNotRestorable $blocked) {
            return Response::error('Nothing was saved. ' . $this->problemText($blocked->problem));
        }

        $this->touched('page', $saved->pageId);
        $this->touched('revision', $revisionId);

        if ($saved->revisionId !== null) {
            $this->touched('revision', $saved->revisionId);
        }

        return Response::structured([
            'page_id' => $saved->pageId,
            'revision_id' => $saved->revisionId,
            'pending' => $saved->pending,
            'note' => $saved->revisionId === null
                ? 'No change: the page already has the content of this revision, so nothing was recorded.'
                : 'Proposed. The live page is unchanged: a person accepts or rejects the restore in the admin.',
        ]);
    }
}
