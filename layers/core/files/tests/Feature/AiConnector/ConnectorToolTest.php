<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector;

use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\AiConnector\ConnectorPrincipal;
use App\Infrastructure\Models\ConnectorUserBlock;
use App\Infrastructure\Models\User;
use Tests\Support\AiConnector\InteractsWithConnector;
use Tests\Support\AiConnector\ProposeProbeTool;
use Tests\Support\AiConnector\ReadProbeTool;
use Tests\TestCase;

final class ConnectorToolTest extends TestCase
{
    use InteractsWithConnector;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('ai-connector.tools', [ProposeProbeTool::class, ReadProbeTool::class]);
    }

    public function test_whoami_tells_the_user_and_the_level_of_the_connection(): void
    {
        $admin = $this->admin();

        $this->actingAsConnector($admin, ConnectorLevel::Propose)
            ->callConnectorTool('whoami')
            ->assertOk()
            ->assertJsonPath('result.structuredContent.name', $admin->name)
            ->assertJsonPath('result.structuredContent.level', 'propose')
            ->assertJsonPath('result.structuredContent.can_propose_changes', true);

        $this->actingAsConnector($admin, ConnectorLevel::Read)
            ->callConnectorTool('whoami')
            ->assertJsonPath('result.structuredContent.level', 'read')
            ->assertJsonPath('result.structuredContent.can_propose_changes', false);
    }

    public function test_the_tools_carry_the_annotations_of_their_effect(): void
    {
        $this->actingAsConnector($this->admin());

        $tools = collect($this->connectorRequest('tools/list')->assertOk()->json('result.tools'))->keyBy('name');

        self::assertTrue($tools['whoami']['annotations']['readOnlyHint']);
        self::assertFalse($tools['whoami']['annotations']['destructiveHint']);
        self::assertFalse($tools['whoami']['annotations']['openWorldHint']);
        self::assertFalse($tools['probe']['annotations']['readOnlyHint']);
        self::assertFalse($tools['probe']['annotations']['destructiveHint']);
        self::assertFalse($tools['probe']['annotations']['openWorldHint']);
    }

    public function test_a_request_without_a_connection_gets_401_json_with_the_oauth_challenge(): void
    {
        $this->prepareConnector();

        $response = $this->connectorRequest('tools/list')->assertUnauthorized();

        self::assertStringContainsString('resource_metadata="' . url('/.well-known/oauth-protected-resource/mcp') . '"', (string) $response->headers->get('WWW-Authenticate'));
    }

    public function test_a_read_only_connection_cannot_call_a_tool_that_proposes(): void
    {
        $this->actingAsConnector($this->admin(), ConnectorLevel::Read);

        $response = $this->callConnectorTool('probe')->assertOk();

        self::assertTrue($this->connectorCallFailed($response));
        $response->assertJsonPath('result.content.0.text', fn (string $text): bool => str_contains($text, 'read only'));
        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => 'probe', 'status' => 'denied', 'detail' => 'read_only']);
    }

    public function test_a_read_only_connection_can_call_a_tool_that_reads(): void
    {
        $this->actingAsConnector($this->admin(), ConnectorLevel::Read);

        $response = $this->callConnectorTool('read-probe')->assertOk();

        self::assertFalse($this->connectorCallFailed($response));
        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => 'read-probe', 'effect' => 'read', 'status' => 'succeeded']);
    }

    public function test_a_connection_that_may_propose_runs_a_tool_that_proposes(): void
    {
        $this->actingAsConnector($this->admin(), ConnectorLevel::Propose);

        $response = $this->callConnectorTool('probe')->assertOk();

        self::assertFalse($this->connectorCallFailed($response));
        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => 'probe', 'effect' => 'propose', 'status' => 'succeeded']);
    }

    public function test_a_tool_that_returns_an_error_is_audited_as_failed(): void
    {
        $this->actingAsConnector($this->admin());

        $response = $this->callConnectorTool('read-probe', ['fail' => true])->assertOk();

        self::assertTrue($this->connectorCallFailed($response));
        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => 'read-probe', 'status' => 'failed']);
    }

    public function test_the_ability_is_checked_on_every_call_not_only_when_the_assistant_connected(): void
    {
        $admin = $this->admin();
        $this->actingAsConnector($admin, ConnectorLevel::Propose);
        $this->callConnectorTool('whoami')->assertOk();

        // The user loses their admin rights: the assistant they connected earlier is cut off at once.
        $admin->forceFill(['is_admin' => false])->save();

        $response = $this->callConnectorTool('whoami')->assertOk();

        self::assertTrue($this->connectorCallFailed($response));
        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => 'whoami', 'status' => 'denied', 'detail' => 'not_permitted']);
    }

    public function test_a_blocked_user_is_refused(): void
    {
        $admin = $this->admin();
        $this->actingAsConnector($admin);
        ConnectorUserBlock::query()->create(['user_provider' => ConnectorPrincipal::provider(), 'user_id' => $admin->id, 'blocked_at' => now()]);

        self::assertTrue($this->connectorCallFailed($this->callConnectorTool('whoami')->assertOk()));
        $this->assertDatabaseHas('ai_connector_tool_calls', ['status' => 'denied', 'detail' => 'user_blocked']);
    }

    public function test_the_policy_of_the_application_ends_the_call_as_denied(): void
    {
        $this->actingAsConnector($this->admin(), ConnectorLevel::Propose);

        $response = $this->callConnectorTool('probe', ['mode' => 'policy'])->assertOk();

        self::assertTrue($this->connectorCallFailed($response));
        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => 'probe', 'status' => 'denied', 'detail' => 'policy']);
    }

    public function test_invalid_input_is_refused_with_the_rules_message_and_audited_as_failed(): void
    {
        $this->actingAsConnector($this->admin(), ConnectorLevel::Propose);

        $response = $this->callConnectorTool('probe', ['mode' => 'invalid'])->assertOk();

        self::assertTrue($this->connectorCallFailed($response));
        $response->assertJsonPath('result.content.0.text', fn (string $text): bool => str_contains($text, 'The title is too long.'));
        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => 'probe', 'status' => 'failed', 'detail' => 'validation']);
    }

    public function test_an_unexpected_error_tells_the_assistant_nothing_about_the_cause(): void
    {
        $this->actingAsConnector($this->admin(), ConnectorLevel::Propose);

        $response = $this->callConnectorTool('probe', ['mode' => 'crash'])->assertOk();

        self::assertTrue($this->connectorCallFailed($response));
        self::assertStringNotContainsString('secret detail', (string) $response->getContent());
        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => 'probe', 'status' => 'failed']);
    }

    public function test_a_connection_of_an_unknown_tool_is_a_protocol_error_and_runs_nothing(): void
    {
        $this->actingAsConnector($this->admin());

        $this->callConnectorTool('no-such-tool');

        $this->assertDatabaseCount('ai_connector_tool_calls', 0);
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }
}
