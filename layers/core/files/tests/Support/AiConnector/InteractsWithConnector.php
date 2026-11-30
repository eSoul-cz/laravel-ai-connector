<?php

declare(strict_types=1);

namespace Tests\Support\AiConnector;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Domain\AiConnector\ConnectorLevel;
use App\Infrastructure\AiConnector\ConnectorAccess;
use DateTimeImmutable;
use ESoul\LaravelAiConnector\Oauth\AccessTokenRepository;
use ESoul\LaravelAiConnector\Registration\ClientStore;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Bridge\AccessToken;
use Laravel\Passport\Bridge\Client;
use Laravel\Passport\Bridge\Scope;
use League\OAuth2\Server\CryptKey;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Test helpers for the AI connector, the way a project tests its tools (ADR-0004, Decision 14). `actingAsConnector($user, $level)`
 * connects an assistant for the principal (any authenticatable) at the given level without walking the OAuth flow: it registers a client, issues a real access
 * token with a throw-away key pair and uses it as the bearer token of the next calls. The calls go through the real route, guard,
 * limiter, base tool and audit, so a refusal test tests what an assistant would meet.
 *
 *     $this->actingAsConnector($admin, ConnectorLevel::Propose)->callConnectorTool('whoami')->assertOk();
 *
 * Use it in a feature test (a `Tests\TestCase`). The connector is switched on for the test.
 */
trait InteractsWithConnector
{
    /** The bearer token of the connection `actingAsConnector()` made last. */
    protected ?string $connectorToken = null;

    /** The id of the client (the assistant) of that connection. */
    protected ?string $connectorClientId = null;

    /** @var array{private: string, public: string}|null */
    private static ?array $connectorKeys = null;

    /** Switches the connector on and gives Passport a throw-away key pair: what a test needs before it talks to the OAuth endpoints. */
    protected function prepareConnector(): void
    {
        self::$connectorKeys ??= self::generateConnectorKeys();

        config()->set('ai-connector.enabled', true);
        config()->set('passport.private_key', self::$connectorKeys['private']);
        config()->set('passport.public_key', self::$connectorKeys['public']);
    }

    /**
     * Uses another policy for who may connect and who administers (a layer whose principals are not `User`s, a test of the contract).
     * The classes that were built with the old one (the access checks, the handlers of the connector's commands and queries) are dropped, so the next request asks this one.
     */
    protected function useConnectorPrincipalPolicy(ConnectorPrincipalPolicy $policy): void
    {
        app()->instance(ConnectorPrincipalPolicy::class, $policy);
        app()->forgetInstance(ConnectorAccess::class);

        // The handlers of the commands and queries are singletons that were given the policy when they were built.
        foreach (glob(app_path('Domain/CQRS/*/AiConnector/*Handler.php')) ?: [] as $file) {
            $relative = substr($file, strlen(app_path()) + 1, -strlen('.php'));
            app()->forgetInstance('App\\' . str_replace('/', '\\', $relative));
        }
    }

    protected function actingAsConnector(Authenticatable $user, ConnectorLevel $level = ConnectorLevel::Read, string $assistant = 'Claude'): static
    {
        $this->prepareConnector();
        self::$connectorKeys ??= self::generateConnectorKeys();

        $client = app(ClientStore::class)->createDynamic($assistant, ['https://claude.ai/api/mcp/auth_callback'], ['authorization_code', 'refresh_token']);

        $token = new AccessToken((string) $user->getAuthIdentifier(), array_map(
            static fn (string $scope): Scope => new Scope($scope),
            $level === ConnectorLevel::Propose ? ['read', 'propose'] : ['read'],
        ), new Client($client->id, $client->name));
        $token->setIdentifier(bin2hex(random_bytes(40)));
        $token->setExpiryDateTime(new DateTimeImmutable('+1 hour'));
        $token->setPrivateKey(new CryptKey(self::$connectorKeys['private'], null, false));

        app(AccessTokenRepository::class)->persistNewAccessToken($token);

        $this->connectorToken = $token->toString();
        $this->connectorClientId = $client->id;

        return $this;
    }

    /**
     * What a layer's test of the sign-in checks: the login route the layer puts in .env.example (`AI_CONNECTOR_LOGIN_ROUTE`, what a
     * deployment of the variant sets) is the one a signed-out person at the authorize step goes to, and it exists.
     *
     * @return TestResponse<Response> the answer to the guest's authorize request, with that route configured
     */
    protected function guestAtAuthorizeStepWithTheLoginOfEnvExample(): TestResponse
    {
        $this->prepareConnector();
        preg_match('/^AI_CONNECTOR_LOGIN_ROUTE=(\S+)$/m', (string) file_get_contents(base_path('.env.example')), $matches);
        self::assertArrayHasKey(1, $matches, 'The .env.example of this project does not name the login route of the AI connector (AI_CONNECTOR_LOGIN_ROUTE).');
        self::assertTrue(Route::has($matches[1]), "The login route {$matches[1]} of .env.example does not exist.");
        config()->set('ai-connector.login_route', $matches[1]);

        $redirectUri = 'https://claude.ai/api/mcp/auth_callback';
        $clientId = (string) $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [$redirectUri]])->assertCreated()->json('client_id');

        return $this->get('/oauth/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', 'a-verifier-that-is-long-enough-for-pkce-0123456789-abcdef', true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'xyz',
            'scope' => 'read',
            'resource' => url('/mcp'),
        ]));
    }

    /**
     * A JSON-RPC request to the MCP endpoint with the bearer token of the connection (none: an unauthenticated request).
     *
     * @param  array<string, mixed>  $params
     * @return TestResponse<Response>
     */
    protected function connectorRequest(string $method, array $params = [], ?string $token = null): TestResponse
    {
        // A real request starts with no resolved user; the guards of this test process would keep the previous one.
        app('auth')->forgetGuards();

        $headers = ['Accept' => 'application/json, text/event-stream'];
        $token ??= $this->connectorToken;

        if ($token !== null) {
            $headers['Authorization'] = "Bearer {$token}";
        }

        return $this->postJson('/' . trim(config()->string('ai-connector.path'), '/'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], $headers);
    }

    /**
     * Calls a tool of the MCP server as the connection of `actingAsConnector()`.
     *
     * @param  array<string, mixed>  $arguments
     * @param  string|null  $token  the bearer token of another connection (default: the last one `actingAsConnector()` made)
     * @return TestResponse<Response>
     */
    protected function callConnectorTool(string $tool, array $arguments = [], ?string $token = null): TestResponse
    {
        return $this->connectorRequest('tools/call', ['name' => $tool, 'arguments' => $arguments === [] ? (object) [] : $arguments], $token);
    }

    /** Whether a tool call response is a tool error (`isError`), which is how a refusal of a tool reaches the assistant. */
    protected function connectorCallFailed(TestResponse $response): bool
    {
        return $response->json('result.isError') === true;
    }

    /** @return array{private: string, public: string} */
    private static function generateConnectorKeys(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        if ($key === false || $details === false || ! openssl_pkey_export($key, $private) || ! is_string($private) || ! is_string($details['key'])) {
            throw new LogicException('Cannot generate a key pair for the AI connector tests.');
        }

        return ['private' => $private, 'public' => $details['key']];
    }
}
