<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Servers;

use App\Infrastructure\Mcp\Tools\ConnectorTool;
use App\Infrastructure\Mcp\Tools\WhoamiTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use ReflectionClass;
use Symfony\Component\Finder\Finder;

/**
 * The MCP server at the connector URL (routes/ai-connector.php). Every tool extends ConnectorTool. The server offers `whoami`, every
 * concrete tool class in app/Infrastructure/Mcp/Tools (the directory the architecture test of ADR-0004, Decision 8 reads, so a tool is
 * offered if and only if the rules cover it; this is how a layer of the addon brings tools without touching a file of another layer) and
 * the classes in the config key `ai-connector.tools` (tools outside that directory, such as the tests' probes).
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

        $this->tools = array_values(array_unique([...$this->tools, ...$this->discover(), ...$extra]));
    }

    /**
     * The concrete tools in the tools directory, in the order of their file names.
     *
     * @return list<class-string<Server\Tool>>
     */
    private function discover(): array
    {
        $directory = app_path('Infrastructure/Mcp/Tools');

        if ( ! is_dir($directory)) {
            return [];
        }

        $tools = [];

        foreach (Finder::create()->files()->name('*.php')->in($directory)->sortByName() as $file) {
            $class = 'App\\Infrastructure\\Mcp\\Tools\\' . str_replace('/', '\\', substr($file->getRelativePathname(), 0, -strlen('.php')));

            if (class_exists($class) && is_subclass_of($class, ConnectorTool::class) && ! new ReflectionClass($class)->isAbstract()) {
                $tools[] = $class;
            }
        }

        return $tools;
    }
}
