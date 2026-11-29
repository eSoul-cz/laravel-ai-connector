<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Servers;

use App\Infrastructure\Mcp\Tools\WhoamiTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * The MCP server at the connector URL (routes/ai-connector.php). Every tool extends ConnectorTool. A project adds its tools to $tools; a
 * template layer that brings tools lists them in the config key `ai-connector.tools` (class names), which boot() adds.
 */
#[Name('Application connector')]
#[Version('1.0.0')]
#[Instructions('Acts as the signed-in user of this application with the same permissions and nothing more. Call whoami first to see who that is and whether this connection may only read or also propose changes. A proposed change has no effect until a person accepts it in the application; nothing is ever published by a tool.')]
final class ConnectorServer extends Server
{
    /** @var array<int, class-string<Server\Tool>> */
    protected array $tools = [
        WhoamiTool::class,
    ];

    protected function boot(): void
    {
        /** @var list<class-string<Server\Tool>> $extra */
        $extra = config()->array('ai-connector.tools', []);

        $this->tools = array_values(array_unique([...$this->tools, ...$extra]));
    }
}
