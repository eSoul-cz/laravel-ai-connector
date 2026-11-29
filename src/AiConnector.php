<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector;

use Closure;
use ESoul\LaravelAiConnector\Auth\ConnectorAccessToken;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Passport\Contracts\OAuthenticatable;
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

    /**
     * Registers the MCP endpoint at the connector path for the given server, behind the package's middleware, which run before
     * everything else on the route: the switch (`ai-connector.enabled`, 404 while off) and the guard (`ai-connector.auth`, 401
     * JSON with the challenge, so a request without a token never reaches the MCP header checks). laravel/mcp's own
     * `WWW-Authenticate` middleware is taken off the route, because the package writes the challenge itself (with the scopes and,
     * for a bad token, `error="invalid_token"`). More middleware can be added to the returned route.
     *
     * @param  class-string<Server>  $server
     */
    public static function route(string $server): Route {
        $route = Mcp::web(trim(config()->string('ai-connector.path'), '/'), $server);
        $others = array_values(array_filter(
            Arr::wrap($route->action['middleware'] ?? []),
            static fn (mixed $middleware): bool => $middleware !== AddWwwAuthenticateHeader::class,
        ));

        $route->setAction([...$route->action, 'middleware' => ['ai-connector.enabled', 'ai-connector.auth', ...$others]]);

        return $route;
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

    /** The protected-resource metadata URL of the MCP endpoint, with the path inserted (RFC 9728 section 3.1). */
    public static function resourceMetadataUrl(): string {
        return self::origin() . '/.well-known/oauth-protected-resource' . self::resourcePath();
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

    /** Forgets the hooks (tests, Octane workers that reboot the application). */
    public static function flush(): void {
        self::$enabled = null;
        self::$mayConnect = null;
    }
}
