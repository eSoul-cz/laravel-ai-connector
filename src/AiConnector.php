<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector;

use Closure;
use ESoul\LaravelAiConnector\Auth\ConnectorAccessToken;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\Passport;
use LogicException;

/**
 * The few facts and hooks the rest of the package and the application share: the MCP URL (the OAuth resource), the issuer,
 * the discovery URL, the access token of the user a request authenticated as, and two hooks for the application's own switch
 * and its own rule about who may connect. Hooks are set once while the application boots.
 */
final class AiConnector
{
    public const string GUARD = 'ai-connector';

    /** Marks the OAuth clients of this package (Passport's `provider` column), so no other guard accepts their tokens. */
    public const string CLIENT_PROVIDER = 'ai-connector';

    /** @var (Closure(): bool)|null */
    private static ?Closure $enabled = null;

    /** @var (Closure(Authenticatable): bool)|null */
    private static ?Closure $mayConnect = null;

    /** The provider the package put into the configuration of the guard itself (null: the application defined the guard). */
    private static ?string $managedProvider = null;

    /**
     * Registers the MCP endpoint at the connector path for the given server, behind the package's middleware, which run before
     * everything else on the route: the switch (`ai-connector.enabled`, 404 while off) and the guard (`ai-connector.auth`, 401
     * JSON with the challenge, so a request without a token never reaches the MCP header checks). laravel/mcp's own
     * `WWW-Authenticate` middleware is taken off the route, because the package writes the challenge itself (with the scopes and,
     * for a bad token, `error="invalid_token"`). `Mcp::web()` also registers a GET and a DELETE route on the same URL (they answer
     * 405); both (of the same domain) get the switch and the guard as well, so the endpoint is invisible while off and closed to a stranger on every
     * method. More middleware can be added to the returned (POST) route.
     *
     * @param  class-string<Server>  $server
     */
    public static function route(string $server): Route {
        $route = Mcp::web(trim(config()->string('ai-connector.path'), '/'), $server);

        self::protect($route);

        foreach (app(Router::class)->getRoutes()->getRoutes() as $other) {
            if (
                $other !== $route
                && $other->uri() === $route->uri()
                && $other->getDomain() === $route->getDomain()
                && array_intersect(['GET', 'DELETE'], $other->methods()) !== []
            ) {
                self::protect($other);
            }
        }

        return $route;
    }

    private static function protect(Route $route): void {
        $others = array_values(array_filter(
            Arr::wrap($route->action['middleware'] ?? []),
            static fn (mixed $middleware): bool => $middleware !== AddWwwAuthenticateHeader::class,
        ));

        $route->setAction([...$route->action, 'middleware' => ['ai-connector.enabled', 'ai-connector.auth', ...$others]]);
    }

    /**
     * Runs `$callback` in a transaction on Passport's database connection that holds the row locks of the given clients of this
     * package (null: every one of them). It is the one lock tokens are issued and connections are revoked under: the token
     * endpoint takes it for the client of the request, the revocation of a connection, of a client and of all connections take it
     * for the clients they touch. A refresh that checked its token before a revocation therefore cannot store a new access token
     * after the revocation: it waits for the lock, then finds its refresh token revoked. Locks are taken in key order, so two
     * revocations cannot deadlock.
     *
     * @template TReturn
     *
     * @param  list<string>|null  $clientIds
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function withClientLock(?array $clientIds, Closure $callback): mixed {
        $client = Passport::client();

        return $client->getConnection()->transaction(static function () use ($client, $clientIds, $callback): mixed {
            $query = $client->newQuery()->toBase()->where('provider', self::CLIENT_PROVIDER)->orderBy($client->getKeyName());

            if ($clientIds !== null) {
                $query->whereIn($client->getKeyName(), $clientIds);
            }

            $query->lockForUpdate()->pluck($client->getKeyName());

            return $callback();
        });
    }

    /** The runtime switch of the application: false answers 404 on every route of the package. Null restores the config. */
    public static function enabledUsing(?Closure $callback): void {
        self::$enabled = $callback;
    }

