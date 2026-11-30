<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests;

use ESoul\LaravelAiConnector\AccessLevel;
use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\AiConnectorServiceProvider;
use ESoul\LaravelAiConnector\Tests\Fixtures\TestServer;
use ESoul\LaravelAiConnector\Tests\Fixtures\User;
use Illuminate\Auth\AuthManager;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Illuminate\View\Factory as ViewFactory;
use Laravel\Mcp\Server\McpServiceProvider;
use Laravel\Passport\PassportServiceProvider;
use LogicException;
use Orchestra\Testbench\TestCase as Orchestra;
use Symfony\Component\HttpFoundation\Response;

/**
 * The package on a Laravel application with Passport and laravel/mcp, a throw-away key pair, a user model, a login route, the
 * project's consent view (a stub) and an MCP server behind the package's middleware. `connect()` walks the whole flow the way an
 * assistant does it: registration, consent, token.
 */
abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    public const string REDIRECT_URI = 'https://claude.ai/api/mcp/auth_callback';

    public const string BASE_URL = 'https://app.test';

    /** The refresh token of the last connect() call. */
    protected string $refreshToken = '';

    /** The client id of the last connect() call. */
    protected string $clientId = '';

    /** @var array{private: string, public: string}|null */
    private static ?array $keys = null;

    protected function setUp(): void {
        parent::setUp();

        // Laravel 13 names it `useOrigin()` and deprecates `forceRootUrl()`: see rootUrl().
        $this->rootUrl(self::BASE_URL);
        URL::forceScheme('https');
        AiConnector::flush();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void {
        AiConnector::flush();

        parent::tearDown();
    }

    /** Sets the root URL the application generates its links from (Laravel 13 calls it `useOrigin()`, Laravel 12 `forceRootUrl()`). */
    protected function rootUrl(string $url): void {
        // The callable form keeps the suite running on both without a deprecation.
        call_user_func([$this->laravel()->make(UrlGenerator::class), 'forceRootUrl'], $url);
    }

    /** @return list<class-string> */
    protected function getPackageProviders($app): array {
        return [PassportServiceProvider::class, McpServiceProvider::class, AiConnectorServiceProvider::class];
    }

    /** @param  Application  $app */
    protected function defineEnvironment($app): void {
        self::$keys ??= self::generateKeys();

        $config = $app->make(Repository::class);
        $config->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $config->set('app.url', self::BASE_URL);
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]);
        $config->set('auth.providers.users.model', User::class);
        $config->set('auth.guards.api', ['driver' => 'passport', 'provider' => 'users']);
        $config->set('passport.private_key', self::$keys['private']);
        $config->set('passport.public_key', self::$keys['public']);
        $config->set('ai-connector.enabled', true);
        $config->set('ai-connector.login_route', 'test.login');
        $config->set('ai-connector.consent.view', 'consent');
        $config->set('cache.default', 'array');
        $config->set('session.driver', 'array');

        $app->make(ViewFactory::class)->getFinder()->addLocation(__DIR__ . '/Fixtures/views');
    }

    protected function defineDatabaseMigrations(): void {
        Schema::create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });
    }

    protected function defineRoutes($router): void {
        /** @var Router $router */
        $router->get('/test-login', static fn (): string => 'login')->name('test.login');
        $router->get('/api/me', static fn (): string => 'api')->middleware('auth:api');

        AiConnector::route(TestServer::class);
    }

    protected function laravel(): Application {
        return $this->app ?? throw new LogicException('The application is not booted.');
    }

    protected function forgetGuards(): void {
        $this->laravel()->make(AuthManager::class)->forgetGuards();
    }

    protected static function str(mixed $value): string {
        return is_string($value) ? $value : throw new LogicException('Expected a string, got ' . get_debug_type($value) . '.');
    }

    protected static function timestamp(mixed $column): int {
        return Carbon::parse(self::str($column))->getTimestamp();
    }

    protected function user(string $name = 'Alice'): User {
        return User::query()->firstOrCreate(['email' => strtolower($name) . '@example.com'], ['name' => $name, 'password' => 'secret']);
    }

    /**
     * Registers an assistant (DCR), lets `$user` approve it at `$level` and exchanges the code.
     *
     * @param  list<string>|null  $scopes  what the client asks for; null leaves the scope out of the request
     * @return string the access token
     */
    protected function connect(Authenticatable $user, AccessLevel $level = AccessLevel::Propose, ?array $scopes = ['read', 'propose'], ?string $clientId = null): string {
        $clientId ??= $this->registerClient();
        $this->clientId = $clientId;
        $verifier = bin2hex(random_bytes(32));

        $this->actingAs($user)->get($this->authorizeUrl($clientId, $verifier, $scopes))->assertOk();

        $redirect = $this->post('/oauth/authorize', ['auth_token' => session('ai-connector.authorization.token'), 'level' => $level->value])
            ->assertRedirect()
            ->headers->get('Location');

        parse_str((string) parse_url((string) $redirect, PHP_URL_QUERY), $callback);

        $token = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
            'code' => $callback['code'] ?? '',
            'code_verifier' => $verifier,
            'resource' => AiConnector::mcpUrl(),
        ])->assertOk();

        $this->refreshToken = self::str($token->json('refresh_token'));

        // The browser session is the person's, not the assistant's: later requests carry the token only.
        $this->forgetGuards();
        $this->flushSession();

        return self::str($token->json('access_token'));
    }

    /** @param  list<string>|null  $scopes */
    protected function authorizeUrl(string $clientId, string $verifier, ?array $scopes = ['read', 'propose'], string $resource = ''): string {
        $query = [
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
            'code_challenge' => self::challenge($verifier),
            'code_challenge_method' => 'S256',
            'state' => 'xyz',
            'resource' => $resource === '' ? AiConnector::mcpUrl() : $resource,
        ];

        if ($scopes !== null) {
            $query['scope'] = implode(' ', $scopes);
        }

        return '/oauth/authorize?' . http_build_query($query);
    }

    protected static function challenge(string $verifier): string {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    protected function registerClient(string $name = 'Claude'): string {
        return self::str($this->postJson('/oauth/register', ['client_name' => $name, 'redirect_uris' => [self::REDIRECT_URI]])
            ->assertCreated()
            ->json('client_id'));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return TestResponse<Response>
     */
    protected function mcp(?string $token, string $method, array $params = [], string $accept = 'application/json, text/event-stream'): TestResponse {
        $this->forgetGuards();

        $headers = ['Accept' => $accept];

        if ($token !== null) {
            $headers['Authorization'] = "Bearer {$token}";
        }

        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], $headers);
    }

    /** @return array{private: string, public: string} */
    private static function generateKeys(): array {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        if ($key === false || $details === false || ! openssl_pkey_export($key, $private) || ! is_string($private) || ! is_string($details['key'])) {
            throw new LogicException('Cannot generate the test key pair.');
        }

        return ['private' => $private, 'public' => $details['key']];
    }
}
