<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Feature;

use ESoul\LaravelAiConnector\AccessLevel;
use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Auth\ConnectorAccessToken;
use ESoul\LaravelAiConnector\Auth\ConnectorGuard;
use ESoul\LaravelAiConnector\Http\Middleware\AuthenticateConnector;
use ESoul\LaravelAiConnector\Tests\Fixtures\TestServer;
use ESoul\LaravelAiConnector\Tests\Fixtures\User;
use ESoul\LaravelAiConnector\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Mcp\Server\Middleware\ValidateMcpHeaders;
use Laravel\Passport\Passport;
use ReflectionProperty;

final class GuardTest extends TestCase
{
    /** @return array<array-key, mixed> */
    private function whoami(string $token): array {
        $response = $this->mcp($token, 'tools/call', ['name' => 'whoami', 'arguments' => (object) []])->assertOk();
        $text = $response->json('result.content.0.text');

        $decoded = json_decode(is_string($text) ? $text : '', true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function test_a_connection_acts_as_its_user_with_the_level_it_was_granted(): void {
        $user = $this->user();

        self::assertSame(['user' => $user->id, 'level' => 'propose', 'scopes' => ['read', 'propose']], $this->whoami($this->connect($user)));
    }

    public function test_a_read_only_connection_says_so(): void {
        $user = $this->user();

        self::assertSame(['user' => $user->id, 'level' => 'read', 'scopes' => ['read']], $this->whoami($this->connect($user, AccessLevel::Read)));
    }

    public function test_the_scopes_and_the_level_are_exposed_to_callers(): void {
        $user = $this->user();
        $access = $this->connect($user, AccessLevel::Read);

        $this->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$access}");
        $request = Request::create('/mcp', 'POST', server: ['HTTP_AUTHORIZATION' => "Bearer {$access}"]);
        $this->laravel()->instance('request', $request);

        $resolved = Auth::guard(AiConnector::GUARD)->user();
        $token = AiConnector::accessToken($resolved);

        self::assertInstanceOf(User::class, $resolved);
        self::assertInstanceOf(ConnectorAccessToken::class, $token);
        self::assertSame(AccessLevel::Read, $token->level());
        self::assertTrue($token->can('read'));
        self::assertTrue($token->cant('propose'));
        self::assertFalse($token->canPropose());
        self::assertSame('https://app.test/mcp', $token->resource);
        self::assertSame($this->clientId, $token->clientId);
        self::assertTrue($resolved->tokenCan('read'));
        self::assertTrue($resolved->tokenCant('propose'));
        self::assertNull(AiConnector::accessToken(null));
        self::assertNull(AiConnector::accessToken($user));
    }

    public function test_the_guard_is_the_one_of_the_package(): void {
        self::assertInstanceOf(ConnectorGuard::class, Auth::guard(AiConnector::GUARD));
        self::assertSame('passport', config('auth.guards.api.driver'));
    }

    public function test_an_unauthenticated_request_gets_401_json_with_the_challenge_whatever_it_accepts(): void {
        $challenge = 'Bearer realm="mcp", resource_metadata="https://app.test/.well-known/oauth-protected-resource/mcp", scope="read propose"';

        foreach (['application/json, text/event-stream', 'text/html', '*/*', 'text/event-stream', ''] as $accept) {
            $response = $this->mcp(null, 'tools/list', accept: $accept)
                ->assertUnauthorized()
                ->assertHeader('WWW-Authenticate', $challenge)
                ->assertJsonPath('error', 'unauthorized');

            self::assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'), "Accept: {$accept}");
        }
    }

    public function test_a_browser_style_request_without_a_json_accept_is_not_redirected_to_a_login(): void {
        $response = $this->call('POST', '/mcp', [], [], [], ['HTTP_ACCEPT' => 'text/html', 'CONTENT_TYPE' => 'application/json'], '{}');

        $response->assertUnauthorized();
        self::assertFalse($response->headers->has('Location'));
        self::assertFalse(\Illuminate\Support\Facades\Route::has('login'));
    }

    public function test_a_token_that_does_not_authenticate_is_an_invalid_token(): void {
        $this->mcp('not-a-token', 'tools/list')
            ->assertUnauthorized()
            ->assertJsonPath('error', 'invalid_token')
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="https://app.test/.well-known/oauth-protected-resource/mcp", scope="read propose", error="invalid_token"');
    }

    public function test_the_challenge_of_the_package_is_the_only_one_and_authentication_comes_first(): void {
        $header = (string) $this->mcp(null, 'tools/list')->headers->get('WWW-Authenticate');

        self::assertStringContainsString('scope="read propose"', $header);
        self::assertSame(1, substr_count($header, 'Bearer'));

        $router = $this->laravel()->make(Router::class);
        $post = collect($router->getRoutes()->getRoutes())
            ->first(static fn (Route $candidate): bool => $candidate->uri() === 'mcp' && in_array('POST', $candidate->methods(), true));
        self::assertNotNull($post);
        $middleware = $router->gatherRouteMiddleware($post);

        self::assertSame(['ai-connector.enabled', 'ai-connector.auth'], array_slice((array) $post->action['middleware'], 0, 2));
        self::assertNotContains(AddWwwAuthenticateHeader::class, $middleware);
        self::assertContains(ValidateMcpHeaders::class, $middleware);
        self::assertLessThan(
            (int) array_search(ValidateMcpHeaders::class, $middleware, true),
            (int) array_search(AuthenticateConnector::class, $middleware, true),
        );
    }

    public function test_the_get_and_delete_routes_of_the_endpoint_are_behind_the_switch_and_the_guard(): void {
        $token = $this->connect($this->user());

        foreach (['GET', 'DELETE'] as $verb) {
            $this->forgetGuards();
            $this->call($verb, '/mcp')->assertUnauthorized()->assertJsonPath('error', 'unauthorized');

            // Authenticated, the answer is the 405 of laravel/mcp.
            $this->forgetGuards();
            $this->call($verb, '/mcp', server: ['HTTP_AUTHORIZATION' => "Bearer {$token}"])->assertStatus(405);

            config(['ai-connector.enabled' => false]);
            $this->forgetGuards();
            $this->call($verb, '/mcp')->assertNotFound();
            config(['ai-connector.enabled' => true]);
        }
    }

    public function test_a_route_with_the_same_path_on_another_domain_is_left_alone(): void {
        $router = $this->laravel()->make(Router::class);
        $foreign = $router->get('mcp', static fn (): string => 'foreign')->domain('other.test');

        AiConnector::route(TestServer::class);

        self::assertNotContains('ai-connector.enabled', (array) ($foreign->action['middleware'] ?? []));
        self::assertNotContains('ai-connector.auth', (array) ($foreign->action['middleware'] ?? []));
    }

    public function test_the_package_leaves_the_challenge_resolver_of_other_mcp_servers_alone(): void {
        $resolver = new ReflectionProperty(AddWwwAuthenticateHeader::class, 'resourceMetadataUrlResolver');

        self::assertNull($resolver->getValue());
    }

    public function test_a_revoked_token_is_refused_at_once(): void {
        $access = $this->connect($this->user());
        $this->mcp($access, 'tools/list')->assertOk();

        DB::table('oauth_access_tokens')->update(['revoked' => 1]);

        $this->mcp($access, 'tools/list')->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    }

    public function test_an_expired_token_is_refused(): void {
        config(['ai-connector.tokens.access_ttl_minutes' => 0]);
        $access = $this->connect($this->user());

        sleep(1);

        $this->mcp($access, 'tools/list')->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    }

    public function test_a_token_of_a_revoked_client_is_refused(): void {
        $access = $this->connect($this->user());

        DB::table('oauth_clients')->update(['revoked' => 1]);

        $this->mcp($access, 'tools/list')->assertUnauthorized();
    }

    public function test_a_token_bound_to_another_resource_is_refused(): void {
        $access = $this->connect($this->user());

        DB::table('oauth_access_tokens')->update(['resource' => 'https://app.test/other']);
        $this->mcp($access, 'tools/list')->assertUnauthorized();

        DB::table('oauth_access_tokens')->update(['resource' => null]);
        $this->mcp($access, 'tools/list')->assertUnauthorized();
    }

    public function test_a_token_is_refused_when_the_mcp_url_changes(): void {
        $access = $this->connect($this->user());
        $this->mcp($access, 'tools/list')->assertOk();

        config(['ai-connector.path' => 'admin/mcp']);

        $this->mcp($access, 'tools/list')->assertUnauthorized();
    }

    public function test_a_token_without_the_read_scope_is_refused(): void {
        $access = $this->connect($this->user());

        DB::table('oauth_access_tokens')->update(['scopes' => json_encode(['something-else'])]);
        $this->mcp($access, 'tools/list')->assertUnauthorized();

        DB::table('oauth_access_tokens')->update(['scopes' => json_encode([])]);
        $this->mcp($access, 'tools/list')->assertUnauthorized();
    }

    public function test_a_token_of_a_user_that_is_gone_is_refused(): void {
        $user = $this->user();
        $access = $this->connect($user);

        $user->delete();

        $this->mcp($access, 'tools/list')->assertUnauthorized();
    }

    public function test_a_token_of_a_client_that_is_not_of_this_package_is_refused(): void {
        $access = $this->connect($this->user());

        DB::table('oauth_clients')->update(['provider' => null]);

        $this->mcp($access, 'tools/list')->assertUnauthorized();
    }

    public function test_a_token_of_the_projects_own_passport_api_is_refused_on_the_connector(): void {
        $user = $this->user();
        Passport::client()->forceFill([
            'name' => 'Personal', 'secret' => 'secret', 'provider' => null, 'redirect_uris' => [],
            'grant_types' => ['personal_access'], 'revoked' => false,
        ])->save();

        $personal = $user->createToken('own api', ['*'])->accessToken;

        // The token is a good one for the project's own API...
        $this->forgetGuards();
        $this->getJson('/api/me', ['Authorization' => "Bearer {$personal}"])->assertOk();

        // ...and worth nothing on the connector.
        $this->mcp($personal, 'tools/list')->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    }

    public function test_a_connector_token_is_refused_on_the_projects_own_api(): void {
        $access = $this->connect($this->user());

        $this->forgetGuards();
        $this->getJson('/api/me', ['Authorization' => "Bearer {$access}"])->assertUnauthorized();
    }

    public function test_the_tool_list_is_served_to_a_connection(): void {
        $this->mcp($this->connect($this->user()), 'tools/list')
            ->assertOk()
            ->assertJsonPath('result.tools.0.name', 'whoami');
    }
}
