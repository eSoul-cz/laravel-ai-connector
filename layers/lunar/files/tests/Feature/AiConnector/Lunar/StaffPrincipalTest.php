<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Lunar;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\AiConnector\ConnectorPrincipal;
use App\Domain\CQRS\Command\AiConnector\BlockConnectorUserCommand;
use App\Infrastructure\AiConnector\StaffPrincipalPolicy;
use App\Infrastructure\Models\ConnectorToolCall;
use App\Infrastructure\Models\ConnectorUserBlock;
use App\Infrastructure\Models\Staff;
use ESoul\LaravelAiConnector\AiConnector;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Lunar\Admin\Support\Facades\LunarPanel;
use Tests\Support\AiConnector\InteractsWithLunarStaff;
use Tests\TestCase;

/**
 * The staff of Lunar are the principals of the connector: their tokens find them through the `ai-connector` guard, only the
 * administrators may connect, and a customer with the same id is nobody.
 */
final class StaffPrincipalTest extends TestCase
{
    use InteractsWithLunarStaff;

    public function test_a_token_of_a_staff_member_resolves_to_that_staff_member_and_not_to_the_customer_with_the_same_id(): void
    {
        $staff = $this->staff(firstName: 'Jana', lastName: 'Nováková');
        $this->customer('Zákazník', $staff->id);

        $this->actingAsConnector($staff, ConnectorLevel::Propose)
            ->callConnectorTool('whoami')
            ->assertOk()
            ->assertJsonPath('result.structuredContent.name', 'Jana Nováková')
            ->assertJsonPath('result.structuredContent.level', 'propose')
            ->assertJsonPath('result.structuredContent.can_propose_changes', true);

        $call = ConnectorToolCall::query()->firstOrFail();
        self::assertSame('staff', $call->user_provider);
        self::assertSame($staff->id, $call->user_id);
        self::assertSame('succeeded', $call->status->value);
        self::assertSame('staff', DB::table('oauth_access_tokens')->value('user_provider'));
    }

    public function test_a_token_issued_for_a_customer_never_finds_a_staff_member_with_the_same_id(): void
    {
        $staff = $this->staff();
        $customer = $this->customer('Zákazník', $staff->id);

        $this->actingAsConnector($customer);
        $this->issuedForCustomers();

        $this->callConnectorTool('whoami')->assertUnauthorized();
        self::assertSame(0, ConnectorToolCall::query()->count());
    }

    public function test_a_customer_is_nobody_for_the_policy(): void
    {
        $customer = $this->customer();
        $policy = app(ConnectorPrincipalPolicy::class);

        self::assertFalse($policy->mayConnect($customer));
        self::assertFalse($policy->isAdministrator($customer));
        self::assertSame('', $policy->displayName($customer));
        self::assertFalse(Gate::forUser($customer)->allows(config()->string('ai-connector.ability')));
        self::assertFalse(AiConnector::mayConnect($customer));
    }

    public function test_only_administrators_of_the_staff_may_connect_and_administer(): void
    {
        $this->prepareConnector();
        $policy = app(ConnectorPrincipalPolicy::class);
        $admin = $this->staff();
        $member = $this->staff(admin: false, firstName: 'Petr', lastName: 'Novák');

        self::assertTrue($policy->mayConnect($admin));
        self::assertTrue($policy->isAdministrator($admin));
        self::assertTrue(Gate::forUser($admin)->allows(config()->string('ai-connector.ability')));
        self::assertTrue(AiConnector::mayConnect($admin));
        self::assertFalse($policy->mayConnect($member));
        self::assertFalse($policy->isAdministrator($member));
        self::assertFalse(Gate::forUser($member)->allows(config()->string('ai-connector.ability')));
        self::assertFalse(AiConnector::mayConnect($member));
    }

    public function test_the_policy_finds_and_names_staff(): void
    {
        $policy = app(ConnectorPrincipalPolicy::class);
        $jana = $this->staff(firstName: 'Jana', lastName: 'Nováková');
        $petr = $this->staff(admin: false, firstName: 'Petr', lastName: 'Novák');
        $customer = $this->customer('Zákazník', $petr->id);

        self::assertSame('staff', ConnectorPrincipal::provider());
        self::assertSame($jana->id, $policy->find($jana->id)?->getAuthIdentifier());
        self::assertInstanceOf(Staff::class, $policy->find($jana->id));
        self::assertNull($policy->find(0));
        self::assertSame($petr->id, $policy->findByEmail($petr->email)?->getAuthIdentifier());
        self::assertNull($policy->findByEmail($customer->email));
        self::assertSame('Jana Nováková', $policy->displayName($jana));
        self::assertSame([$jana->id => 'Jana Nováková', $petr->id => 'Petr Novák'], $policy->displayNames([$jana->id, $petr->id, 0]));
        self::assertSame([$petr->id => 'Petr Novák'], $policy->displayNamesExcept([$jana->id]));
        self::assertInstanceOf(StaffPrincipalPolicy::class, $policy);
    }

    public function test_a_staff_member_who_is_not_an_administrator_is_refused_on_every_call(): void
    {
        $member = $this->staff(admin: false);

        $this->actingAsConnector($member);

        self::assertTrue($this->connectorCallFailed($this->callConnectorTool('whoami')->assertOk()));
        $this->assertDatabaseHas('ai_connector_tool_calls', ['user_provider' => 'staff', 'user_id' => $member->id, 'status' => 'denied', 'detail' => 'not_permitted']);
    }

    public function test_taking_the_admin_flag_away_cuts_the_assistants_off_at_once(): void
    {
        $admin = $this->staff();
        $this->actingAsConnector($admin);

        self::assertFalse($this->connectorCallFailed($this->callConnectorTool('whoami')->assertOk()));

        $admin->forceFill(['admin' => false])->save();

        self::assertTrue($this->connectorCallFailed($this->callConnectorTool('whoami')->assertOk()));
        self::assertFalse(AiConnector::mayConnect($admin->refresh()));
    }

    public function test_a_block_is_of_the_staff_member_not_of_the_customer_with_the_same_id(): void
    {
        $admin = $this->staff();
        $other = $this->staff(firstName: 'Other');
        $this->customer('Zákazník', $other->id);

        CommandBus::dispatch(new BlockConnectorUserCommand($admin, $other->id, true));
        $this->actingAsConnector($other);

        self::assertTrue($this->connectorCallFailed($this->callConnectorTool('whoami')));
        $this->assertDatabaseHas('ai_connector_tool_calls', ['user_provider' => 'staff', 'user_id' => $other->id, 'detail' => 'user_blocked']);
        self::assertTrue(ConnectorUserBlock::blocks('staff', $other->id));
        self::assertFalse(ConnectorUserBlock::blocks('users', $other->id));
    }

    public function test_a_staff_member_who_is_deleted_loses_the_connection(): void
    {
        $admin = $this->staff();
        $this->actingAsConnector($admin);

        $admin->delete();

        $this->callConnectorTool('whoami')->assertUnauthorized();
    }

    public function test_where_the_panel_requires_a_second_factor_an_administrator_without_one_may_not_connect(): void
    {
        $admin = $this->staff();
        $policy = app(ConnectorPrincipalPolicy::class);

        self::assertTrue($policy->mayConnect($admin));

        LunarPanel::getPanel()->multiFactorAuthentication([AppAuthentication::make()], isRequired: true);

        self::assertFalse($policy->mayConnect($admin));
        self::assertTrue($policy->isAdministrator($admin));

        $admin->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();

        self::assertTrue($policy->mayConnect($admin->refresh()));
    }
}
