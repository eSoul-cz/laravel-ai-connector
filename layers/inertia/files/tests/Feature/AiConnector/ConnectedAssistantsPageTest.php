<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector;

use App\Application\Contract\AiConnector\ConnectorSwitch;
use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\AiConnector\ConnectorPrincipal;
use App\Domain\CQRS\Command\AiConnector\BlockConnectorUserCommand;
use App\Domain\CQRS\Command\AiConnector\RevokeAssistantConnectionCommand;
use App\Infrastructure\Models\ConnectorUserBlock;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;
use Tests\Support\AiConnector\InteractsWithConnector;
use Tests\TestCase;

final class ConnectedAssistantsPageTest extends TestCase
{
    use InteractsWithConnector;

    public function test_a_guest_is_sent_to_the_login(): void
    {
        $this->prepareConnector();

        $this->get(route('ai-connector.assistants.index'))->assertRedirect(route('login'));
        $this->delete(route('ai-connector.assistants.switch-off'))->assertRedirect(route('login'));
    }

    public function test_the_page_is_not_there_while_the_connector_is_off_at_deploy_time(): void
    {
        self::assertFalse(config('ai-connector.enabled'));

        $this->actingAs($this->admin())->get(route('ai-connector.assistants.index'))->assertForbidden();
        $this->actingAs($this->admin())->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page->where('aiConnector', null));
    }

    public function test_an_admin_opens_the_page_and_finds_it_in_the_account_menu(): void
    {
        $this->prepareConnector();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('ai-connector.assistants.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('ai-connector/ConnectedAssistants')
                ->where('connectorOn', true)
                ->where('isAdmin', true)
                ->where('everybody', false)
                ->where('connectorUrl', url('/mcp'))
                ->where('connections', [])
                ->where('blockedUsers', [])
                ->has('blockableUsers', 1)
                ->where('translations.ai-connector.page.title', 'Connected assistants')
                ->where('translations.sign-in.layout.sign_out', 'Sign out'));

        $this->actingAs($admin)->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('aiConnector.label', 'Connected assistants')
            ->where('aiConnector.url', '/connected-assistants'));
    }

    public function test_a_user_who_is_not_an_admin_gets_403_on_the_page_and_every_action_and_has_no_menu_entry(): void
    {
        $this->prepareConnector();
        $user = User::factory()->create()->refresh();

        $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page->where('aiConnector', null));
        $this->get(route('ai-connector.assistants.index'))->assertForbidden();
        $this->put(route('ai-connector.assistants.switch-on'))->assertForbidden();
        $this->delete(route('ai-connector.assistants.switch-off'))->assertForbidden();
        $this->put(route('ai-connector.assistants.block', 1))->assertForbidden();
        $this->delete(route('ai-connector.assistants.unblock', 1))->assertForbidden();
        $this->delete(route('ai-connector.assistants.revoke-client', 'x'))->assertForbidden();
        $this->delete(route('ai-connector.assistants.revoke', [1, 'x']))->assertForbidden();
    }

    public function test_a_person_sees_their_own_connection_and_disconnects_it(): void
    {
        $admin = $this->admin();
        $this->actingAsConnector($admin, ConnectorLevel::Propose, 'Claude');
        $this->callConnectorTool('whoami')->assertOk();

        $this->actingAs($admin)->get(route('ai-connector.assistants.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('connections', 1)
            ->where('connections.0.clientName', 'Claude')
            ->where('connections.0.level', 'propose')
            ->where('connections.0.userId', $admin->id)
            ->where('connections.0.lastUsedAt', fn (?string $at) => $at !== null));

        $this->from(route('ai-connector.assistants.index'))
            ->delete(route('ai-connector.assistants.revoke', [$admin->id, $this->connectorClientId]))
            ->assertRedirect(route('ai-connector.assistants.index'))
            ->assertSessionHas('status', 'The assistant was disconnected.');

        $this->callConnectorTool('whoami')->assertUnauthorized();
    }

    public function test_a_connection_that_is_gone_is_reported_as_a_warning(): void
    {
        $admin = $this->admin();
        $this->actingAsConnector($admin, ConnectorLevel::Read);
        $clientId = (string) $this->connectorClientId;

        $this->actingAs($admin)->from(route('ai-connector.assistants.index'))
            ->delete(route('ai-connector.assistants.revoke', [$admin->id, $clientId]))
            ->assertSessionHas('status');

        $this->from(route('ai-connector.assistants.index'))
            ->delete(route('ai-connector.assistants.revoke', [$admin->id, $clientId]))
            ->assertRedirect(route('ai-connector.assistants.index'))
            ->assertSessionHas('warning', 'This connection no longer exists.');
    }

    public function test_a_person_does_not_see_the_connections_of_others_an_admin_can_ask_for_them(): void
    {
        $me = $this->admin('Me');
        $other = $this->admin('Somebody Else');
        $this->actingAsConnector($other, ConnectorLevel::Read, 'Others assistant');

        $this->actingAs($me)->get(route('ai-connector.assistants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('connections', []));

        $this->get(route('ai-connector.assistants.index', ['everybody' => 1]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('everybody', true)
                ->has('connections', 1)
                ->where('connections.0.clientName', 'Others assistant')
                ->where('connections.0.userName', 'Somebody Else'));
    }

    public function test_an_admin_disconnects_an_assistant_for_every_user(): void
    {
        $admin = $this->admin();
        $other = $this->admin('Other');
        $this->actingAsConnector($other, ConnectorLevel::Read, 'Claude');
        $clientId = (string) $this->connectorClientId;

        $this->actingAs($admin)->from(route('ai-connector.assistants.index'))
            ->delete(route('ai-connector.assistants.revoke-client', $clientId))
            ->assertSessionHas('status', 'The assistant was disconnected for every user.');

        self::assertSame(1, (int) DB::table('oauth_clients')->where('id', $clientId)->value('revoked'));
        $this->callConnectorTool('whoami')->assertUnauthorized();

        $this->actingAs($admin)->from(route('ai-connector.assistants.index'))
            ->delete(route('ai-connector.assistants.revoke-client', 'no-such-client'))
            ->assertSessionHas('warning', 'This connection no longer exists.');
    }

    public function test_an_admin_blocks_and_unblocks_a_user(): void
    {
        $admin = $this->admin();
        $other = $this->admin('Other');
        $this->actingAsConnector($other, ConnectorLevel::Read, 'Claude');

        $this->actingAs($admin)->from(route('ai-connector.assistants.index'))
            ->put(route('ai-connector.assistants.block', $other->id))
            ->assertSessionHas('status', 'The connector is disabled for this user.');
        self::assertTrue(ConnectorUserBlock::blocks(ConnectorPrincipal::provider(), $other->id));

        $this->from(route('ai-connector.assistants.index', ['everybody' => 1]))
            ->get(route('ai-connector.assistants.index', ['everybody' => 1]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('connections.0.blocked', true));

        $this->from(route('ai-connector.assistants.index'))
            ->delete(route('ai-connector.assistants.unblock', $other->id))
            ->assertSessionHas('status', 'The connector is enabled for this user again.');
        self::assertFalse(ConnectorUserBlock::blocks(ConnectorPrincipal::provider(), $other->id));
    }

    public function test_a_blocked_user_without_a_connection_is_listed_and_unblocked_from_the_page(): void
    {
        $admin = $this->admin();
        $other = $this->admin('Other');
        $this->actingAsConnector($other, ConnectorLevel::Read, 'Claude');
        $clientId = (string) $this->connectorClientId;

        $this->actingAs($admin)->get(route('ai-connector.assistants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('blockedUsers', []));

        // Block, then disconnect the last connection: no table row is left to carry the toggle.
        CommandBus::dispatch(new BlockConnectorUserCommand($admin, $other->id, true));
        CommandBus::dispatch(new RevokeAssistantConnectionCommand($admin, $other->id, $clientId));

        $this->get(route('ai-connector.assistants.index', ['everybody' => 1]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('connections', [])
                ->where('blockedUsers', [['id' => $other->id, 'name' => 'Other']]));

        $this->delete(route('ai-connector.assistants.unblock', $other->id))->assertRedirect();

        self::assertFalse(ConnectorUserBlock::blocks(ConnectorPrincipal::provider(), $other->id));
    }

    public function test_an_admin_chooses_a_user_without_any_connection_to_block(): void
    {
        $admin = $this->admin('Admin');
        $newcomer = User::factory()->create(['name' => 'Newcomer']);
        $this->prepareConnector();

        $this->actingAs($admin)->get(route('ai-connector.assistants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('connections', [])
                ->has('blockableUsers', 2)
                ->where('blockableUsers.0.name', 'Admin')
                ->where('blockableUsers.1', ['id' => $newcomer->id, 'name' => 'Newcomer']));

        $this->from(route('ai-connector.assistants.index'))
            ->put(route('ai-connector.assistants.block', $newcomer->id))
            ->assertSessionHas('status', 'The connector is disabled for this user.');

        $this->get(route('ai-connector.assistants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('blockableUsers', 1)
                ->where('blockedUsers', [['id' => $newcomer->id, 'name' => 'Newcomer']]));
    }

    public function test_blocking_a_user_that_does_not_exist_is_a_404(): void
    {
        $this->prepareConnector();

        $this->actingAs($this->admin())->put(route('ai-connector.assistants.block', 999999))->assertNotFound();
    }

    public function test_an_admin_switches_the_connector_off_and_on_and_the_page_stays_reachable(): void
    {
        $this->prepareConnector();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('ai-connector.assistants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('connectorOn', true));

        $this->from(route('ai-connector.assistants.index'))
            ->delete(route('ai-connector.assistants.switch-off'))
            ->assertSessionHas('status', 'The connector is off.');
        self::assertFalse(app(ConnectorSwitch::class)->isOn());

        // The page stays reachable while the connector is off at runtime, so the admin can switch it back on.
        $this->get(route('ai-connector.assistants.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('connectorOn', false));

        $this->from(route('ai-connector.assistants.index'))
            ->put(route('ai-connector.assistants.switch-on'))
            ->assertSessionHas('status', 'The connector is on.');
        self::assertTrue(app(ConnectorSwitch::class)->isOn());
    }

    public function test_a_project_that_widens_the_ability_gets_the_own_connections_only_and_no_admin_action(): void
    {
        $this->prepareConnector();
        Gate::define(config()->string('ai-connector.ability'), static fn (User $user): bool => true);

        $user = User::factory()->create(['name' => 'Eva'])->refresh();
        $admin = $this->admin('Admin');
        $this->actingAsConnector($admin, ConnectorLevel::Read, 'Admins assistant');
        $adminClient = (string) $this->connectorClientId;
        $this->actingAsConnector($user, ConnectorLevel::Read, 'Evas assistant');
        $ownClient = (string) $this->connectorClientId;

        $this->actingAs($user)->get(route('ai-connector.assistants.index', ['everybody' => 1]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('isAdmin', false)
                ->where('everybody', false)
                ->where('blockedUsers', [])
                ->where('blockableUsers', [])
                ->has('connections', 1)
                ->where('connections.0.clientName', 'Evas assistant'));

        $this->put(route('ai-connector.assistants.block', $admin->id))->assertForbidden();
        $this->delete(route('ai-connector.assistants.switch-off'))->assertForbidden();
        $this->delete(route('ai-connector.assistants.revoke-client', $adminClient))->assertForbidden();
        self::assertTrue(app(ConnectorSwitch::class)->isOn());

        $this->from(route('ai-connector.assistants.index'))
            ->delete(route('ai-connector.assistants.revoke', [$admin->id, $adminClient]))
            ->assertSessionHas('warning', 'This connection no longer exists.');
        $this->delete(route('ai-connector.assistants.revoke', [$user->id, $ownClient]))->assertSessionHas('status');
    }

    public function test_the_page_speaks_czech_when_the_application_does(): void
    {
        $this->prepareConnector();
        app()->setLocale('cs');

        $this->actingAs($this->admin())->get(route('ai-connector.assistants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('translations.ai-connector.page.title', 'Připojení asistenti')
                ->where('translations.ai-connector.levels.propose', 'Číst a navrhovat změny'));
    }

    private function admin(string $name = 'Jana Nováková'): User
    {
        return User::factory()->create(['is_admin' => true, 'name' => $name]);
    }
}
