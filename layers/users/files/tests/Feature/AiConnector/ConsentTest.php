<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector;

use App\Infrastructure\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\AiConnector\InteractsWithConnector;
use Tests\TestCase;

final class ConsentTest extends TestCase
{
    use InteractsWithConnector;

    private const string REDIRECT_URI = 'https://claude.ai/api/mcp/auth_callback';

    private const string VERIFIER = 'a-verifier-that-is-long-enough-for-pkce-0123456789-abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareConnector();
    }

    public function test_a_guest_is_sent_to_the_configured_login_route(): void
    {
        Route::get('/ai-connector-test-login', static fn (): string => 'login')->name('ai-connector-test.login');
        Route::getRoutes()->refreshNameLookups();
        config()->set('ai-connector.login_route', 'ai-connector-test.login');

        $this->get($this->authorizeUrl($this->registerClient()))->assertRedirect(route('ai-connector-test.login'));
    }

    public function test_without_a_login_route_the_authorize_step_fails_closed_and_says_what_is_missing(): void
    {
        config()->set('ai-connector.login_route', null);
        config()->set('ai-connector.login_url', null);

        $this->get($this->authorizeUrl($this->registerClient()))
            ->assertUnauthorized()
            ->assertJsonPath('error', 'login_required');
    }

    public function test_the_consent_screen_names_the_assistant_the_person_and_where_they_return_to(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'name' => 'Jana Nováková']);

        $this->actingAs($admin)
            ->get($this->authorizeUrl($this->registerClient()))
            ->assertOk()
            ->assertSee('Claude')
            ->assertSee('Jana Nováková')
            ->assertSee('claude.ai')
            ->assertSee('name="level"', false)
            ->assertSee('value="read"', false)
            ->assertSee('value="propose"', false)
            ->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_the_screen_is_in_the_language_of_the_application(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $url = $this->authorizeUrl($this->registerClient());

        app()->setLocale('cs');
        $this->withSession(['locale' => 'cs_CZ'])->actingAs($admin)->get($url)->assertOk()->assertSee('Jen číst')->assertSee('Číst a navrhovat změny')->assertSee('Povolit')->assertSee('Zrušit');

        app()->setLocale('en');
        $this->withSession(['locale' => 'en_US'])->actingAs($admin)->get($url)->assertOk()->assertSee('Read only')->assertSee('Read and propose changes')->assertSee('Allow')->assertSee('Cancel');
    }

    public function test_a_client_that_asked_for_reading_only_is_not_offered_more(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get($this->authorizeUrl($this->registerClient(), 'read'))
            ->assertOk()
            ->assertSee('value="read"', false)
            ->assertDontSee('value="propose"', false);
    }

    public function test_read_only_is_preselected_the_person_chooses_more_on_purpose(): void
    {
        $html = (string) $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get($this->authorizeUrl($this->registerClient()))
            ->assertOk()
            ->getContent();

        // Each choice is one input: `read` carries `checked`, `propose` is offered and does not.
        self::assertMatchesRegularExpression('/<input\b(?=[^>]*\bname="level")(?=[^>]*\bvalue="read")[^>]*\bchecked\b[^>]*>/', $html);
        self::assertMatchesRegularExpression('/<input\b(?=[^>]*\bname="level")(?=[^>]*\bvalue="propose")[^>]*>/', $html);
        self::assertDoesNotMatchRegularExpression('/<input\b(?=[^>]*\bname="level")(?=[^>]*\bvalue="propose")[^>]*\bchecked\b[^>]*>/', $html);
    }

    public function test_a_user_who_may_not_connect_is_refused_before_the_consent_screen(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->get($this->authorizeUrl($this->registerClient()))
            ->assertForbidden();
    }

    public function test_approving_at_a_level_gives_that_level_and_the_redirect_carries_iss(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $clientId = $this->registerClient();

        $this->actingAs($admin)->get($this->authorizeUrl($clientId))->assertOk();
        $location = (string) $this->post('/oauth/authorize', ['auth_token' => session('ai-connector.authorization.token'), 'level' => 'read'])
            ->assertRedirect()
            ->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        self::assertStringStartsWith(self::REDIRECT_URI, $location);
        self::assertSame(url('/'), $query['iss']);
        self::assertSame('xyz', $query['state']);

        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
            'code' => $query['code'],
            'code_verifier' => self::VERIFIER,
            'resource' => url('/mcp'),
        ])->assertOk();

        self::assertSame(['read'], json_decode((string) DB::table('oauth_access_tokens')->value('scopes'), true));
    }

    public function test_cancelling_sends_the_assistant_back_with_access_denied(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)->get($this->authorizeUrl($this->registerClient()))->assertOk();
        $location = (string) $this->delete('/oauth/authorize', ['auth_token' => session('ai-connector.authorization.token')])
            ->assertRedirect()
            ->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        self::assertSame('access_denied', $query['error']);
        self::assertSame(0, DB::table('oauth_access_tokens')->count());
    }

    public function test_the_registration_of_an_assistant_that_comes_from_another_host_is_refused(): void
    {
        $this->postJson('/oauth/register', ['redirect_uris' => ['https://evil.example/callback']])->assertStatus(400);
    }

    private function authorizeUrl(string $clientId, string $scope = 'read propose'): string
    {
        return '/oauth/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'xyz',
            'scope' => $scope,
            'resource' => url('/mcp'),
        ]);
    }

    private function registerClient(): string
    {
        return (string) $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [self::REDIRECT_URI]])->assertCreated()->json('client_id');
    }
}
