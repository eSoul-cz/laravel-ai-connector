<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Domain\AiConnector\ConnectorEffect;
use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('whoami')]
#[Title('Who am I')]
#[Description('Returns the name of the signed-in user this assistant acts as and what this connection may do: read only, or read and propose changes.')]
final class WhoamiTool extends ConnectorTool
{
    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Read;
    }

    protected function execute(Request $request, Authenticatable $user): ResponseFactory
    {
        $level = AiConnector::accessToken($user)?->level();

        return Response::structured([
            'name' => app(ConnectorPrincipalPolicy::class)->displayName($user),
            'level' => $level?->value,
            'can_propose_changes' => $level?->value === 'propose',
        ]);
    }
}
