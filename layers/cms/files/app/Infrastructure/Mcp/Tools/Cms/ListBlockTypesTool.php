<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Cms;

use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\CQRS\Query\Cms\ListBlockTypesQuery;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('list_block_types')]
#[Title('List block types')]
#[Description('Lists the block types a page may be built from, with the fields of each: kind, whether it is required, maximum length, allowed values, default and hint. A block is {"type": <name>, "data": {<fields>}}. Call it before create_draft_page or propose_page_revision to compose valid blocks. An image block can only point to an image that is already in the media library (images/<file>, as get_page shows it); an assistant cannot upload images.')]
final class ListBlockTypesTool extends CmsTool
{
    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Read;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        if (($refused = $this->refuseUnknownArguments($request, [])) instanceof Response) {
            return $refused;
        }

        return Response::structured([
            'block_types' => QueryBus::execute(new ListBlockTypesQuery())->describe(),
            'block_shape' => ['type' => 'name of a block type', 'data' => 'object with the fields of that type, and no others'],
        ]);
    }
}
