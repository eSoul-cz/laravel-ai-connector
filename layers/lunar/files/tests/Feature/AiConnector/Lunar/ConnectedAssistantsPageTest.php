<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Lunar;

use App\Application\Contract\AiConnector\ConnectorSwitch;
use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\AiConnector\ConnectorPrincipal;
use App\Domain\CQRS\Command\AiConnector\BlockConnectorUserCommand;
use App\Domain\CQRS\Command\AiConnector\RevokeAssistantConnectionCommand;
use App\Infrastructure\Filament\Pages\ConnectedAssistants;
use App\Infrastructure\Models\ConnectorUserBlock;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Lunar\Admin\Support\Facades\LunarPanel;
use Tests\Support\AiConnector\InteractsWithLunarStaff;
use Tests\TestCase;

/** "Connected assistants" in the Lunar panel (`/admin/connected-assistants`, guard `staff`). */
final class ConnectedAssistantsPageTest extends TestCase
{
    use InteractsWithLunarStaff;

    public function test_the_page_is_one_of_the_lunar_panel(): void
    {
        self::assertContains(ConnectedAssistants::class, LunarPanel::getPanel()->getPages());
        self::assertSame('/admin/connected-assistants', route('filament.lunar.pages.connected-assistants', absolute: false));
    }

    public function test_the_page_is_not_there_while_the_connector_is_off_at_deploy_time(): void
    {
        self::assertFalse(config('ai-connector.enabled'));

        $this->actingAs($this->staff(), 'staff')->get('/admin/connected-assistants')->assertForbidden();
        self::assertFalse(ConnectedAssistants::shouldRegisterNavigation());
    }

    public function test_an_administrator_opens_the_page_and_it_is_in_the_navigation(): void
    {
        $this->prepareConnector();

        $this->actingAs($this->staff(), 'staff')->get('/admin/connected-assistants')->assertOk()->assertSee('Connected assistants');
        self::assertTrue(ConnectedAssistants::shouldRegisterNavigation());
    }

    public function test_a_staff_member_who_is_not_an_administrator_does_not_get_in(): void
    {
        $this->prepareConnector();

        $this->actingAs($this->staff(admin: false), 'staff')->get('/admin/connected-assistants')->assertForbidden();
    }

    public function test_a_customer_does_not_get_in_the_panel_at_all(): void
    {
        $this->prepareConnector();
        $admin = $this->staff();

        $this->actingAs($this->customer('Zákazník', $admin->id))->get('/admin/connected-assistants')->assertRedirect(route('filament.lunar.auth.login'));
    }

    public function test_an_administrator_sees_their_own_connection_and_disconnects_it(): void
    {
        $admin = $this->staff();
        $this->actingAsConnector($admin, ConnectorLevel::Propose, 'Claude');
        $this->callConnectorTool('whoami')->assertOk();
        $key = $admin->id . ':' . $this->connectorClientId;

        Livewire::actingAs($admin, 'staff')->test(ConnectedAssistants::class)
            ->assertSee('Claude')
            ->assertSee('Read and propose changes')
            ->callTableAction('revoke', $key)
            ->assertNotified()
            ->assertSee('No assistant is connected');

        $this->callConnectorTool('whoami')->assertUnauthorized();
    }

    public function test_the_connections_of_others_are_listed_with_their_names_for_an_administrator_who_asks(): void
    {
        $me = $this->staff(firstName: 'Já');
        $other = $this->staff(firstName: 'Somebody', lastName: 'Else');
        $this->actingAsConnector($other, ConnectorLevel::Read, 'Others assistant');

        Livewire::actingAs($me, 'staff')->test(ConnectedAssistants::class)
            ->assertDontSee('Others assistant')
            ->filterTable('everybody', true)
            ->assertSee('Others assistant')
            ->assertSee('Somebody Else');
    }

    public function test_the_connection_of_a_customer_with_the_same_id_is_not_listed(): void
    {
        $admin = $this->staff();
        $customer = $this->customer('Zákazník', $admin->id);
        $this->actingAsConnector($customer, assistant: 'Claude of the customer');
        $this->issuedForCustomers();

        Livewire::actingAs($admin, 'staff')->test(ConnectedAssistants::class)
            ->filterTable('everybody', true)
            ->assertDontSee('Claude of the customer')
            ->assertSee('No assistant is connected');
    }

    public function test_an_administrator_disconnects_an_assistant_for_every_user(): void
    {
        $admin = $this->staff();
        $other = $this->staff(firstName: 'Other');
        $this->actingAsConnector($other, ConnectorLevel::Read, 'Claude');
        $clientId = (string) $this->connectorClientId;

        Livewire::actingAs($admin, 'staff')->test(ConnectedAssistants::class)
            ->filterTable('everybody', true)
            ->callTableAction('revokeClient', $other->id . ':' . $clientId)
            ->assertNotified();

        self::assertSame(1, (int) DB::table('oauth_clients')->where('id', $clientId)->value('revoked'));
        $this->callConnectorTool('whoami')->assertUnauthorized();
    }

    public function test_an_administrator_blocks_and_unblocks_a_staff_member(): void
    {
        $admin = $this->staff();
        $other = $this->staff(firstName: 'Other');
        $this->actingAsConnector($other, ConnectorLevel::Read, 'Claude');
        $key = $other->id . ':' . $this->connectorClientId;

        $page = Livewire::actingAs($admin, 'staff')->test(ConnectedAssistants::class)->filterTable('everybody', true);

        $page->callTableAction('toggleBlock', $key);
        self::assertTrue(ConnectorUserBlock::blocks(ConnectorPrincipal::provider(), $other->id));

        $page->callTableAction('toggleBlock', $key);
        self::assertFalse(ConnectorUserBlock::blocks(ConnectorPrincipal::provider(), $other->id));
    }

    public function test_a_blocked_staff_member_without_a_connection_is_unblocked_from_the_header(): void
    {
        $admin = $this->staff();
        $other = $this->staff(firstName: 'Other', lastName: 'Staff');
        $this->actingAsConnector($other, ConnectorLevel::Read, 'Claude');
        $clientId = (string) $this->connectorClientId;

        Livewire::actingAs($admin, 'staff')->test(ConnectedAssistants::class)->assertActionHidden('unblockUser');

        CommandBus::dispatch(new BlockConnectorUserCommand($admin, $other->id, true));
        CommandBus::dispatch(new RevokeAssistantConnectionCommand($admin, $other->id, $clientId));

        Livewire::actingAs($admin, 'staff')->test(ConnectedAssistants::class)
            ->assertActionVisible('unblockUser')
            ->callAction('unblockUser', ['user_id' => $other->id])
            ->assertNotified();

        self::assertFalse(ConnectorUserBlock::blocks(ConnectorPrincipal::provider(), $other->id));
    }

    public function test_an_administrator_switches_the_connector_off_and_on_from_the_page(): void
    {
        $this->prepareConnector();
        $admin = $this->staff();
        $page = Livewire::actingAs($admin, 'staff')->test(ConnectedAssistants::class)
            ->assertSee('The connector is on.')
            ->assertActionVisible('switchOff')
            ->assertActionHidden('switchOn');

        $page->callAction('switchOff');
        self::assertFalse(app(ConnectorSwitch::class)->isOn());

        // The page stays reachable while the connector is off at runtime, so the administrator can switch it back on.
        $page = Livewire::actingAs($admin, 'staff')->test(ConnectedAssistants::class)
            ->assertSee('The connector is switched off.')
            ->assertActionVisible('switchOn');

        $page->callAction('switchOn');
        self::assertTrue(app(ConnectorSwitch::class)->isOn());
    }
}
