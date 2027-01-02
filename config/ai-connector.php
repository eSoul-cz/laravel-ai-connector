<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Switch
    |--------------------------------------------------------------------------
    |
    | Off by default. While it is off the discovery documents, the OAuth endpoints and every route that uses the
    | `ai-connector.enabled` middleware answer 404. A project can put its own runtime switch in front of this one
    | with AiConnector::enabledUsing().
    |
    */

    'enabled' => (bool) env('AI_CONNECTOR_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Paths
    |--------------------------------------------------------------------------
    |
    | `path` is the MCP endpoint and therefore the OAuth resource: its absolute URL is the only audience a token can have.
    | `oauth_path` is the prefix of the authorize, token and register endpoints. `issuer` is the authorization server
    | identifier; null means the origin of the application.
    |
    */

    'path' => env('AI_CONNECTOR_PATH', 'mcp'),

    'oauth_path' => env('AI_CONNECTOR_OAUTH_PATH', 'oauth'),

    'issuer' => env('AI_CONNECTOR_ISSUER'),

    /*
    |--------------------------------------------------------------------------
    | Passport routes
    |--------------------------------------------------------------------------
    |
    | The package runs its own OAuth server on Passport's tables and keys and does not use Passport's routes. By default it
    | switches them off (Passport::ignoreRoutes()), so the application has no second, unreviewed OAuth surface. A project
    | that serves Passport's routes for its own API sets this to true and gives `oauth_path` another prefix.
    |
    */

    'keep_passport_routes' => (bool) env('AI_CONNECTOR_KEEP_PASSPORT_ROUTES', false),

    /*
    |--------------------------------------------------------------------------
    | Sign-in and consent
    |--------------------------------------------------------------------------
    |
    | `web_guard` is the session guard of the people who approve a connection (null: the default guard). A guest at the
    | authorize endpoint is sent to `login_route` (a route name) or `login_url`, and comes back to the authorize request after
    | signing in. Neither is set by default: the package never guesses `route('login')`.
    |
    | The consent screen is not part of the package. `consent.view` names the view the project provides; it receives the
    | variables described in the README ("Consent view"). The request waiting for the decision is kept in the cache
    | (`consent.cache_store`), not in the session, so a concurrent request of the same person cannot drop it.
    |
    */

    'web_guard' => env('AI_CONNECTOR_WEB_GUARD'),

    'login_route' => env('AI_CONNECTOR_LOGIN_ROUTE'),

    'login_url' => env('AI_CONNECTOR_LOGIN_URL'),

    'consent' => [
        'view' => env('AI_CONNECTOR_CONSENT_VIEW', 'ai-connector.consent'),
        // The cache store of the requests that wait on the consent screen (null: the default store). It must outlive a request
        // and be shared by every web server of the application, as the session is: not `array` or `null`, and one with locks
        // (every store except `apc`), so two decisions on one screen cannot both get a code.
        'cache_store' => env('AI_CONNECTOR_CONSENT_CACHE_STORE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | The guard
    |--------------------------------------------------------------------------
    |
    | `ai-connector` is the guard of the MCP route. `user_provider` names the auth provider that finds the user of a token; null
    | takes the provider of the guard that approves connections (`web_guard`, or the default guard when that is null). A token
    | holds only the user's id, so the id is looked up in the provider of the guard the person signed in with: set `web_guard`
    | to a guard whose provider differs from the default one and the right provider is used without setting this key.
    |
    */

    'user_provider' => env('AI_CONNECTOR_USER_PROVIDER'),

    /*
    |--------------------------------------------------------------------------
    | Tokens
    |--------------------------------------------------------------------------
    |
    | Lifetimes of the package's own grant. Passport's lifetimes (Passport::tokensExpireIn() and the others) are global and
    | are not touched. The refresh token is replaced on every use and lives for `refresh_ttl_days` from its last use, but never
    | longer than `connection_ttl_days` after the person approved the connection; then they approve it again.
    |
    */

    'tokens' => [
        'access_ttl_minutes' => 60,
        'refresh_ttl_days' => 30,
        'connection_ttl_days' => 90,
        'auth_code_ttl_minutes' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redirect URIs
    |--------------------------------------------------------------------------
    |
    | A client (registered or described by a metadata document) may only use these redirect URIs. An entry that ends with `*`
    | matches by prefix (plain path characters only), any other entry exactly. Loopback addresses (http://localhost, http://127.0.0.1, http://[::1], any
    | port and path) are allowed for desktop clients while `allow_loopback` is true. A bare `*` never matches.
    |
    */

    'redirect_uris' => [
        'allowed' => [
            'https://claude.ai/api/mcp/auth_callback',
            'https://chatgpt.com/connector_platform_oauth_redirect',
            'https://chatgpt.com/connector/oauth/*',
        ],
        'allow_loopback' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Client ID Metadata Documents
    |--------------------------------------------------------------------------
    |
    | A `client_id` that is an https URL is fetched, but only from a host in `allowed_hosts` (exact match, default port, no
    | credentials), never through a redirect to another host, within `timeout_seconds` and `max_bytes`, and cached.
    |
    */

    'client_metadata' => [
        'allowed_hosts' => ['claude.ai', 'chatgpt.com'],
        'max_bytes' => 10_240,
        'timeout_seconds' => 5,
        'cache_ttl_seconds' => 3600,
        'cache_store' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Dynamic client registration
    |--------------------------------------------------------------------------
    |
    | The fallback for clients that do not use metadata documents. Throttled per IP address (`throttle_per_minute`,
    | `max_per_hour_per_ip`) and in total (`max_per_hour`, all addresses together, to keep the table small). Keep the hourly
    | limit of one address below the total, so one address alone cannot use the total up. A client registers at most
    | `max_redirect_uris` redirect URIs of at most `max_redirect_uri_length` characters. `ai-connector:prune-clients`, which the
    | scheduler runs hourly, removes a client that never got a token `prune_unused_after_hours` after its registration, and one
    | that got none for `prune_after_days` days.
    |
    */

    'registration' => [
        'enabled' => true,
        'throttle_per_minute' => 10,
        'max_per_hour_per_ip' => 20,
        'max_per_hour' => 100,
        'max_redirect_uris' => 5,
        'max_redirect_uri_length' => 255,
        'prune_after_days' => 30,
        'prune_unused_after_hours' => 24,
    ],

    /*
    |--------------------------------------------------------------------------
    | Throttles of the other endpoints (requests per minute and IP address)
    |--------------------------------------------------------------------------
    */

    'throttle' => [
        'authorize_per_minute' => 30,
        'token_per_minute' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduler
    |--------------------------------------------------------------------------
    |
    | The package schedules `passport:purge` and `ai-connector:prune-clients` daily. Turn it off to schedule them yourself.
    |
    */

    'schedule' => (bool) env('AI_CONNECTOR_SCHEDULE', true),

    /*
    |--------------------------------------------------------------------------
    | The authorization request lifetime (minutes)
    |--------------------------------------------------------------------------
    |
    | How long a person has to decide on the consent screen after it was shown.
    |
    */

    'consent_ttl_minutes' => 10,

    /*
    |--------------------------------------------------------------------------
    | The resource indicator
    |--------------------------------------------------------------------------
    |
    | The `resource` parameter (RFC 8707) must equal the MCP URL whenever it is sent. With `require_resource` it must be sent.
    |
    */

    'require_resource' => (bool) env('AI_CONNECTOR_REQUIRE_RESOURCE', false),

];
