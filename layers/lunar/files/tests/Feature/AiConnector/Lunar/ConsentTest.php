<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Lunar;

use Illuminate\Support\Facades\DB;
use Tests\Support\AiConnector\InteractsWithLunarStaff;
use Tests\TestCase;

/** The consent step as the staff of Lunar meet it: signed in with the guard `staff`, administrators only. */
final class ConsentTest extends TestCase
{
    use InteractsWithLunarStaff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareConnector();
        // What a deployment sets (AI_CONNECTOR_LOGIN_ROUTE of .env.example; LoginRouteTest reads that file).
        config()->set('ai-connector.login_route', 'filament.lunar.auth.login');
    }

    public function test_an_administrator_connects_an_assistant_and_the_token_is_theirs(): void
    {
        $admin = $this->staff();
        $clientId = $this->registerClient();

        $this->actingAs($admin, 'staff')
            ->get($this->authorizeUrl($clientId))
            ->assertOk()
            ->assertSee('Claude')
            ->assertSee('Jana Nováková');

        $location = (string) $this->post('/oauth/authorize', ['auth_token' => session('ai-connector.authorization.token'), 'level' => 'propose'])
            ->assertRedirect()
            ->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $token = (string) $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
            'code' => $query['code'],
            'code_verifier' => self::VERIFIER,
            'resource' => url('/mcp'),
        ])->assertOk()->json('access_token');

        self::assertSame((string) $admin->id, (string) DB::table('oauth_access_tokens')->value('user_id'));
        self::assertSame('staff', DB::table('oauth_access_tokens')->value('user_provider'));

        $this->callConnectorTool('whoami', token: $token)
            ->assertOk()
            ->assertJsonPath('result.structuredContent.name', 'Jana Nováková')
            ->assertJsonPath('result.structuredContent.level', 'propose');
    }

    public function test_a_staff_member_who_is_not_an_administrator_is_refused_before_the_consent_screen(): void
    {
        $this->actingAs($this->staff(admin: false), 'staff')
            ->get($this->authorizeUrl($this->registerClient()))
            ->assertForbidden();
    }

    public function test_a_customer_cannot_consent_even_with_the_id_of_an_administrator(): void
    {
        $admin = $this->staff();
        $customer = $this->customer('Zákazník', $admin->id);

        $this->actingAs($customer)
            ->get($this->authorizeUrl($this->registerClient()))
            ->assertRedirect(route('filament.lunar.auth.login'));

        self::assertNull(session('ai-connector.authorization.token'));
    }
}
