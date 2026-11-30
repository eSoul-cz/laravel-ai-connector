# AI connector

The connector lets a person of the client (an administrator by default) work with this application through their own Claude or ChatGPT: the assistant reads, and proposes changes that a person accepts. It was added by the `ai-connector` addon of the eSoul app templates (`.esoul/template.json` lists it). The decision is [ADR-0004](https://github.com/eSoul-cz/esoul-infrastructure/blob/master/docs/adr/0004-client-ai-connector.md) of esoul-infrastructure; the repository is [eSoul-cz/laravel-ai-connector](https://github.com/eSoul-cz/laravel-ai-connector). The client's guide is [docs/client/ai-connector.md](client/ai-connector.md) (Czech).

## Who owns what

| Part | Where | Changed by |
|---|---|---|
| OAuth 2.1 and MCP protocol layer: discovery documents, client registration (client metadata documents and dynamic registration), PKCE, token binding to the MCP URL, `iss`, scopes, the `ai-connector` guard, the 401 answer of the MCP endpoint | the Composer package `esoul-cz/laravel-ai-connector` | Renovate (a package release) |
| Consent page, audit log, switches, rate limits, `ConnectorTool`, the MCP server, the tools, the connections page, the architecture test, the client guide | this repository (`app/`, `resources/`, `lang/`, `routes/ai-connector.php`, `config/ai-connector.php`, `tests/`) | this project; template changes arrive through the `esoul-project-update` skill |

The package never imports a class of this project and has no page, tool or audit of its own. Everything here is yours to read and change.

## Settings

`config/ai-connector.php` (the package's own settings, such as the token lifetimes and the redirect allowlist, keep their defaults; see `vendor/esoul-cz/laravel-ai-connector/config/ai-connector.php`).

| Variable | Meaning |
|---|---|
| `AI_CONNECTOR_ENABLED` | The deploy-time switch. `false` (default): discovery, OAuth and the MCP endpoint answer 404 |
| `AI_CONNECTOR_PATH`, `AI_CONNECTOR_OAUTH_PATH` | The MCP URL (`APP_URL` + path) and the prefix of the authorize, token and register endpoints |
| `AI_CONNECTOR_LOGIN_ROUTE` | Where a signed-out person goes at the authorize step, a route name: `filament.admin.auth.login` in the Filament variants, `filament.lunar.auth.login` in `laravel-lunar`, `login` in `laravel-inertia` (the addon puts it in `.env.example`). There is no default in `config/ai-connector.php`: set it in the stack's environment too, or (unless `ai-connector.login_url` is set) a signed-out person at the authorize step gets `401 login_required` and cannot connect |
| `AI_CONNECTOR_PRINCIPAL_POLICY`, `AI_CONNECTOR_WEB_GUARD`, `AI_CONNECTOR_USER_PROVIDER` | Only for a variant whose principals are not the `users` (see "Principals"). Unset: administrators of `users`, the default guard and its provider |
| `AI_CONNECTOR_RATE_LIMIT` | Tool calls per minute per connection (per user: twice as many) |
| `AI_CONNECTOR_LOG_CHANNEL` | The log channel of the structured line per tool call (default: the application's own) |
| `PASSPORT_PRIVATE_KEY`, `PASSPORT_PUBLIC_KEY` | The OAuth signing keys, a deploy secret (see below) |

## Before it goes live

1. **The client decides, in writing.** Turning the connector on in production is a decision of the client (who, when); record it in the project (an ADR or the issue) before `AI_CONNECTOR_ENABLED=true`.
2. **Records of processing.** The audit log (`ai_connector_tool_calls`) is listed in the client's records of processing, 90 days. The data processing agreement has a clause about the connector; the AI provider is chosen and contracted by the client's users, not by eSoul.
3. **Passport keys as a deploy secret.** `php artisan passport:keys` makes a pair; store both in the project's vault (1Password, `app-secrets-in-1password`) and set `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` in the stack's environment (`\n` for the line breaks). Never commit them; never share them between environments.
4. **Migrate.** `php artisan migrate` creates the OAuth tables and the connector's tables. The production container runs it at start where `RUN_MIGRATIONS=true`.
5. **Proxies.** `TRUSTED_PROXIES` lists the TLS proxy in front of nginx, otherwise the URLs of the discovery documents are `http://`.
6. **nginx.** `/mcp`, `/oauth/` and `/.well-known/oauth-*` of the backend host reach php-fpm (the CMS monorepo root takes the `ai-connector` addon too, which adds the locations). A backend under `/admin` of the site's domain (`CMS_ADMIN_PATH_MODE=true`, `SESSION_PATH=/admin`) sets `AI_CONNECTOR_PATH=admin/mcp` and `AI_CONNECTOR_OAUTH_PATH=admin/oauth`: the session cookie only reaches `/admin`, and `/.well-known/oauth-*` stays at the root of the site. Check the whole flow on a public HTTPS staging URL first: both assistants call from their cloud.
7. **IP restriction.** If `/admin` is restricted by IP, the MCP, OAuth and `.well-known` routes stay reachable from the assistants' published address ranges (Anthropic: `platform.claude.com/docs/en/api/ip-addresses`; OpenAI: `openai.com/chatgpt-connectors.json`). An allowlist never replaces the token checks.
8. **Tell the client** the points of the client guide: business plans with the provider's training off, no personal accounts of employees, page text and images (photos of people included) go to the provider.

## Who may connect, and what a connection may do

- The ability `ai-connector.use` (a gate in `AiConnectorServiceProvider`, defined from the `ConnectorPrincipalPolicy`: **admins** of `users` by default) decides who may approve a connection **and** is asked again on every tool call, so removing a user's admin rights cuts their assistants off at once. A project that widens it records why in its own ADR and changes the policy.
- The person chooses a **level** on the consent screen (`resources/views/ai-connector/consent.blade.php`, Czech and English in `lang/`): *read only* or *read and propose changes*, never more than the assistant asked for and never more than they may do. The level is the OAuth scope `read` or `read` and `propose`; `ConnectorTool` checks it on every call against the tool's effect.
- A connection is bound to the MCP URL. A token of this project's own Passport API does not work on the connector, and a connector token does not work on the API.

## Tools

A tool extends `App\Infrastructure\Mcp\Tools\ConnectorTool` and declares its **effect**, `read` or `propose`:

```php
#[Name('list-things')]
#[Description('Lists the things the user may see.')]   // static text, never built from the database
final class ListThingsTool extends ConnectorTool
{
    protected function effect(): ConnectorEffect { return ConnectorEffect::Read; }

    protected function execute(Request $request, Authenticatable $user): ResponseFactory
    {
        $things = QueryBus::execute(new ListThingsQuery($user));   // an Application query or command with the principal, never a model
        $this->touched('thing', ...array_map(fn ($thing) => $thing->id, $things));

        return Response::structured(['things' => ...]);
    }
}
```

`ConnectorTool` does the rest for every call: access, ability, level and effect checks, the policy refusals (`authorizeFor()`), validation errors as tool errors, the audit record, the MCP annotations from the effect (read only for `read`, never destructive, never open world). `ConnectorServer` offers every concrete tool class in `app/Infrastructure/Mcp/Tools` by itself (the directory the architecture test reads, so a tool is offered if and only if the rules cover it); a layer of the addon brings its tools by adding files there. A tool class elsewhere is listed in the config key `ai-connector.tools`. A layer adds its part of the client guide in the slot `ai-connector-guide` of `docs/client/ai-connector.md`, and its own developer note as `docs/ai-connector-<layer>.md` (for the CMS, `docs/ai-connector-cms.md`; for laravel-lunar, `docs/ai-connector-lunar.md`).

**What no tool does, in any project** (ADR-0004, Decision 8; the guideline layer `ai-connector:laravel` has the same list): change code, templates, configuration, deployment, users, roles or permissions; delete data or media, or run bulk operations (over `ai-connector.limits.max_records_per_call` records); send e-mails, notifications or messages, fetch URLs or cost money; trigger a build, publish or deploy; change site settings, the slug of a published page or the home page; export or return personal data in bulk, secrets, tokens or the audit log; run a raw query or reach another system. `tests/Unit/Architecture/ConnectorToolRulesTest.php` fails when a tool uses a write, mail, HTTP, database, process or a command that is not in `tests/Support/AiConnector/allowed-commands.json`. A command a new tool needs is added to that file in the same pull request. A project whose tools return personal data records in its own ADR what they return (minimal fields).

## Principals

An assistant acts as a **principal**, an `Illuminate\Contracts\Auth\Authenticatable`: the customer `User` in every variant but `laravel-lunar` (layer `users`), the Lunar staff in `laravel-lunar` (layer `lunar`, [ai-connector-lunar.md](ai-connector-lunar.md)), where the administrators are not in `users`. Nothing in `core`, nor in a tool, names `User`: a tool takes an `Authenticatable $user` (a tool of a layer whose commands need a model narrows it itself, as `CmsTool::author()` does).

`App\Application\Contract\AiConnector\ConnectorPrincipalPolicy` is the one place that knows what a principal is:

| Method | Asked | Default (`App\Infrastructure\AiConnector\UserPrincipalPolicy`, layer `users`) |
|---|---|---|
| `mayConnect($principal)` | at the consent step and on every tool call (the gate `ai-connector.use` is defined from it) | `users.is_admin` |
| `isAdministrator($principal)` | by the commands and the query that act on other people's connections (revoke a client or everything, block, switch, list everybody's) | `users.is_admin` |
| `displayName($principal)` | `whoami`, the connections page | `users.name` |
| `find($id)`, `findByEmail($email)`, `displayNames($ids)`, `displayNamesExcept($ids)` | blocking, `ai-connector:block-user`, the connections list, the list of the blocked and of who can be blocked | `User` queries |

A policy answers "no" (an empty name) for a principal of another kind, so a customer is never a principal of a staff policy and the other way round.

**Keys.** Blocks and audit rows are keyed by the **auth provider and the id** (`user_provider` and `user_id`; `ai_connector_user_blocks` has the primary key of both and no foreign key, because the principal may be in any table). The provider is `AiConnector::userProvider()` (`ConnectorPrincipal::provider()`): `AI_CONNECTOR_USER_PROVIDER`, else the provider of `AI_CONNECTOR_WEB_GUARD`, else the default guard's. The package records it with every access token, and the connections query, the revocation of one connection, the blocks and the last use only see the principals of the configured provider, so a customer and a staff member with the same id never meet. `blocked_by` and `changed_by` hold the id of the acting principal of that provider. A blocked principal who is deleted leaves a row behind (there is no cascade); it is harmless, ids are not reused.

**Substituting the policy.** A layer brings its own policy class and names it with `AI_CONNECTOR_PRINCIPAL_POLICY` (config `ai-connector.principal_policy`), together with `AI_CONNECTOR_WEB_GUARD` and `AI_CONNECTOR_USER_PROVIDER`, as lines it appends to `.env.example`, the way a layer sets `AI_CONNECTOR_LOGIN_ROUTE`. No slot of `core` is used, so a layer never competes with `core` for `providers`. The class is resolved by the container (`ConnectorPrincipalPolicy` is a singleton), so it can take dependencies. A test of a layer swaps it with `useConnectorPrincipalPolicy($policy)` of `InteractsWithConnector`.

The principal's model needs Passport's `HasApiTokens` and `OAuthenticatable` (the guard hands it its access token). the layer `users` inserts them into the customer `User` (slots `user-traits` and `user-interfaces`); nothing in `core` requires `User` to have them, so a variant whose principal is another model leaves that layer out and gives the model its own setup (`laravel-lunar` does: `App\Infrastructure\Models\Staff`). A tool may name only the models in `tests/Support/AiConnector/allowed-models.json`; the layer that brings the principal merges its model into that file (`User` in `users`, `Staff` in `lunar`).

## Audit

Every call writes a row of `ai_connector_tool_calls` and a structured log line: tool, effect, principal (provider and id), assistant, token id, IP, time, status (`succeeded`, `denied`, `failed`), the reason of a refusal, the ids of the records touched, and the **size and SHA-256 of the arguments, never the arguments**. `php artisan ai-connector:prune-audit` deletes rows older than 90 days (`ai-connector.audit.retention_days`); the scheduler runs it daily at 03:40.

## Switches and revocation

| What | How |
|---|---|
| The whole connector, at runtime | The toggle on the **Connected assistants** page (admins), or `php artisan ai-connector:disable` / `ai-connector:enable`. Stored in the database (`ai_connector_settings`), read on every request, so a cache clear never switches it back on. It needs `AI_CONNECTOR_ENABLED=true` as well |
| One user | `php artisan ai-connector:block-user <email>` (`--lift` to allow again; the principal of the configured provider with that email), or the row action of the page. Their calls are refused, they cannot approve a new connection, their tokens stay |
| One assistant, for every user | `php artisan ai-connector:revoke <client-id>`, or the row action of the page. The client is refused from then on |
| Everything | `php artisan ai-connector:revoke` (asks; `--force` does not). Clients stay known, people connect again |
| Your own connection | The **Connected assistants** page (a Filament page in the admin navigation (in the Lunar panel for `laravel-lunar`), or in `laravel-inertia` a page of the application with an entry in the account menu; it shows while the connector is on) |

The package schedules `passport:purge` and `ai-connector:prune-clients` (unused dynamically registered clients, 30 days) daily.

## Rate limits

`throttle:ai-connector` on the MCP route: `AI_CONNECTOR_RATE_LIMIT` calls per minute per access token and twice as many per user over all their assistants. Registration, authorize and token endpoints are throttled by the package. Per-user daily caps for drafts and revisions belong to the tools that create them.

## Tests

`tests/Support/AiConnector/InteractsWithConnector.php` gives a feature test `actingAsConnector($principal, $level)`, `callConnectorTool($name, $arguments)` and `connectorRequest($method, $params)`: a real client, a real access token, the real route, guard, limiter, base tool and audit.

```php
$this->actingAsConnector($admin, ConnectorLevel::Read)->callConnectorTool('create-draft', [...]);
```

Every tool has tests for: a refusal on a read-only connection (for a `propose` tool), a call the user's policy refuses, invalid input (refused, nothing stored) and the happy path. The refusal tests call the MCP endpoint. `tests/Feature/AiConnector/` covers the base: access checks, audit, switches, revocation, the consent screen and the limits.

## Updating

The package comes through Renovate (`composer audit` too). A change to the files of this addon is an entry in the changelog of [eSoul-cz/laravel-ai-connector](https://github.com/eSoul-cz/laravel-ai-connector/blob/main/CHANGELOG.md) that the `esoul-project-update` skill applies to this project; it also runs `esoul-guidelines update ai-connector`. Before each package minor the maintainers record a checklist against claude.ai and ChatGPT on a public HTTPS staging URL.
