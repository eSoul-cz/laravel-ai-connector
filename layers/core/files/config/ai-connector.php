<?php

declare(strict_types=1);

// The settings of this application's AI connector. The package's own settings (lifetimes, redirect allowlist, client metadata hosts,
// throttles, see vendor/esoul-cz/laravel-ai-connector/config/ai-connector.php) keep their defaults for every key that is not set here.
return [

    /*
    | Deploy-time switch, off by default. Turning it on in production is the client's written decision (docs/ai-connector.md). An
    | admin can also switch the connector off at runtime (the "Connected assistants" page, `php artisan ai-connector:disable`).
    */
    'enabled' => (bool) env('AI_CONNECTOR_ENABLED', false),

    /* The MCP endpoint (the connector URL is APP_URL + this path) and the prefix of the OAuth endpoints (authorize, token, register). */
    'path' => env('AI_CONNECTOR_PATH', 'mcp'),
    'oauth_path' => env('AI_CONNECTOR_OAUTH_PATH', 'oauth'),

    /*
    | A signed-out person at the authorize step goes here (a route name): the login of the admin panel in the Filament variants, the
    | sign-in of the application in laravel-inertia. The layer of the variant puts the right name in .env.example; there is no default
    | here (never `route('login')`: a variant without that route would fail). Without it in the environment of a deployment the authorize
    | step answers 401 `login_required` to a signed-out person, who then cannot connect, unless `ai-connector.login_url` is set.
    */
    'login_route' => env('AI_CONNECTOR_LOGIN_ROUTE'),

    /* The consent screen is this application's page, resources/views/ai-connector/consent.blade.php. */
    'consent' => [
        'view' => 'ai-connector.consent',
    ],

    /* The gate that says who may connect and keep using an assistant; admins by default (AiConnectorServiceProvider). */
    'ability' => 'ai-connector.use',

    /*
    | Who an assistant can act as and who administers the connections: a class that implements App\Application\Contract\AiConnector\
    | ConnectorPrincipalPolicy. Null is the default, App\Infrastructure\AiConnector\UserPrincipalPolicy (administrators of `users`). A layer
    | whose principals are another model sets it in .env.example: AI_CONNECTOR_PRINCIPAL_POLICY=App\Infrastructure\AiConnector\StaffPolicy,
    | next to AI_CONNECTOR_WEB_GUARD and AI_CONNECTOR_USER_PROVIDER (the auth provider of the principals; blocks and audit rows are keyed by it).
    */
    'principal_policy' => env('AI_CONNECTOR_PRINCIPAL_POLICY'),

    /* Tools outside app/Infrastructure/Mcp/Tools (class names, each extends ConnectorTool). The server offers the tools of that directory by itself. */
    'tools' => [],

    /* Tool calls per minute, per access token and per user over all their assistants. */
    'rate_limits' => [
        'per_token_per_minute' => (int) env('AI_CONNECTOR_RATE_LIMIT', 60),
        'per_user_per_minute' => (int) env('AI_CONNECTOR_RATE_LIMIT', 60) * 2,
    ],

    /* No tool, in any project, works on more records than this in one call. */
    'limits' => [
        'max_records_per_call' => 20,
    ],

    /* The audit log keeps no arguments, only their size and hash. `log_channel` is the channel of the structured log line per call. */
    'audit' => [
        'retention_days' => 90,
        'log_channel' => env('AI_CONNECTOR_LOG_CHANNEL'),
    ],

];
