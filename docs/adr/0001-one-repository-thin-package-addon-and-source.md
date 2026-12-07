# ADR-0001: One repository holds a thin package, the template addon and the guideline source

- Status: accepted
- Date: 2026-11-29
- Decided by: Tomáš Vojík (architecture), on the product request of Tomáš Drvota
- Context: [esoul-infrastructure ADR-0004](https://github.com/eSoul-cz/esoul-infrastructure/blob/master/docs/adr/0004-client-ai-connector.md)
  (the connector), [ADR-0005](https://github.com/eSoul-cz/esoul-infrastructure/blob/master/docs/adr/0005-template-addons.md)
  (template addons), [ADR-0006](https://github.com/eSoul-cz/esoul-infrastructure/blob/master/docs/adr/0006-guideline-sources.md)
  (guideline sources); spike evidence in
  [2026-11-28-ai-connector-spike](https://github.com/eSoul-cz/esoul-infrastructure/blob/master/docs/research/2026-11-28-ai-connector-spike.md)

## Context

The connector lets a client's own Claude or ChatGPT work with a Laravel application built from an eSoul template. Its first
implementation was a template layer (app-templates#6) and a bundled guideline file (guidelines#23). Both were rejected:
a layer cannot be taken per project, and it overwrote files other layers own.

`laravel/mcp` and `laravel/passport` provide the MCP endpoint and an OAuth server. They lack what the MCP authorization
spec and the two assistants need: Client ID Metadata Documents (CIMD), binding a token to the MCP resource (RFC 8707),
the `iss` authorization response parameter (RFC 9207), enforced scopes and a redirect allowlist. eSoul has to write that
code, and it is security-critical. The rest of the connector (consent and connections pages, the audit log, switches,
rate limits, the base tool and the tools themselves) is project code: projects read it, extend it and add their own tools.

ADR-0005 Decision 7 puts code into a package only when it must stay identical across projects, has no project hooks, and
its fixes must reach every project through Renovate and `composer audit`.

Options considered:

1. **Addon only.** Every line is copied into the project; a fix to the OAuth extensions reaches projects through the
   update skill and merges into files a project may have changed. Cheapest, but it breaks ADR-0005's package rule for
   exactly the code that needs it. **Rejected.**
2. **A thin package for the protocol and token layer, everything else in the addon.** **Chosen.**
3. **A wrapper package with nearly everything** (ADR-0004 before this decision). Pages, audit and switches have project
   hooks, so the package would need a stable public API for them, and projects would lose the code they are meant to read
   and change. **Rejected.**

Where the pieces live:

- Separate repositories for the package, the addon and the guidelines: three release flows for one feature that always
  changes together. **Rejected.**
- The addon inside `app-templates` (the default of ADR-0005): it cannot carry a package or a guideline source. **Rejected**;
  ADR-0005 Decision 1 is amended to allow a public external addon in that case.

## Decision

1. **One public repository, `eSoul-cz/laravel-ai-connector` (MIT), with three roles.** It is attached to
   `esoul-infrastructure` as the submodule `templates/addons/ai-connector`.

   | Role | Name | Where in the repository |
   |---|---|---|
   | Composer package | `esoul-cz/laravel-ai-connector` | `composer.json`, `src/`, `tests/` |
   | Template addon (ADR-0005, external) | `ai-connector` | `addon.json`, `layers/` |
   | Guideline source (ADR-0006) | `ai-connector` | `guidelines/` |

   `.gitattributes` marks `layers/`, `guidelines/` and `docs/` `export-ignore`, so `composer install` downloads only the
   package. One `CHANGELOG.md` at the root serves the update skill, the guideline source (`update` prints its new lines)
   and the package (see 5).

2. **The package is the protocol and token layer only.**
   - The discovery documents: protected-resource and authorization-server metadata, with RFC 9728 path insertion.
   - Client registration: CIMD from a host allowlist (`claude.ai`, `chatgpt.com`), with a size limit, a timeout and a
     cache; DCR as a fallback, with the redirect-URI allowlist and a throttle; unused DCR clients pruned.
   - The authorize and token hardening: authorization code with PKCE S256 only; `resource` must equal the MCP URL and is
     recorded with the token; `iss` in the authorization response; lifetimes and refresh rotation for its own grant.
   - The `ai-connector` guard: it accepts only tokens bound to the MCP resource, and checks the scopes `read` and `propose`.
     Tokens of the project's own `auth:api` routes are refused, and its tokens are refused there.
   - `/mcp` answers an unauthenticated request with 401 JSON and `WWW-Authenticate`, whatever its `Accept` header.

   Its service provider is auto-discovered (templates keep `dont-discover: []`). It registers the guard, the routes and the
   migrations of the OAuth tables, so no `auth-guards` slot is needed. It has no consent page, no tools and no audit log,
   and it never imports template classes.

3. **The addon carries everything a project owns.** Layers:
   - `core`, for every declared variant:
     - the package requirement, config and environment keys;
     - the principal contract, `ConnectorPrincipalPolicy`, and its keys (the auth provider and the id), whatever the principal is;
     - the consent page;
     - the audit log, the switches and the rate limits;
     - `ConnectorTool`, the base of every tool, which checks access, ability and effect and audits around `handle()`;
     - the project's MCP server with `whoami`, the routes and the test helpers;
     - the architecture test that keeps tools away from writes and outbound calls;
     - the client guide, linked from the `addons` slot of the README;
     - the guideline source in `esoul-guidelines.json`, with `"url": "@addon"`.
   - `users`, for every Laravel variant but `laravel-lunar` (amended 2026-11-30, see Decision 4): the customer `User` as the
     principal: `HasApiTokens` and the OAuth interface on `User`, through the `user-traits` and `user-interfaces` slots, the
     default policy (`users.is_admin`) and the tests for it. A variant whose principals are not the customers leaves it out.
   - `filament-page`, for the Filament variants and `laravel-lunar`: the connections page (list, revoke, the admin's global
     switch), which takes the signed-in person from the guard of its panel.
   - `filament`, for the Filament variants: the sign-in and the tests of the page in the admin panel. The panel discovers the page
     from `app/Infrastructure/Filament/Pages`, so no slot is needed.
   - `lunar`, for `laravel-lunar`: the Lunar staff as the principals (`Staff` with Passport's tokens, the policy: administrators by
     the `admin` flag), the page added to Lunar's panel, the environment keys and the tests. Its provider is registered by `core`
     (amended 2026-11-30, Decision 4).
   - `lunar-catalogue`, for `laravel-lunar` (amended 2026-11-30, plan slice AC10c): the catalogue tools in
     `app/Infrastructure/Mcp/Tools/Catalogue` (read: products, collections, product types with the tax classes, languages, pending
     changes; propose: texts per language, collections, new products as drafts), the commands and queries behind them, the pending
     change (model, migration, apply and discard with the stale check) and its page in Lunar's panel, the config of the text
     attributes, the migration and the tests. Its provider is registered by `core` as `lunar`'s is. Lunar's models are resolved
     through the `ModelManifest`. Its developer note and its section of the Czech guide are in the layer `lunar` (an addon writes a
     file once and inserts one block per slot, and the two layers always go together).
   - `inertia`, for `laravel-inertia`: the same connections page as an Inertia page (list, revoke, revoke for everybody, block and
     unblock, the global switch), with its controller, middleware and routes, an entry in the account menu and its own provider
     (amended 2026-11-30, see Decision 4). It uses the slot `routes`; `core` registers its provider, because
     an addon inserts one block per slot and file and `providers` is `core`'s. *Amended 2026-12-07:* the Vue page, its test and the
     account menu entry (slot `user-menu`) moved into two layers that wait for a styling addon of app-templates (`whenAddon` in
     the `layer.json`): `inertia-kit` for `design-system`, `inertia-tailwind` for `tailwind-shadcn` (ADR-0009). `inertia` keeps the
     backend, so the variant lists `inertia`, `inertia-kit` and `inertia-tailwind` and the project gets one of the two pages.
   - `cms`, for `laravel-cms`: the content tools, as files in `app/Infrastructure/Mcp/Tools/Cms`. `ConnectorServer` offers every
     tool class of `app/Infrastructure/Mcp/Tools` by itself (the directory the architecture test reads), because a second layer
     may not insert into the `providers` slot that `core` uses. The layer adds its part of the client guide in the slot
     `ai-connector-guide` of the guide that `core` ships.
   - `nginx`, for `astro-cms`: the connector's locations in the `php-locations` slot.

4. **The first delivery declares `laravel-cms`, `laravel-filament`, `laravel-inertia-filament` and `astro-cms`.**
   - `laravel-inertia` waits for a sign-in, which is a separate proposal. *Amended 2026-11-30:* it has one now
     (`laravel/auth-inertia`, app-templates#13), and the addon declares it as `["core", "inertia"]`. The login route is
     per layer: `core` has no default and each layer puts it in `.env.example` (`filament.admin.auth.login`, `login`),
     so a deployment that does not set it fails closed (ADR-0004 Decision 13).
   - `laravel-lunar` waited for slots for Lunar's `Staff` model and panel. *Amended 2026-11-30:* it needs none, and the addon
     declares it as `["core", "filament-page", "lunar"]`. Lunar's `Staff` is not in its `ModelManifest`, so the layer's own provider
     sets the model of the auth provider `staff` (Lunar sets the provider in its own boot, the layer's runs after it); the page is
     added to the registered panel, because the panel's callback is the project's; `core` registers that provider from its list of
     layer providers, the same way as `inertia`'s, so no second layer inserts into `providers`. The customer `User` gets no
     Passport traits: the traits come from the layer `users`, which this variant does not list. Who may connect is
     the `admin` flag of the staff member (ADR-0004 Decision 4); a project widens it with its own policy class. *Amended
     2026-11-30:* the variant adds `lunar-catalogue` after `lunar`: `["core", "filament-page", "lunar", "lunar-catalogue"]`.
   - Other stacks (LSR, Astro SSR) get repositories of their own on their own packages.
   - The content tools are: list and read pages, list block types, create a draft page, propose a revision, list
     revisions and restore one.
   - Image upload is not in the first delivery (ADR-0004 Decision 10).
   - The tools build on the revisions, drafts and block catalogue that the `laravel/cms` template layer carries without AI.

5. **Versions.**
   - The package uses semver from `0.1.0`, tagged in this repository, on Packagist, with the addon requiring `^0.1`.
   - The addon and the guideline source have no versions: a project records the commit it took (ADR-0005, ADR-0006).
   - `CHANGELOG.md` is written in the app-templates format: `### YYYY-MM-DD: title` entries with `Affects:` and
     `Migration:` under `## Unreleased`. A package release turns `Unreleased` into `## <version> - <date>`, so the update
     skill still reads the dated entries.
   - An entry that changes the package names it in `Affects:`. Its migration says which package version brings it, and
     Renovate carries it.

6. **One guideline layer, `ai-connector:laravel`**, ported from guidelines#23 and ADR-0004. It covers who may connect,
   what tools may never do, drafts and revisions, personal data, operations, and the Laravel implementation. Other stacks
   bring their own repositories and layers. Rules shared across stacks may later move to a source of their own that these
   repositories depend on.

7. **CI.** The repository's `Jenkinsfile`:
   - runs the package checks (PHPStan, code style, Testbench tests, the PHP matrix of D-30);
   - clones `app-templates` `main` and, for each declared variant, runs `bin/templates build <variant> --addon=<checkout>`
     and the shared `templateVariantChecks` step of `jenkins-libraries`.

   It runs on every push and nightly, so a change in `app-templates` that breaks the addon shows up within a day
   (ADR-0005 Decision 8).

## Consequences

- A fix to the OAuth extensions is a package release that reaches every project through Renovate. A fix to pages, audit
  or tools is a changelog entry that the update skill applies, project by project.
- The repository's code is public; its security must not depend on that being secret.
- The addon is the first external addon, the first guideline source and the first package delivered through an addon.
  Each of those mechanisms is exercised here first.
- A project takes the connector with `addon:apply`, then `composer` brings the package; the package's README documents a
  manual install for a Laravel application that is not made from a template.
- Projects that take the addon get `laravel/mcp`, `laravel/passport`, Passport keys as a deploy secret and an audit log in
  their records of processing (ADR-0004 Decisions 11 and 14).
