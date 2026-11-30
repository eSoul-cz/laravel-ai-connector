<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector;

use App\Application\Contract\AiConnector\ConnectorSwitch;
use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\AiConnector\ConnectorPrincipal;
use App\Domain\CQRS\Command\AiConnector\BlockConnectorUserCommand;
use App\Domain\CQRS\Command\AiConnector\RevokeAssistantConnectionCommand;
use App\Infrastructure\Filament\Pages\ConnectedAssistants;
use App\Infrastructure\Models\ConnectorUserBlock;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\AiConnector\InteractsWithConnector;
use Tests\TestCase;

final class ConnectedAssistantsTest extends TestCase
{
    use InteractsWithConnector;

    public function test_the_page_is_not_there_while_the_connector_is_off_at_deploy_time(): void
    {
        self::assertFalse(config('ai-connector.enabled'));

        $this->actingAs($this->admin())->get('/admin/connected-assistants')->assertForbidden();
        self::assertFalse(ConnectedAssistants::shouldRegisterNavigation());
    }

    public function test_an_admin_opens_the_page_and_it_is_in_the_navigation(): void
    {
        $this->prepareConnector();

        $this->actingAs($this->admin())->get('/admin/connected-assistants')->assertOk()->assertSee('Connected assistants');
        self::assertTrue(ConnectedAssistants::shouldRegisterNavigation());
    }

    public function test_a_user_who_is_not_an_admin_does_not_get_in(): void
    {
        $this->prepareConnector();

        $this->actingAs(User::factory()->create())->get('/admin/connected-assistants')->assertForbidden();
    }

    public function test_a_person_sees_their_own_connection_and_disconnects_it(): void
    {
        $admin = $this->admin();
        $this->actingAsConnector($admin, ConnectorLevel::Propose, 'Claude');
        $this->callConnectorTool('whoami')->assertOk();
        $key = $admin->id . ':' . $this->connectorClientId;

        Livewire::actingAs($admin)->test(ConnectedAssistants::class)
            ->assertSee('Claude')
            ->assertSee('Read and propose changes')
            ->callTableAction('revoke', $key)
            ->assertNotified()
            ->assertSee('No assistant is connected');

        $this->callConnectorTool('whoami')->assertUnauthorized();
    }

    public function test_a_person_does_not_see_the_connections_of_others_an_admin_can_ask_for_them(): void
    {
        $me = $this->admin('Me');
        $other = $this->admin('Somebody Else');
        $this->actingAsConnector($other, ConnectorLevel::Read, 'Others assistant');

        Livewire::actingAs($me)->test(ConnectedAssistants::class)
            ->assertDontSee('Others assistant')
            ->filterTable('everybody', true)
            ->assertSee('Others assistant')
            ->assertSee('Somebody Else');
    }

    public function test_an_admin_disconnects_an_assistant_for_every_user(): void
    {
        $admin = $this->admin();
        $other = $this->admin('Other');
        $this->actingAsConnector($other, ConnectorLevel::Read, 'Claude');
        $clientId = (string) $this->connectorClientId;

        Livewire::actingAs($admin)->test(ConnectedAssistants::class)
            ->filterTable('everybody', true)
            ->callTableAction('revokeClient', $other->id . ':' . $clientId)
            ->assertNotified();

        self::assertSame(1, (int) DB::table('oauth_clients')->where('id', $clientId)->value('revoked'));
        $this->callConnectorTool('whoami')->assertUnauthorized();
    }

    public function test_an_admin_blocks_and_unblocks_a_user(): void
    {
        $admin = $this->admin();
        $other = $this->admin('Other');
        $this->actingAsConnector($other, ConnectorLevel::Read, 'Claude');
        $key = $other->id . ':' . $this->connectorClientId;

        $page = Livewire::actingAs($admin)->test(ConnectedAssistants::class)->filterTable('everybody', true);

        $page->callTableAction('toggleBlock', $key);
        self::assertTrue(ConnectorUserBlock::blocks(ConnectorPrincipal::provider(), $other->id));

        $page->callTableAction('toggleBlock', $key);
        self::assertFalse(ConnectorUserBlock::blocks(ConnectorPrincipal::provider(), $other->id));
    }

    public function test_a_blocked_user_without_a_connection_is_unblocked_from_the_header(): void
    {
        $admin = $this->admin();
        $other = $this->admin('Other');
        $this->actingAsConnector($other, ConnectorLevel::Read, 'Claude');
        $clientId = (string) $this->connectorClientId;

        Livewire::actingAs($admin)->test(ConnectedAssistants::class)->assertActionHidden('unblockUser');

        // Block, then disconnect the last connection: no table row is left to carry the toggle.
        CommandBus::dispatch(new BlockConnectorUserCommand($admin, $other->id, true));
        CommandBus::dispatch(new RevokeAssistantConnectionCommand($admin, $other->id, $clientId));

        Livewire::actingAs($admin)->test(ConnectedAssistants::class)
            ->filterTable('everybody', true)
            ->assertSee('No assistant is connected')
            ->assertActionVisible('unblockUser')
            ->callAction('unblockUser', ['user_id' => $other->id])
            ->assertNotified();

        self::assertFalse(ConnectorUserBlock::blocks(ConnectorPrincipal::provider(), $other->id));
    }

    public function test_an_admin_switches_the_connector_off_and_on_from_the_page(): void
    {
        $this->prepareConnector();
        $page = Livewire::actingAs($this->admin())->test(ConnectedAssistants::class)
            ->assertSee('The connector is on.')
            ->assertActionVisible('switchOff')
            ->assertActionHidden('switchOn');

        $page->callAction('switchOff');
        self::assertFalse(app(ConnectorSwitch::class)->isOn());

        // The page stays reachable while the connector is off at runtime, so the admin can switch it back on.
        $page = Livewire::actingAs($this->admin())->test(ConnectedAssistants::class)
            ->assertSee('The connector is switched off.')
            ->assertActionVisible('switchOn');

        $page->callAction('switchOn');
        self::assertTrue(app(ConnectorSwitch::class)->isOn());
    }

    public function test_the_page_speaks_czech_when_the_application_does(): void
    {
        $this->prepareConnector();
        app()->setLocale('cs');

        Livewire::actingAs($this->admin())->test(ConnectedAssistants::class)
            ->assertSee('Připojení asistenti')
            ->assertSee('Konektor je zapnutý.');
    }

    public function test_the_empty_page_names_the_connector_address(): void
    {
        $this->prepareConnector();

        Livewire::actingAs($this->admin())->test(ConnectedAssistants::class)
            ->assertSee('No assistant is connected')
            ->assertSee(url('/mcp'));
    }

    private function admin(string $name = 'Jana Nováková'): User
    {
        return User::factory()->create(['is_admin' => true, 'name' => $name]);
    }
}
