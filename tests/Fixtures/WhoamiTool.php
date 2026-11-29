<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Fixtures;

use ESoul\LaravelAiConnector\AiConnector;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('whoami')]
#[Description('Who the connection acts as and at which level.')]
#[IsReadOnly]
final class WhoamiTool extends Tool
{
    public function handle(Request $request): Response {
        $user = $request->user(AiConnector::GUARD);
        $token = AiConnector::accessToken($user);

        return Response::text(json_encode([
            'user' => $user?->getAuthIdentifier(),
            'level' => $token?->level()?->value,
            'scopes' => $token?->scopes,
        ], JSON_THROW_ON_ERROR));
    }
}