    /** Who may approve a connection at the authorize step. Null lets every signed-in user. */
    public static function authorizeUsing(?Closure $callback): void {
        self::$mayConnect = $callback;
    }

    public static function enabled(): bool {
        if (self::$enabled instanceof Closure) {
            return (self::$enabled)();
        }

        return config()->boolean('ai-connector.enabled');
    }

    public static function mayConnect(Authenticatable $user): bool {
        if (self::$mayConnect instanceof Closure) {
            return (self::$mayConnect)($user);
        }

        return true;
    }

    /**
     * The auth provider that finds the user of a token, and that a token is bound to (`oauth_access_tokens.user_provider`). A
     * guard the application defined in `config/auth.php` keeps its own provider; otherwise it is `ai-connector.user_provider`, else
     * the provider of `ai-connector.web_guard` (the default guard when that is null), else `users`. It is read when it is needed,
     * not when the package registers, so a value that application providers or the environment set later still counts.
     */
    public static function userProvider(): string {
        $defined = config('auth.guards.' . self::GUARD . '.provider');

        if (is_string($defined) && $defined !== '' && $defined !== self::$managedProvider) {
            return $defined;
        }

        $configured = config('ai-connector.user_provider');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $guard = config('ai-connector.web_guard');
        $guard = is_string($guard) && $guard !== '' ? $guard : config('auth.defaults.guard', 'web');
        $provider = is_string($guard) ? config('auth.guards.' . $guard . '.provider') : null;

        return is_string($provider) && $provider !== '' ? $provider : 'users';
    }

    /** @internal Called by the service provider: the provider it wrote into the guard's configuration, or null when it wrote none. */
    public static function manageGuardProvider(?string $provider): void {
        self::$managedProvider = $provider;
    }

    /** The absolute URL of the MCP endpoint, which is the resource every token is bound to. */
    public static function mcpUrl(): string {
        return url(trim(config()->string('ai-connector.path'), '/'));
    }

    /** The authorization server identifier (RFC 8414) and the `iss` of every authorization response (RFC 9207). */
    public static function issuer(): string {
        $configured = config('ai-connector.issuer');

        return is_string($configured) && $configured !== '' ? rtrim($configured, '/') : self::origin();
    }

    public static function origin(): string {
        return rtrim(url('/'), '/');
    }

    /** The path of the MCP URL as RFC 9728 inserts it into the well-known URL; empty for a resource at the root. */
    public static function resourcePath(): string {
        $path = parse_url(self::mcpUrl(), PHP_URL_PATH);

        return is_string($path) && $path !== '/' ? $path : '';
    }

    /**
     * The protected-resource metadata URL of the MCP endpoint (RFC 9728 section 3.1): the well-known segment goes right after the
     * authority, and the whole path of the resource, which carries the application's prefix when it has one, after it.
     */
    public static function resourceMetadataUrl(): string {
        return self::authority() . '/.well-known/oauth-protected-resource' . self::resourcePath();
    }

    /** The scheme, host and port of the application's URL, without a path prefix. */
    private static function authority(): string {
        $parts = parse_url(self::origin());

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return self::origin();
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /** The access token (scopes, level, client) of a user a request authenticated through the `ai-connector` guard. */
    public static function accessToken(?Authenticatable $user): ?ConnectorAccessToken {
        if ( ! $user instanceof OAuthenticatable) {
            return null;
        }

        $token = $user->currentAccessToken();

        return $token instanceof ConnectorAccessToken ? $token : null;
    }

    /**
     * The identifier of a user as league's entities want it.
     *
     * @return non-empty-string
     */
    public static function identifier(Authenticatable $user): string {
        $identifier = $user->getAuthIdentifier();
        $string = is_scalar($identifier) ? (string) $identifier : '';

        if ($string === '') {
            throw new LogicException('The user has no usable identifier.');
        }

        return $string;
    }

    /** Forgets the hooks (tests, Octane workers that reboot the application). The guard's provider is set while the application registers, not here. */
    public static function flush(): void {
        self::$enabled = null;
        self::$mayConnect = null;
    }
}
