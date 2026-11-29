<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Fixtures;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('Test connector')]
final class TestServer extends Server
{
    protected array $tools = [WhoamiTool::class];
}
