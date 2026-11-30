# Changelog

Every change to this repository: the package `esoul-cz/laravel-ai-connector`, the template addon `ai-connector` and the
guideline source `ai-connector`. The format is the app-templates one, so the `esoul-project-update` skill reads it: entries
are `### YYYY-MM-DD: short title` under `## Unreleased`, newest first, each with `Affects:` (the package, addon layers,
guideline layer) and `Migration:` for projects that already took the addon. A package release turns `## Unreleased` into
`## <version> - <date>`; a project gets package changes through Renovate, the rest through the update skill
([ADR-0001](docs/adr/0001-one-repository-thin-package-addon-and-source.md)).

## Unreleased

### 2026-11-30: Addon layer `inertia`: the connections page of `laravel-inertia`, and the login route per layer

Affects: the package (the text of the `login_required` error); addon `ai-connector` / layers `core` (the login route has no default, the lang files gain seven texts, `AiConnectorServiceProvider` registers the provider of the `inertia` layer, the consent test and the test helper), `filament` (the login route in `.env.example`, a test) and the new `inertia`; variant `laravel-inertia` (`core`, `inertia`); the client guide and `docs/ai-connector.md`.

`laravel-inertia` has a sign-in now (`laravel/auth-inertia`, app-templates#13), so the addon declares it:

- `inertia`: "Connected assistants" as an Inertia page (`resources/js/pages/ai-connector/ConnectedAssistants.vue`, `ConnectedAssistantsController`, routes in `routes/ai-connector-inertia.php`, loaded through the slot `routes`). It does what the Filament page does through the same commands and query: a person lists and disconnects their own assistants; an admin sees everybody's, disconnects an assistant for every user, blocks a user from a connection row, unblocks any blocked user (also one with no connection left) and switches the whole connector off and on; the Inertia page also blocks a user who has not connected yet, chosen from a list. The page is for who passes the ability `ai-connector.use` while `AI_CONNECTOR_ENABLED` is true (admins by default, like the Filament page); a guest goes to the login, anybody else gets 403. The account menu gets the entry through the slot `user-menu`; the shared prop `aiConnector` comes from `AiConnectorInertiaServiceProvider`, which `core`'s provider registers (a layer may not insert into `providers` a second time). The texts are the `page` and `levels` groups of `lang/{en,cs}/ai-connector.php`, read with `useTranslations()`. Feature tests, a lang test and vitest tests come with it.
- The login route is per layer. The `core` config has no default for `AI_CONNECTOR_LOGIN_ROUTE` any more (it was `filament.admin.auth.login`, which does not exist in `laravel-inertia`); the `filament` layer puts `AI_CONNECTOR_LOGIN_ROUTE=filament.admin.auth.login` and the `inertia` layer `AI_CONNECTOR_LOGIN_ROUTE=login` in `.env.example`. Where neither the variable nor `ai-connector.login_url` is set (a deployment that never had it), a signed-out person at the authorize step gets `401 login_required` and cannot connect, and nobody is sent to a wrong page (ADR-0004 Decision 13). `ConsentTest` of `core` no longer asserts that `login` is missing; each layer tests that a guest goes to its login (`LoginRouteTest`).
- `docs/ai-connector.md`, the client guide, the guideline layer and ADR-0001 (Decision 4) name the Inertia page.

Migration: for a project that took the addon earlier (`laravel-filament`, `laravel-inertia-filament`, `laravel-cms`): set `AI_CONNECTOR_LOGIN_ROUTE=filament.admin.auth.login` in the stack's environment (and in `.env.example` if the line is missing) and, if its `config/ai-connector.php` still has `env('AI_CONNECTOR_LOGIN_ROUTE', 'filament.admin.auth.login')`, drop the default; the existing default keeps working until then. For a `laravel-inertia` project that has the sign-in: apply the addon (`bin/templates addon:apply`), set `AI_CONNECTOR_LOGIN_ROUTE=login` in the stack's environment, run `php artisan migrate`, and make the first admin with `php artisan user:create --admin`; the project needs the slots `routes` and `user-menu` (the sign-in layer's changelog entry), otherwise `addon:apply` refuses and names the missing slot. A project whose `ConsentTest` still asserts `Route::has('login')` is false takes the new test of `core` instead.

## 0.1.0 - 2026-11-29

The first release of the package. It has not been tried against Claude or ChatGPT yet: ADR-0004's recorded live check gates `0.2.0`.

### 2026-11-29: Review of the first delivery: tokens, clients, revocation and the tools

Affects: the package (token endpoint, refresh tokens, client store and metadata resolver, the migrations, the guard's provider, the MCP route, the metadata URL); addon layers `core` (the three revocation commands, the connections query, the audit in the base tool, the consent page, the client guide, the architecture test), `filament` (unblocking) and `cms` (two tool inputs).

- Package, token endpoint: a refresh token has one successor. The rotation is a conditional write (`UPDATE ... WHERE revoked = false`, one row or `invalid_grant`), so a concurrent second use gets no token pair. Tokens are issued in a transaction under a row lock of the client, and the revocation of connections takes the same lock (`AiConnector::withClientLock()`), so a refresh that checked its token before a revocation cannot store a valid token after it.
- Package, clients: the redirect URI policy is applied whenever a client is loaded (a stored or cached URI the policy no longer allows is dropped; a client with none left is unknown). A metadata document that is refused is an unknown client; stored data is used only when the host cannot be reached (connection failure or a server error). A revoked metadata client keeps its row, is not described again and is not returned. Two first requests for one metadata URL end with one client (the loser of the unique index reads the winner's row).
- Package, other: `user_provider` falls back to the provider of `ai-connector.web_guard` (the default guard when that is null), not of the guard `web`; the global `AddWwwAuthenticateHeader` resolver of laravel/mcp is no longer overwritten; `AiConnector::route()` also puts the switch and the guard on the GET and DELETE routes of the endpoint; the RFC 9728 metadata URL has the well-known segment after the host, so an application under a prefix names its prefix once; the rollback of `create_oauth_tables` drops only the tables that migration created (recorded in `ai_connector_owned_tables`).
- Addon `core`: the revocation commands run on the connection of Passport's models, in one transaction under the client lock; a single connection is revoked only for a client of the connector; the returned counts are the rows that changed; a failing audit write is reported and no longer replaces the result of the tool; the connections page lists a connection live through its access token only while that token is bound to the current MCP URL; the argument fingerprint sorts keys as strings; the consent button is readable in the dark scheme; the client guide describes the current ChatGPT steps (Plugins, no developer mode) and keeps the old ones as legacy; the architecture test also sees `\file_put_contents()` and `eval()`.
- Second review: the migration records the ownership of a table before it creates it (a retry after a failed run keeps the record and never claims a table of the application); `AiConnector::route()` protects the GET and DELETE routes of the same path and the same domain only; the token endpoint locks the client the grant will authenticate (`client_id` of the body, else the `Authorization: Basic` user, as league reads it); the base tool returns its response even when the reporter of a failing audit write fails; the architecture test compares function names in lower case.
- Addon `filament`: a blocked user can be unblocked from the page header after their last connection is gone.
- Addon `cms`: `create_draft_page` accepts `blocks: []`; a `limit` of `null` in `list_pages` and `list_revisions` means the default.

Migration: none for a project that takes the addon after this entry (no project has taken it yet). The migrations of the package gain the table `ai_connector_owned_tables`: run `php artisan migrate`.

### 2026-11-29: Addon layer `cms`: the content tools of `laravel-cms`

Affects: addon `ai-connector` / layer `cms` (variant `laravel-cms`, after `core` and `filament`); layer `core` (the server offers the tools of the tools directory, the guide gains the slot `ai-connector-guide`).

The content tools of ADR-0004 Decision 9, on the revisions, drafts and block catalogue of the `laravel/cms` template layer (app-templates#10), as project classes in `app/Infrastructure/Mcp/Tools/Cms` that extend `ConnectorTool` through `CmsTool`:

- read: `list_pages` (paged by `ai-connector.limits.max_records_per_call`), `get_page` (with the pending revision apart from the live content), `list_block_types`, `list_revisions`;
- propose: `create_draft_page` (`CreateDraftPageCommand`: unpublished, never the home page), `propose_page_revision` (`ProposePageRevisionCommand`: one pending revision per page, never written to `pages`), `restore_revision` (`RestorePageRevisionCommand` with the source Assistant: always a pending revision).

The assistant's name passed to the commands is the OAuth client name of the connection. The `blocks` of the input schemas is `BlockCatalogue::blocksJsonSchema()`; the problems of `InvalidPageContent` come back as a tool error that lists them all, with nothing saved; an argument a tool does not have (`is_published`, `is_home`, `sort`, `noindex`, `og_image`) is refused by name. There is no tool to approve, reject, publish, delete, change settings, upload an image or read form submissions. The three commands are added to `tests/Support/AiConnector/allowed-commands.json` (merge); the Czech client guide gets its part on pages, drafts and pending changes in the slot `ai-connector-guide`; `docs/ai-connector-cms.md` lists the tools and what they return; feature tests cover every tool (read and propose levels, refusal of a read only connection, pending revisions not exported, no publish, delete or settings tool, problems surfaced, no page text in the audit log).

`core` changes with it: `ConnectorServer` offers every concrete tool class in `app/Infrastructure/Mcp/Tools` by itself, next to `whoami` and the config key `ai-connector.tools`, because two layers of one variant may not insert into the `providers` slot that `core` uses; `docs/client/ai-connector.md` gets the slot line `<!-- @esoul-slot ai-connector-guide -->` before "Zacházení s návrhy".

Migration: none for a project that takes the addon after this entry. A `laravel-cms` project that took `core` and `filament` earlier first updates to the `laravel/cms` revisions layer (app-templates#10), then re-applies the addon; if its `docs/client/ai-connector.md` has no slot line it adds `<!-- @esoul-slot ai-connector-guide -->` before the section "Zacházení s návrhy" (the insert is then made by `addon:apply`), and the update skill brings the changed `ConnectorServer` (tool discovery).

### 2026-11-29: Guideline layer `ai-connector:laravel`

Affects: addon `ai-connector` / guideline layer `ai-connector:laravel` (`guidelines/laravel/ai-connector.md`, the guideline source `ai-connector`).

The rules for the code of a connector, ported from guidelines#23 and brought in line with ADR-0004: who may connect and at which level (`read`, `propose`), the authorization baseline the package owns, what a tool may never do and the architecture test that enforces it, drafts and pending revisions instead of live changes, images, personal data, the audit log without arguments, the switches and monitoring, the Laravel implementation (the package, the base tool, the layers, the hooks) and the tests (`actingAsConnector`). The addon's `core` layer adds the source to `esoul-guidelines.json` with `"url": "@addon"`. `source.json` accepts the installer `^0.7 || ^0.8`, because under 0.x a caret stops before the 0.8 that the templates render with.

Migration: none for a project that takes the addon after this entry; `esoul-guidelines sync` copies the layer.

### 2026-11-29: Addon `ai-connector`, layers `core`, `filament` and `nginx`

Affects: addon `ai-connector` / layers `core`, `filament`, `nginx`; variants `laravel-filament`, `laravel-inertia-filament` and `laravel-cms` (`core`, `filament`) and `astro-cms` (`nginx`).

The first delivery of everything a project owns around the package, with `laravel-cms` taking the base without content tools for now (the `cms` layer follows with the revisions and the block catalogue of the `laravel/cms` template layer):

- `core`: the package requirement `^0.1`, `config/ai-connector.php` and its environment keys, `HasApiTokens` and the OAuth interface on `User` (slots `user-traits` and `user-interfaces`), `AiConnectorServiceProvider` (slot `providers`), the consent page in Czech and English, the audit log without arguments (size and hash, 90 days, `ai-connector:prune-audit`), the runtime switches (`ai-connector:disable` and `enable`, `block-user`, `revoke` for one client or all), rate limits per token and per user, `ConnectorTool` (ability `ai-connector.use`, by default admins; account state; level and effect checks; the audit around `handle()`; MCP annotations), the MCP server with `whoami`, `routes/ai-connector.php`, the test helpers (`actingAsConnector`), the architecture test of ADR-0004 Decision 8 with its allowlist `tests/Support/AiConnector/allowed-commands.json`, `docs/ai-connector.md`, the Czech client guide `docs/client/ai-connector.md` (linked from the README slot `addons`) and the guideline source.
- `filament`: the "Connected assistants" page (a person lists and disconnects their own assistants; an admin sees everybody's, disconnects an assistant for every user, blocks a user, switches the whole connector).
- `nginx` (`astro-cms`): the `/mcp`, `/oauth/` and `/.well-known/oauth-*` locations in the slot `php-locations`, and a note in the README for the path layout.

Migration: none, no project has taken the addon yet. A project takes it with `bin/templates addon:apply`; the printed steps (Passport keys as a deploy secret, `php artisan migrate`, the client's written decision) follow.

### 2026-11-29: Package `esoul-cz/laravel-ai-connector` 0.1.0

Affects: addon `ai-connector` / package `esoul-cz/laravel-ai-connector` (first release, `0.1.0`).

The protocol and token layer of ADR-0004 on `laravel/mcp` and Passport, with a Testbench suite: the discovery documents (protected resource and authorization server, RFC 9728 path insertion, `client_id_metadata_document_supported`, the scopes `read` and `propose`, `offline_access`, `none` as the token authentication method); client registration through Client ID Metadata Documents (allowlisted hosts, size limit, timeout, cache, no redirect to another host, https only) with Dynamic Client Registration as the fallback (redirect-URI allowlist with loopback for desktop clients, throttle, `ai-connector:prune-clients`); the authorize and token hardening (PKCE S256 only, `resource` equal to the MCP URL and stored with the token, `iss` in the authorization response, access tokens of 1 hour and refresh tokens of 30 days idle that rotate on every use, for its own grant, leaving the project's other Passport lifetimes alone, revocation checked on every request, `passport:purge` scheduled); the `ai-connector` guard (only tokens bound to the MCP URL from clients of the package; the project's `auth:api` tokens are refused there and its tokens here; scopes and level exposed through `AiConnector::accessToken()`); `AiConnector::route()` for the MCP endpoint (401 JSON with `WWW-Authenticate` whatever the `Accept` header); a configurable login route for guests at authorize and a consent view the project provides. The provider is auto-discovered and brings the routes and the migrations of the OAuth tables.

Migration: none for a project that takes the addon; it requires `^0.1`. A Laravel application that does not come from a template follows the manual install in the README.

### 2026-11-29: Start the repository

Affects: the repository (documentation only).

The repository's design: one public repository with a thin package for the OAuth and MCP protocol layer, the template addon
and the guideline source ([ADR-0001](docs/adr/0001-one-repository-thin-package-addon-and-source.md)), and the connector's
vocabulary ([GLOSSARY.md](GLOSSARY.md)).

Migration: none, no project has taken the addon yet.
