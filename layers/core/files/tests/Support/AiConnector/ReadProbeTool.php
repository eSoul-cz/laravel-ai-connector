<?php

declare(strict_types=1);

namespace Tests\Support\AiConnector;

use App\Domain\AiConnector\ConnectorEffect;
use App\Infrastructure\Mcp\Tools\ConnectorTool;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/** A tool of the tests (never of app/): a `read` tool that answers an error when asked to. */
#[Name('read-probe')]
#[Description('Test probe that reads something.')]
final class ReadProbeTool extends ConnectorTool
{
    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Read;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        return $request->get('fail') === true ? Response::error('Nothing like that here.') : Response::text('read');
    }
}
