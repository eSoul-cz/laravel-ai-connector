<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Feature;

use DateInterval;
use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

final class TokenTest extends TestCase
{
    private const string VERIFIER = 'a-verifier-that-is-long-enough-for-pkce-0123456789-abcdef';

    /**
     * The token request of an authorization code, with everything the client sends.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function exchange(string $clientId, string $verifier, string $code, array $overrides = []): array {
        return [...[
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
            'code' => $code,
            'code_verifier' => $verifier,
            'resource' => AiConnector::mcpUrl(),
        ], ...$overrides];
    }

    private function code(string $clientId, string $verifier): string {
        $this->actingAs($this->user())->get($this->authorizeUrl($clientId, $verifier))->assertOk();
        $location = (string) $this->post('/oauth/authorize', ['auth_token' => session('ai-connector.authorization.token'), 'level' => 'propose'])
            ->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return self::str($query['code'] ?? null);
    }

    public function test_the_code_is_exchanged_for_bound_tokens_with_the_lifetimes_of_the_decision(): void {
        $response = $this->postJson('/oauth/token', $this->exchange($clientId = $this->registerClient(), self::VERIFIER, $this->code($clientId, self::VERIFIER)))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('expires_in', 3600);

        self::assertNotSame('', self::str($response->json('access_token')));
        self::assertNotSame('', self::str($response->json('refresh_token')));

        $token = DB::table('oauth_access_tokens')->first();
        self::assertNotNull($token);
        self::assertSame('https://app.test/mcp', $token->resource);
        self::assertSame($clientId, $token->client_id);
        self::assertEqualsWithDelta(Carbon::now()->addHour()->getTimestamp(), self::timestamp($token->expires_at), 10);

        $refresh = DB::table('oauth_refresh_tokens')->first();
        self::assertNotNull($refresh);
        self::assertEqualsWithDelta(Carbon::now()->addDays(30)->getTimestamp(), self::timestamp($refresh->expires_at), 10);
    }

    public function test_the_token_endpoint_does_not_cache(): void {
        $this->postJson('/oauth/token', ['grant_type' => 'authorization_code'])
            ->assertStatus(400)
            ->assertHeader('Pragma', 'no-cache');
    }

    public function test_the_resource_at_the_token_endpoint_must_equal_the_mcp_url(): void {
        $clientId = $this->registerClient();
        $code = $this->code($clientId, self::VERIFIER);

        $this->postJson('/oauth/token', $this->exchange($clientId, self::VERIFIER, $code, ['resource' => 'https://app.test/other']))
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_target');
        $this->postJson('/oauth/token', $this->exchange($clientId, self::VERIFIER, $code, ['resource' => ['https://app.test/mcp']]))
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_target');
        self::assertSame(0, DB::table('oauth_access_tokens')->count());
    }

    public function test_a_missing_resource_is_bound_to_the_mcp_url_anyway_unless_it_is_required(): void {
        $clientId = $this->registerClient();
        $request = $this->exchange($clientId, self::VERIFIER, $this->code($clientId, self::VERIFIER));
        unset($request['resource']);

        config(['ai-connector.require_resource' => true]);
        $this->postJson('/oauth/token', $request)->assertStatus(400)->assertJsonPath('error', 'invalid_target');

        config(['ai-connector.require_resource' => false]);
        $this->postJson('/oauth/token', $request)->assertOk();
        self::assertSame('https://app.test/mcp', DB::table('oauth_access_tokens')->value('resource'));
    }

    public function test_a_wrong_pkce_verifier_is_refused(): void {
        $clientId = $this->registerClient();

        $this->postJson('/oauth/token', $this->exchange($clientId, 'another-verifier-that-is-long-enough-for-pkce-9876543210-zyxw', $this->code($clientId, self::VERIFIER)))
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');
    }

    public function test_the_verifier_is_required(): void {
        $clientId = $this->registerClient();
        $request = $this->exchange($clientId, self::VERIFIER, $this->code($clientId, self::VERIFIER));
        unset($request['code_verifier']);

        $this->postJson('/oauth/token', $request)->assertStatus(400);
    }

    public function test_a_code_works_once(): void {
        $clientId = $this->registerClient();
        $request = $this->exchange($clientId, self::VERIFIER, $this->code($clientId, self::VERIFIER));

        $this->postJson('/oauth/token', $request)->assertOk();
        $this->postJson('/oauth/token', $request)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_a_code_is_for_the_client_that_asked_and_for_its_redirect_uri(): void {
        $clientId = $this->registerClient();
        $other = $this->registerClient('Other');
        $code = $this->code($clientId, self::VERIFIER);

        $this->postJson('/oauth/token', $this->exchange($other, self::VERIFIER, $code))->assertStatus(400);
        $this->postJson('/oauth/token', $this->exchange($clientId, self::VERIFIER, $code, ['redirect_uri' => 'https://chatgpt.com/connector_platform_oauth_redirect']))->assertStatus(400);
    }

    public function test_a_code_expires(): void {
        config(['ai-connector.tokens.auth_code_ttl_minutes' => 0]);
        $clientId = $this->registerClient();
        $request = $this->exchange($clientId, self::VERIFIER, $this->code($clientId, self::VERIFIER));

        sleep(1);

        $this->postJson('/oauth/token', $request)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    /** @return list<array{string}> */
    public static function otherGrants(): array {
        return [['client_credentials'], ['password'], ['implicit'], ['urn:ietf:params:oauth:grant-type:device_code']];
    }

