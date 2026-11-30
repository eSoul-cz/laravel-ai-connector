<?php

declare(strict_types=1);

namespace Tests\Support\AiConnector;

use App\Domain\AiConnector\ConnectorEffect;
use App\Infrastructure\Mcp\Tools\ConnectorTool;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use RuntimeException;

/**
 * A tool of the tests (never of app/): a `propose` tool whose behaviour the call decides, to exercise the base tool.
 * `mode`: ok (default), invalid (a validation error), policy (the user's policy refuses), crash (an unexpected exception).
 */
#[Name('probe')]
#[Description('Test probe that proposes something.')]
final class ProposeProbeTool extends ConnectorTool
{
    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Propose;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        $this->touched('page', 3, 4);

        return match ($request->get('mode', 'ok')) {
            'invalid' => throw ValidationException::withMessages(['title' => 'The title is too long.']),
            'policy' => $this->refuse($user),
            'crash' => throw new RuntimeException('secret detail that must not reach the assistant'),
            default => Response::text('proposed'),
        };
    }

    private function refuse(Authenticatable $user): Response
    {
        $this->authorizeFor($user, 'never-allowed');

        return Response::text('unreachable');
    }
}
