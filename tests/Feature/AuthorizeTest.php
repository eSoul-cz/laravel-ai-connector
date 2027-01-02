<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Feature;

use ESoul\LaravelAiConnector\AccessLevel;
use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Tests\Fixtures\User;
use ESoul\LaravelAiConnector\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

final class AuthorizeTest extends TestCase
{
    private const string VERIFIER = 'a-verifier-that-is-long-enough-for-pkce-0123456789';

    /** @return array<int|string, string> the query of the redirect */
    private function redirectQuery(string $location): array {
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return array_map(static fn (mixed $value): string => is_string($value) ? $value : '', $query);
    }

    public function test_a_guest_is_sent_to_the_configured_login_route_and_comes_back(): void {
        $clientId = $this->registerClient();
        $url = $this->authorizeUrl($clientId, self::VERIFIER);

        $this->get($url)->assertRedirect('https://app.test/test-login');

        $intended = self::str(session('url.intended'));
        self::assertStringStartsWith('https://app.test/oauth/authorize?', $intended);
        self::assertSame($clientId, $this->redirectQuery($intended)['client_id']);
        self::assertSame('S256', $this->redirectQuery($intended)['code_challenge_method']);
    }

    public function test_the_login_can_be_a_url(): void {
        config(['ai-connector.login_route' => null, 'ai-connector.login_url' => '/admin/login']);

        $this->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))->assertRedirect('/admin/login');
    }

    public function test_without_a_configured_login_a_guest_gets_401_and_never_a_missing_route_error(): void {
        config(['ai-connector.login_route' => null, 'ai-connector.login_url' => null]);
        self::assertFalse(Route::has('login'));

        $this->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))
            ->assertUnauthorized()
            ->assertJsonPath('error', 'login_required');
    }

    public function test_a_login_route_that_does_not_exist_is_not_guessed(): void {
        config(['ai-connector.login_route' => 'no.such.route', 'ai-connector.login_url' => null]);

        $this->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))->assertUnauthorized();
    }

    public function test_a_signed_in_person_gets_the_consent_view_with_what_it_needs(): void {
        $user = $this->user();

        $this->actingAs($user)
            ->get($this->authorizeUrl($this->registerClient('Claude'), self::VERIFIER))
            ->assertOk()
            ->assertViewHas('clientName', 'Claude')
            ->assertViewHas('redirectHost', 'claude.ai')
            ->assertViewHas('redirectUri', self::REDIRECT_URI)
            ->assertViewHas('registration', 'dcr')
            ->assertViewHas('requestedLevel', AccessLevel::Propose)
            ->assertViewHas('levels', [AccessLevel::Read, AccessLevel::Propose])
            ->assertViewHas('resource', 'https://app.test/mcp')
            ->assertViewHas('approveUrl', 'https://app.test/oauth/authorize')
            ->assertViewHas('denyUrl', 'https://app.test/oauth/authorize')
            ->assertViewHas('user', static fn (mixed $shown): bool => $shown instanceof User && $shown->is($user))
            ->assertSee('data-client="Claude"', false);
    }

    public function test_the_consent_screen_cannot_be_framed(): void {
        $this->actingAs($this->user())
            ->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");
    }

    public function test_a_client_that_asks_for_read_only_offers_no_higher_level(): void {
        $this->actingAs($this->user())
            ->get($this->authorizeUrl($this->registerClient(), self::VERIFIER, ['read']))
            ->assertViewHas('requestedLevel', AccessLevel::Read)
            ->assertViewHas('levels', [AccessLevel::Read]);
    }

    public function test_a_client_that_asks_for_no_scope_may_be_narrowed_down_from_everything(): void {
        $this->actingAs($this->user())
            ->get($this->authorizeUrl($this->registerClient(), self::VERIFIER, null))
            ->assertViewHas('levels', [AccessLevel::Read, AccessLevel::Propose]);
    }

    public function test_offline_access_is_accepted_and_not_a_level(): void {
        $this->actingAs($this->user())
            ->get($this->authorizeUrl($this->registerClient(), self::VERIFIER, ['read', 'offline_access']))
            ->assertViewHas('requestedLevel', AccessLevel::Read);
    }

    public function test_an_unknown_scope_redirects_with_invalid_scope(): void {
        $response = $this->actingAs($this->user())
            ->get($this->authorizeUrl($this->registerClient(), self::VERIFIER, ['read', 'admin']))
            ->assertRedirect();
        $query = $this->redirectQuery((string) $response->headers->get('Location'));

        self::assertSame('invalid_scope', $query['error']);
        self::assertSame('xyz', $query['state']);
        self::assertSame('https://app.test', $query['iss']);
    }

    public function test_pkce_is_required(): void {
        $clientId = $this->registerClient();
        $url = str_replace(['&code_challenge=' . self::challenge(self::VERIFIER), '&code_challenge_method=S256'], '', $this->authorizeUrl($clientId, self::VERIFIER));

        $this->actingAs($this->user())->getJson($url)->assertStatus(400)->assertJsonPath('error', 'invalid_request');
    }

    public function test_only_the_s256_method_is_accepted(): void {
        $clientId = $this->registerClient();
        $url = str_replace('code_challenge_method=S256', 'code_challenge_method=plain', $this->authorizeUrl($clientId, self::VERIFIER));

        $response = $this->actingAs($this->user())->get($url)->assertRedirect();
        $query = $this->redirectQuery((string) $response->headers->get('Location'));

        self::assertSame('invalid_request', $query['error']);
        self::assertSame('xyz', $query['state']);
        self::assertSame('https://app.test', $query['iss']);
        self::assertStringStartsWith(self::REDIRECT_URI, (string) $response->headers->get('Location'));
    }

    public function test_the_resource_must_equal_the_mcp_url(): void {
        $clientId = $this->registerClient();

        foreach (['https://app.test/other', 'https://app.test/mcp/', 'https://evil.example/mcp', 'http://app.test/mcp'] as $resource) {
            $response = $this->actingAs($this->user())->get($this->authorizeUrl($clientId, self::VERIFIER, resource: $resource))->assertRedirect();
            $query = $this->redirectQuery((string) $response->headers->get('Location'));

            self::assertSame('invalid_target', $query['error'], $resource);
            self::assertSame('https://app.test', $query['iss']);
        }
    }

    public function test_a_missing_resource_is_accepted_unless_it_is_required(): void {
        $clientId = $this->registerClient();
        $url = str_replace('&resource=' . rawurlencode(AiConnector::mcpUrl()), '', $this->authorizeUrl($clientId, self::VERIFIER));

        $this->actingAs($this->user())->get($url)->assertOk();

        config(['ai-connector.require_resource' => true]);

        $response = $this->actingAs($this->user())->get($url)->assertRedirect();
        self::assertSame('invalid_target', $this->redirectQuery((string) $response->headers->get('Location'))['error']);
    }

    public function test_a_redirect_uri_the_client_did_not_register_is_not_used(): void {
        $clientId = $this->registerClient();
        $url = str_replace(rawurlencode(self::REDIRECT_URI), rawurlencode('https://chatgpt.com/connector_platform_oauth_redirect'), $this->authorizeUrl($clientId, self::VERIFIER));

        $this->actingAs($this->user())->getJson($url)->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
    }

    public function test_the_redirect_uri_is_required(): void {
        $clientId = $this->registerClient();
        $url = str_replace('&redirect_uri=' . rawurlencode(self::REDIRECT_URI), '', $this->authorizeUrl($clientId, self::VERIFIER));

        $this->actingAs($this->user())->getJson($url)->assertStatus(400)->assertJsonPath('error', 'invalid_request');
    }

    public function test_an_unknown_client_is_refused(): void {
        $this->actingAs($this->user())
            ->getJson($this->authorizeUrl('2f1c8f6e-3f0e-4b8e-9f43-111111111111', self::VERIFIER))
            ->assertUnauthorized()
            ->assertJsonPath('error', 'invalid_client');
    }

    public function test_a_revoked_client_is_refused(): void {
        $clientId = $this->registerClient();
        DB::table('oauth_clients')->update(['revoked' => 1]);

        $this->actingAs($this->user())->getJson($this->authorizeUrl($clientId, self::VERIFIER))->assertUnauthorized();
    }

    public function test_the_implicit_and_other_response_types_are_not_available(): void {
        $clientId = $this->registerClient();
        $url = str_replace('response_type=code', 'response_type=token', $this->authorizeUrl($clientId, self::VERIFIER));

        $this->actingAs($this->user())->getJson($url)->assertStatus(400);
    }

    public function test_approving_redirects_with_a_code_the_state_and_iss(): void {
        $this->actingAs($this->user())->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))->assertOk();

        $response = $this->post('/oauth/authorize', ['auth_token' => session('ai-connector.authorization.token'), 'level' => 'propose'])->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $query = $this->redirectQuery($location);

        self::assertStringStartsWith(self::REDIRECT_URI . '?', $location);
        self::assertNotSame('', $query['code']);
        self::assertSame('xyz', $query['state']);
        self::assertSame('https://app.test', $query['iss']);
    }

    public function test_denying_redirects_with_access_denied_the_state_and_iss(): void {
        $this->actingAs($this->user())->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))->assertOk();

        $response = $this->delete('/oauth/authorize', ['auth_token' => session('ai-connector.authorization.token')])->assertRedirect();
        $query = $this->redirectQuery((string) $response->headers->get('Location'));

        self::assertSame('access_denied', $query['error']);
        self::assertSame('xyz', $query['state']);
        self::assertSame('https://app.test', $query['iss']);
        self::assertSame(0, DB::table('oauth_auth_codes')->count());
    }

    /** @return array<string, array{AccessLevel, list<string>|null, list<string>}> */
    public static function levels(): array {
        return [
            'read chosen, both asked' => [AccessLevel::Read, ['read', 'propose'], ['read']],
            'propose chosen, both asked' => [AccessLevel::Propose, ['read', 'propose'], ['read', 'propose']],
            'propose chosen, read asked' => [AccessLevel::Propose, ['read'], ['read']],
            'propose asked alone includes read' => [AccessLevel::Propose, ['propose'], ['read', 'propose']],
            'read chosen, propose asked alone' => [AccessLevel::Read, ['propose'], ['read']],
            'propose chosen, nothing asked' => [AccessLevel::Propose, null, ['read', 'propose']],
        ];
    }

    /**
     * @param  list<string>|null  $asked
     * @param  list<string>  $expected
     */
    #[DataProvider('levels')]
    public function test_the_person_may_grant_less_than_asked_never_more(AccessLevel $chosen, ?array $asked, array $expected): void {
        $this->connect($this->user(), $chosen, $asked);

        $scopes = json_decode(self::str(DB::table('oauth_access_tokens')->value('scopes')), true);

        self::assertSame($expected, $scopes);
    }

    public function test_no_choice_means_read_only(): void {
        $this->actingAs($this->user())->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))->assertOk();
        $response = $this->post('/oauth/authorize', ['auth_token' => session('ai-connector.authorization.token')])->assertRedirect();
        $code = $this->redirectQuery((string) $response->headers->get('Location'))['code'];

        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => DB::table('oauth_clients')->value('id'),
            'redirect_uri' => self::REDIRECT_URI,
            'code' => $code,
            'code_verifier' => self::VERIFIER,
        ])->assertOk();

        self::assertSame(['read'], json_decode(self::str(DB::table('oauth_access_tokens')->value('scopes')), true));
    }

    public function test_the_rule_about_who_may_connect_applies_before_the_consent_screen(): void {
        AiConnector::authorizeUsing(static fn (): bool => false);

        $this->actingAs($this->user())->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))->assertForbidden();
    }

    public function test_the_rule_about_who_may_connect_applies_at_the_approval_too(): void {
        $user = $this->user();
        $this->actingAs($user)->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))->assertOk();
        $token = session('ai-connector.authorization.token');

        AiConnector::authorizeUsing(static fn (): bool => false);

        $this->post('/oauth/authorize', ['auth_token' => $token, 'level' => 'read'])->assertForbidden();
        self::assertSame(0, DB::table('oauth_auth_codes')->count());
    }

    public function test_the_rule_receives_the_user(): void {
        $user = $this->user();
        $seen = null;
        AiConnector::authorizeUsing(static function (Authenticatable $candidate) use (&$seen): bool {
            $seen = $candidate->getAuthIdentifier();

            return true;
        });

        $this->actingAs($user)->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))->assertOk();

        self::assertSame($user->getKey(), $seen);
    }

    public function test_the_approval_is_used_once(): void {
        $this->actingAs($this->user())->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))->assertOk();
        $token = session('ai-connector.authorization.token');

        $this->post('/oauth/authorize', ['auth_token' => $token, 'level' => 'read'])->assertRedirect();
        $this->postJson('/oauth/authorize', ['auth_token' => $token, 'level' => 'read'])->assertStatus(400)->assertJsonPath('error', 'invalid_request');

        self::assertSame(1, DB::table('oauth_auth_codes')->count());
    }

    public function test_the_approval_needs_the_token_of_the_consent_screen(): void {
        $this->actingAs($this->user())->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))->assertOk();

        $this->postJson('/oauth/authorize', ['auth_token' => 'guess', 'level' => 'read'])->assertStatus(400);
        $this->postJson('/oauth/authorize', ['level' => 'read'])->assertStatus(400);
        self::assertSame(0, DB::table('oauth_auth_codes')->count());
    }

    public function test_a_stale_approval_is_refused(): void {
        $this->actingAs($this->user())->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))->assertOk();
        $token = session('ai-connector.authorization.token');

        $this->travel(11)->minutes();

        $this->postJson('/oauth/authorize', ['auth_token' => $token, 'level' => 'read'])->assertStatus(400);
    }

    public function test_the_approval_belongs_to_the_person_who_saw_the_screen(): void {
        $this->actingAs($this->user('Alice'))->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))->assertOk();
        $token = session('ai-connector.authorization.token');

        $this->actingAs($this->user('Bob'))->postJson('/oauth/authorize', ['auth_token' => $token, 'level' => 'read'])->assertStatus(400);
        self::assertSame(0, DB::table('oauth_auth_codes')->count());
    }

    public function test_a_concurrent_request_that_writes_back_an_older_session_does_not_drop_the_pending_request(): void {
        $page = $this->actingAs($this->user())->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))->assertOk();

        // Another request of the same person read the session before the consent screen and stores it after it.
        $this->flushSession();

        $this->post('/oauth/authorize', ['auth_token' => self::authToken((string) $page->baseResponse->getContent()), 'level' => 'read'])->assertRedirect();
        self::assertSame(1, DB::table('oauth_auth_codes')->count());
    }

    public function test_the_session_holds_only_the_token_of_the_consent_screen(): void {
        $page = $this->actingAs($this->user())->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))->assertOk();

        self::assertSame(['token' => self::authToken((string) $page->baseResponse->getContent())], session('ai-connector.authorization'));
    }

    public function test_someone_elses_token_leaves_the_pending_request_to_its_owner(): void {
        $alice = $this->user('Alice');
        $this->actingAs($alice)->get($this->authorizeUrl($this->registerClient(), self::VERIFIER))->assertOk();
        $token = session('ai-connector.authorization.token');

        $this->actingAs($this->user('Bob'))->postJson('/oauth/authorize', ['auth_token' => $token, 'level' => 'read'])->assertStatus(400);
        $this->actingAs($alice)->post('/oauth/authorize', ['auth_token' => $token, 'level' => 'read'])->assertRedirect();

        self::assertSame(1, DB::table('oauth_auth_codes')->count());
    }

    private static function authToken(string $page): string {
        return preg_match('/name="auth_token" value="([^"]+)"/', $page, $match) === 1 ? $match[1] : throw new LogicException('The consent screen has no token.');
    }

    public function test_approving_without_signing_in_is_refused(): void {
        $this->postJson('/oauth/authorize', ['auth_token' => 'x', 'level' => 'read'])->assertUnauthorized();
        $this->deleteJson('/oauth/authorize', ['auth_token' => 'x'])->assertUnauthorized();
    }

    public function test_a_missing_consent_view_is_a_loud_configuration_error(): void {
        config(['ai-connector.consent.view' => 'no.such.view']);
        $this->withoutExceptionHandling();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/^The consent view \[no\.such\.view\] does not exist/');

        $this->actingAs($this->user())->get($this->authorizeUrl($this->registerClient(), self::VERIFIER));
    }

    public function test_passports_own_routes_are_off_by_default(): void {
        self::assertFalse(Route::has('passport.token'));
        self::assertFalse(Route::has('passport.authorizations.authorize'));
        self::assertTrue(Route::has('ai-connector.token'));
    }

    public function test_the_authorize_endpoint_is_throttled(): void {
        config(['ai-connector.throttle.authorize_per_minute' => 2]);
        $url = $this->authorizeUrl($this->registerClient(), self::VERIFIER);

        $this->get($url)->assertRedirect();
        $this->get($url)->assertRedirect();
        $this->get($url)->assertTooManyRequests();
    }
}