    #[DataProvider('otherGrants')]
    public function test_no_other_grant_is_available(string $grant): void {
        $this->postJson('/oauth/token', ['grant_type' => $grant, 'client_id' => $this->registerClient(), 'username' => 'a', 'password' => 'b'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'unsupported_grant_type');
    }

    public function test_a_refresh_token_is_replaced_on_every_use_and_the_old_one_dies(): void {
        $this->connect($this->user());
        $clientId = $this->clientId;
        $first = $this->refreshToken;

        $second = $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $first, 'resource' => AiConnector::mcpUrl()])
            ->assertOk();
        $newRefresh = self::str($second->json('refresh_token'));

        self::assertNotSame($first, $newRefresh);
        self::assertSame(3600, $second->json('expires_in'));

        // The replaced token does not work any more, the new one does.
        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $first])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $newRefresh])->assertOk();
    }

    public function test_every_use_gives_the_new_refresh_token_a_fresh_30_days(): void {
        $this->connect($this->user());
        $first = DB::table('oauth_refresh_tokens')->first();

        sleep(2);
        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $this->refreshToken])->assertOk();

        $expires = DB::table('oauth_refresh_tokens')->orderBy('expires_at')->get()
            ->map(static fn (object $row): int => self::timestamp($row->expires_at))
            ->values()
            ->all();
        self::assertCount(2, $expires);
        self::assertNotNull($first);
        self::assertGreaterThan($expires[0], $expires[1]);
        self::assertEqualsWithDelta(Carbon::now()->addDays(30)->getTimestamp(), $expires[1], 10);
    }

    public function test_a_refresh_token_that_is_not_used_for_its_lifetime_expires(): void {
        config(['ai-connector.tokens.refresh_ttl_days' => 0]);
        $this->connect($this->user());

        sleep(1);

        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $this->refreshToken])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');
    }

    public function test_the_refreshed_access_token_is_bound_to_the_resource_too_and_the_old_one_is_revoked(): void {
        $access = $this->connect($this->user());

        $refreshed = $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $this->refreshToken])->assertOk();

        self::assertSame(2, DB::table('oauth_access_tokens')->count());
        self::assertSame(['https://app.test/mcp'], DB::table('oauth_access_tokens')->pluck('resource')->unique()->values()->all());
        self::assertSame(1, DB::table('oauth_access_tokens')->where('revoked', 1)->count());

        $this->mcp($access, 'tools/list')->assertUnauthorized();
        $this->mcp(self::str($refreshed->json('access_token')), 'tools/list')->assertOk();
    }

    public function test_refreshing_with_another_resource_is_refused(): void {
        $this->connect($this->user());

        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $this->refreshToken, 'resource' => 'https://evil.example/mcp'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_target');
    }

    public function test_a_revoked_connection_cannot_be_refreshed(): void {
        $this->connect($this->user());

        DB::table('oauth_access_tokens')->update(['revoked' => 1]);

        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $this->refreshToken])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');
    }

    public function test_a_refresh_token_of_a_revoked_client_is_refused(): void {
        $this->connect($this->user());

        DB::table('oauth_clients')->update(['revoked' => 1]);

        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $this->refreshToken])->assertUnauthorized();
    }

    public function test_the_clients_last_use_is_recorded_when_it_gets_a_token(): void {
        $clientId = $this->registerClient();
        self::assertNull(DB::table('oauth_clients')->value('last_used_at'));

        $this->postJson('/oauth/token', $this->exchange($clientId, self::VERIFIER, $this->code($clientId, self::VERIFIER)))->assertOk();

        self::assertEqualsWithDelta(time(), self::timestamp(DB::table('oauth_clients')->value('last_used_at')), 10);
    }

    public function test_passports_own_lifetimes_and_server_are_not_touched(): void {
        $this->connect($this->user());

        self::assertSame(1, Passport::tokensExpireIn()->y);
        self::assertSame(1, Passport::refreshTokensExpireIn()->y);
        self::assertSame(1, Passport::personalAccessTokensExpireIn()->y);

        // Passport's own authorization server (for the project's API) still has all of its grants and the year-long lifetimes.
        $server = $this->laravel()->make(AuthorizationServer::class);
        $grants = new ReflectionProperty($server, 'grantTypeAccessTokenTTL')->getValue($server);

        self::assertIsArray($grants);
        self::assertInstanceOf(DateInterval::class, $grants['authorization_code']);
        self::assertSame(1, $grants['authorization_code']->y);
        self::assertArrayHasKey('client_credentials', $grants);
    }

    public function test_a_public_client_cannot_authenticate_with_a_secret(): void {
        $clientId = $this->registerClient();
        $request = $this->exchange($clientId, self::VERIFIER, $this->code($clientId, self::VERIFIER), ['client_secret' => 'anything']);

        // The secret is ignored: the client is public and PKCE is what protects the exchange.
        $this->postJson('/oauth/token', $request)->assertOk();
    }
}
