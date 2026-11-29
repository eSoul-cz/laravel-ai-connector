# eSoul AI connector for Laravel

Lets a client connect their own Claude or ChatGPT to an eSoul Laravel application as a custom connector (a remote MCP
server with OAuth 2.1). The assistant reads the application's content and proposes changes; a person accepts them, and
publishing stays a human action. The decision is
[ADR-0004](https://github.com/eSoul-cz/esoul-infrastructure/blob/master/docs/adr/0004-client-ai-connector.md) of
esoul-infrastructure; how this repository is split is [ADR-0001](docs/adr/0001-one-repository-thin-package-addon-and-source.md).

Status: design accepted, implementation in progress. Not for production use yet.

## What this repository is

| Role | Name | Files |
|---|---|---|
| Composer package: the OAuth and MCP protocol layer (discovery, CIMD, token binding, `iss`, scopes, the `ai-connector` guard) | `esoul-cz/laravel-ai-connector` | `composer.json`, `src/`, `tests/` |
| [Template addon](https://github.com/eSoul-cz/esoul-infrastructure/blob/master/docs/adr/0005-template-addons.md): everything a project owns (consent and connections pages, audit, switches, rate limits, the base tool, the tools, the client guide) | `ai-connector` | `addon.json`, `layers/` |
| [Guideline source](https://github.com/eSoul-cz/esoul-infrastructure/blob/master/docs/adr/0006-guideline-sources.md): the rules for connector code | `ai-connector` (layer `ai-connector:laravel`) | `guidelines/` |

The addon declares `laravel-cms`, `laravel-filament`, `laravel-inertia-filament` and `astro-cms` (the nginx locations of a
CMS site).

## Taking the connector into a project

From a checkout of [eSoul-cz/app-templates](https://github.com/eSoul-cz/app-templates), on a project that is caught up with
its template:

```bash
bin/templates addon:apply git@github.com:eSoul-cz/laravel-ai-connector.git <project-dir>
```

The command adds the addon's files, requires the package, adds the guideline source and prints the manual steps
(Passport keys as a deploy secret, migrations, the client's written decision to turn the connector on). A CMS site takes
the addon in its `laravel-cms` backend and in its `astro-cms` root. The `esoul-project-update` skill keeps it current.

## Documentation

- [GLOSSARY.md](GLOSSARY.md): the connector's vocabulary.
- [docs/adr/](docs/adr/): decisions about this repository.
- [CHANGELOG.md](CHANGELOG.md): every change, in the app-templates format, read by the update skill.

## Licence

MIT, see [LICENSE](LICENSE). A project that takes the addon owns the code the addon copied into it.
