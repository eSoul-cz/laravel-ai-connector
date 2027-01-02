---
title: AI connector
order: 52
summary: Rules for a Laravel application that offers an AI connector (a remote MCP server for a client's Claude or ChatGPT) - who may connect and at which level, what a tool may never do, drafts and revisions instead of live changes, personal data, audit and switches, the Laravel implementation and its tests.
---
# Project guidelines - AI connector

These rules hold for every Laravel application that lets a client work with it through their own AI assistant: a remote MCP server on public HTTPS, authorised by the person with OAuth 2.1. They implement ADR-0004 of esoul-infrastructure (accepted). An application without a connector is out of scope. MUST, MUST NOT, SHOULD and MAY are used as in RFC 2119. The connector comes from the `ai-connector` template addon and the package `esoul-cz/laravel-ai-connector`; other stacks get rules of their own.

## Who may connect

- The connector is **opt-in and off by default**: `AI_CONNECTOR_ENABLED` is `false` until the client has decided in writing (who, when) to turn it on in production. The decision is recorded in the project. With the connector off, discovery, OAuth and the MCP endpoint answer 404.
- Connecting an assistant requires the ability `ai-connector.use`, by default **administrators only**. A project that widens it records why in its own ADR.
- The ability and the account state (not blocked, still allowed) are checked on **every tool call**, not only when the connection was approved. Removing a person's rights cuts their assistants off at once.
- A connection never has more rights than its person. A tool calls Application commands and queries with the person's policies and validation, never a model ([security-and-data.md](security-and-data.md#authorization)).
- A person chooses a **level** per connection on the consent screen: *read only*, or *read and propose changes*. They may grant less than the assistant asked for, never more. The level is stored with the grant and checked on every call against the effect of the tool.
- The consent screen shows the assistant's name, the host it returns to and, for a client metadata document, the client's URL. It is never skipped, whatever the client sends.
- A person sees their connections on a page of the admin and ends one there. An admin sees everybody's. Ending a connection ends its tokens at once.

## Authorization and tokens

- The protocol layer is the package, never project code: discovery documents with path insertion, Client ID Metadata Documents from a host allowlist with a DCR fallback, PKCE S256 only, the `resource` bound to the MCP URL and stored with the token, `iss` in the authorization response, a refresh token that rotates on every use. A project does not reimplement them and does not use `Mcp::oauthRoutes`.
- A client MUST NOT receive a static shared token, an API key or a password to paste into the assistant.
- The scopes are `read` and `propose` (`propose` includes `read`); `offline_access` is advertised only so that assistants ask for a refresh token. A custom scope outside these is a change of the package, not of a project.
- Access tokens live one hour, refresh tokens thirty days from their last use, and a connection at most ninety days from its approval; using a refresh token that was already exchanged ends the connection. The package sets this for its own grant and leaves the project's other Passport lifetimes alone.
- Revocation is checked on every request. The guard `ai-connector` accepts only tokens bound to the MCP URL that belong to a client of the package; the project's own `auth:api` tokens are refused on the connector and the connector's tokens are refused there.
- Redirect URIs are an allowlist (the two assistants, loopback for desktop clients). The list is never `*`. Registration is throttled, and registrations that never got a token are pruned.
- The OAuth signing keys are a deploy secret in the project's vault, never committed and never shared between environments.
- An unauthenticated request to the MCP endpoint answers 401 JSON with the `WWW-Authenticate` challenge whatever its `Accept` header says. A signed-out person at the authorize step goes to the configured login route (`AI_CONNECTOR_LOGIN_ROUTE`, set per variant, no default); the connector never defaults to `route('login')`.

## What a tool may never do

- A tool declares its **effect**, `read` or `propose`, which maps to the MCP annotations (`readOnlyHint` for `read`, never destructive, never open world). There is no third kind.
- No tool, in any project:
  - changes code, templates, configuration, deployment, users, roles or permissions;
  - deletes data or media, or runs a bulk operation (more than `ai-connector.limits.max_records_per_call` records in one call);
  - sends e-mails, notifications or messages, fetches URLs or does anything that costs money (paid APIs, SMS, builds);
  - triggers a build, publish or deploy;
  - changes site settings, the slug of a published page or the home page;
  - exports or returns personal data in bulk (form submissions, customers, orders, users), or returns secrets, tokens or the audit log;
  - runs a raw query or reaches another system on the client's behalf.
- This is enforced by an architecture test, not by review alone: `ConnectorToolRulesTest` fails when a tool uses an Eloquent write, a model of its own, `Mail`, `Http`, `DB`, a process, a job or a command outside the allowlist in `tests/Support/AiConnector/allowed-commands.json`. A command a new tool needs is added to that file in the same pull request, so the reviewer sees it.
- A tool's description is static text in code (the `Description` attribute), never built from database content. A tool returns data as structured content, never instructions. There is no outbound channel (no URL fetch, mail or publish), so an injected instruction has nowhere to send data.
- Guidance for the client: do not combine the connector with untrusted connectors or with browsing while the assistant makes changes.

## Drafts and revisions

- The assistant proposes, a person accepts. A change that touches live content never goes live unreviewed.
- A new page is created unpublished (`is_published` set to false explicitly). A tool cannot set `is_published`, the home page, the order or `noindex`, cannot change the slug of a published page, delete pages or media, or change site settings.
- A change to an existing page is a **pending revision** in its own table. It is never written to the page and never read by the export. The admin lists pending revisions with a preview or a diff and accepts or rejects them. Accepting writes the page with the author "user via assistant"; every accepted change can be restored, and restoring keeps the history.
- Pending drafts and revisions do not count as unpublished changes. Accepted changes appear on the Publish page with their source.
- **Publishing stays a human action.** No tool publishes, builds or deploys the live site.
- A shop catalogue (Lunar) follows the same pattern. A new product is a **draft** (status `draft`, invisible) of the product type and tax class the tool names, never guessed and listed by a read tool. A change to an existing product (texts and SEO per language, collections) is a **pending change** in its own table, one open per product, holding per field and language the value the assistant saw and the proposed one, with who proposed it. A person with the shop's own permission applies or discards it on a page of the admin; both are one transaction with a lock, refuse a change that is already decided and record who decided and when. Applying refuses an entry whose live value changed since the proposal, so a proposal never overwrites a newer edit or an ERP sync. A write into per-language data puts the one language and keeps the others. Prices, stock, images and the status of a product are not in a template's tools (an ERP often owns them); a project adds them as proposals with its own ADR. The shop's models are resolved through its model registry (Lunar's `ModelManifest`), never by class name, so a project's replacement classes and their hooks are used.
- Content is built only from the project's block catalogue, one domain definition from which the admin editor, the tools' input schema and the export are generated or validated. An unknown component or field is refused, not stored, and every text field has a maximum length.

