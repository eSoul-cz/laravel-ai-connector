<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector;

use App\Application\Contract\AiConnector\ConnectorSwitch;
use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\CQRS\Command\AiConnector\SwitchConnectorCommand;
use App\Infrastructure\Models\ConnectorSetting;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AiConnector\InteractsWithConnector;
use Tests\TestCase;

final class SwitchTest extends TestCase
{
    use InteractsWithConnector;

    public function test_the_connector_is_off_by_default(): void
    {
        self::assertFalse(config('ai-connector.enabled'));
        self::assertFalse(app(ConnectorSwitch::class)->isOn());

        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertNotFound();
        $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
        $this->postJson('/oauth/register', ['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->assertNotFound();
        $this->postJson('/oauth/token')->assertNotFound();
        $this->get('/oauth/authorize')->assertNotFound();
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertNotFound();
    }

    public function test_the_deploy_switch_turns_the_discovery_documents_on(): void
    {
        config()->set('ai-connector.enabled', true);

        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertJsonPath('resource', url('/mcp'));
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->assertJsonPath('client_id_metadata_document_supported', true);
    }

    public function test_the_disable_command_turns_everything_off_at_runtime_and_the_enable_command_lifts_it(): void
    {
        $this->actingAsConnector(User::factory()->create(['is_admin' => true]), ConnectorLevel::Propose);
        $this->callConnectorTool('whoami')->assertOk();

        self::assertSame(0, Artisan::call('ai-connector:disable'));

        self::assertFalse(app(ConnectorSwitch::class)->isOn());
        $this->callConnectorTool('whoami')->assertNotFound();
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertNotFound();

        self::assertSame(0, Artisan::call('ai-connector:enable'));

        $this->callConnectorTool('whoami')->assertOk();
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk();
    }

    public function test_the_runtime_switch_is_in_the_database_so_clearing_the_cache_does_not_switch_it_back_on(): void
    {
        config()->set('ai-connector.enabled', true);
        Artisan::call('ai-connector:disable');

        Artisan::call('cache:clear');

        self::assertFalse(app(ConnectorSwitch::class)->isOn());
        $this->assertDatabaseHas('ai_connector_settings', ['key' => ConnectorSetting::DISABLED]);
    }

    public function test_enabling_does_not_override_the_deploy_switch(): void
    {
        Artisan::call('ai-connector:disable');
        Artisan::call('ai-connector:enable');

        self::assertFalse(app(ConnectorSwitch::class)->isOn());
    }

    public function test_an_admin_switches_it_through_the_command_and_a_user_who_is_not_one_cannot(): void
    {
        config()->set('ai-connector.enabled', true);

        CommandBus::dispatch(new SwitchConnectorCommand(User::factory()->create(['is_admin' => true]), false));
        self::assertFalse(app(ConnectorSwitch::class)->isOn());

        $this->expectException(AuthorizationException::class);

        CommandBus::dispatch(new SwitchConnectorCommand(User::factory()->create(), true));
    }

    public function test_the_switch_that_cannot_be_read_means_off(): void
    {
        config()->set('ai-connector.enabled', true);
        Schema::drop('ai_connector_settings');

        self::assertFalse(app(ConnectorSwitch::class)->isOn());
    }
}
