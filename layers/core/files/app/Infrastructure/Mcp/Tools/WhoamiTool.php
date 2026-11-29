<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools;

use App\Domain\AiConnector\ConnectorEffect;
use App\Infrastructure\Models\User;
use ESoul\LaravelAiConnector\AiConnector;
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

    protected function execute(Request $request, User $user): ResponseFactory
    {
        $level = AiConnector::accessToken($user)?->level();

        return Response::structured([
            'name' => $user->name,
            'level' => $level?->value,
            'can_propose_changes' => $level?->value === 'propose',
        ]);
    }
}