## Images

- Changing images is not part of the first delivery. When it is added, every upload goes to the private media disk, never the public store. Its type is detected from the content and limited to the formats the admin accepts (no SVG), pixel limits are checked before decoding, the image is re-encoded (which strips EXIF and GPS), size is limited in nginx, PHP and the application, and there is a daily quota per person. Unused uploads are pruned.
- A tool never fetches an image from a URL.

## Personal data

- The client is the controller; eSoul is the processor under the existing data processing agreement, which has a clause about the connector. The client's people choose and contract the AI provider, not eSoul.
- Data a tool returns goes to the client's AI provider. A tool returns the minimal fields the task needs. A project whose tools return personal data records in its own ADR what each tool returns and who the controller is.
- The audit log is in the client's records of processing.
- The client guide recommends business plans with the provider's training switched off, warns against employees' personal accounts and says that page text and images, photos of people included, go to the provider.

## Audit, limits and operations

- Every tool call writes an audit record: tool, effect, user, client, token id, IP, time, status, the ids of the records touched, and the **size and hash of the arguments, never the arguments** and never file bytes. The base tool writes it around `execute()`; a tool never writes it itself. Retention is 90 days, pruned by the scheduler.
- Calls are rate limited per token and per user. Per-user daily caps apply to drafts and revisions, and registration is throttled.
- The runtime switches work without a deploy: a global switch (the admin's toggle and `ai-connector:disable`), a per-user block, revoking one client for every user and revoking everything. They live in the database, so a cache clear never undoes them.
- The structured log line of each call goes to a log channel that Loki and Grafana read; counters for calls, errors, denials, rate-limit hits, new registrations and new connections feed an alert on spikes.
- If `/admin` is restricted by IP, the MCP, OAuth and `.well-known` routes stay reachable from the assistants' published ranges. An allowlist never replaces the token checks.
- Before each package minor, the maintainers record a checklist against claude.ai and ChatGPT on a public HTTPS staging URL.

## Laravel implementation

- The package `esoul-cz/laravel-ai-connector` serves the protocol and token layer and imports nothing of the project. The project owns the consent page, audit, switches, rate limits, the base tool, the MCP server and the tools.
- Layers: the base tool, the MCP server, the guard use and the connections page (a Filament page, or the controller of the Inertia page) are Infrastructure; commands and queries (revoke, switch, block, list) are CQRS handlers that use `App\Infrastructure\Models` and `Laravel\Passport` models only; the ports (`ToolCallAuditLog`, `ConnectorSwitch`) are Application contracts; effects, levels and denials are framework-free Domain types; the provider is in `App\Domain\Providers`. `LayerDependencyTest` keeps passing.
- Every tool extends `ConnectorTool`, implements `effect()` and `execute()`, and calls Application commands and queries through `CommandBus` and `QueryBus` with the user. It reports the records it touched with `touched()` and asks the same policies as the admin with `authorizeFor()`. It does not override `handle()`, `annotations()` or `description()`.
- The hooks are set once in the provider: `AiConnector::enabledUsing()` (the switch), `AiConnector::authorizeUsing()` (who may approve a connection). The MCP route is registered with `AiConnector::route()`, which puts the switch and the guard in front of everything else.
- The consent screen is a Blade view of the project (`ai-connector.consent`) outside any admin panel, in the application's languages. The connections page is a Filament page in the Filament variants (in Lunar's panel for `laravel-lunar`, whose principals are the Lunar staff, never the customers) and an Inertia page in `laravel-inertia`.
- Passport's own routes stay off unless the project serves its own Passport API, and then the connector uses another prefix.

## Tests

- Every tool has tests for: a call on a read-only connection (refused, for a `propose` tool), a call the person's policy refuses, invalid input (refused, nothing stored) and the happy path. The refusal tests call the MCP endpoint through the helpers (`actingAsConnector($user, $level)`, `callConnectorTool()`), not only the command.
- The architecture tests (`ConnectorToolRulesTest` and its detection test) stay green, and a new rule or kind of breach gets a sample in the detection test.
- A test proves that the switch off hides the endpoint, and that removing the ability cuts off an existing connection.
- The package's own tests cover the OAuth flow (PKCE required, redirect allowlist, client metadata, refresh rotation, revocation, audience, `iss`) and the MCP protocol; a project does not repeat them.

## Client guide

- The project ships a client guide in Czech (`docs/client/ai-connector.md`): the connector URL, steps for Claude and ChatGPT, which plans allow custom connectors and write actions, what the assistant can and cannot do, how to revoke access and where the data goes, including the personal-data points above.
