<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use Esoul\Cqrs\Contracts\CommandInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Architecture\ConnectorToolRules;

/**
 * The rules of ADR-0004, Decision 8, over every tool of this project (`app/Infrastructure/Mcp/Tools`): a tool reads or proposes, and
 * nothing else. ConnectorToolRuleDetectionTest proves that each rule reports a breach, so a pass here is not vacuous. A violation is
 * fixed in the tool, never by loosening a rule; a command a new tool needs is named in tests/Support/AiConnector/allowed-commands.json
 * in the same pull request, where the reviewer sees it.
 */
final class ConnectorToolRulesTest extends TestCase
{
    public function test_tools_write_send_and_call_nothing_and_use_only_allowed_commands(): void
    {
        $tools = ConnectorToolRules::scan();
        $violations = [...ConnectorToolRules::dependencies($tools, ConnectorToolRules::allowedCommands()), ...ConnectorToolRules::calls($tools)];

        self::assertSame([], $violations, "A tool does more than read or propose:\n" . ConnectorToolRules::describe($violations));
    }

    public function test_every_tool_extends_the_base_declares_its_effect_and_has_a_static_description(): void
    {
        $violations = ConnectorToolRules::structure(ConnectorToolRules::scan());

        self::assertSame([], $violations, "A tool is not built the way ConnectorTool needs:\n" . ConnectorToolRules::describe($violations));
    }

    public function test_the_project_has_at_least_the_base_tool_and_whoami(): void
    {
        $classes = array_map(static fn (array $tool): ?string => $tool[1]->class, ConnectorToolRules::scan());

        self::assertContains('ConnectorTool', $classes);
        self::assertContains('WhoamiTool', $classes);
    }

    public function test_the_allowlist_names_only_commands_that_exist(): void
    {
        $commands = ConnectorToolRules::allowedCommands();

        self::assertContainsOnlyString($commands);

        foreach ($commands as $command) {
            self::assertTrue(class_exists($command), "{$command} in allowed-commands.json is not a class.");
            self::assertContains(CommandInterface::class, class_implements($command) ?: [], "{$command} in allowed-commands.json is not a CQRS command.");
        }
    }

    public function test_the_allowed_models_are_the_principals_and_exist(): void
    {
        $models = ConnectorToolRules::allowedModels();

        self::assertNotSame([], $models, 'No layer of this variant names the principal model of the connector in allowed-models.json.');

        foreach ($models as $model) {
            self::assertTrue(class_exists($model), "{$model} in allowed-models.json is not a class.");
        }
    }
}
