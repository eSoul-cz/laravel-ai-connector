# Changelog

Every change to this repository: the package `esoul-cz/laravel-ai-connector`, the template addon `ai-connector` and the
guideline source `ai-connector`. The format is the app-templates one, so the `esoul-project-update` skill reads it: entries
are `### YYYY-MM-DD: short title` under `## Unreleased`, newest first, each with `Affects:` (the package, addon layers,
guideline layer) and `Migration:` for projects that already took the addon. A package release turns `## Unreleased` into
`## <version> - <date>`; a project gets package changes through Renovate, the rest through the update skill
([ADR-0001](docs/adr/0001-one-repository-thin-package-addon-and-source.md)).

## Unreleased

### 2026-11-29: Start the repository

Affects: the repository (documentation only).

The repository's design: one public repository with a thin package for the OAuth and MCP protocol layer, the template addon
and the guideline source ([ADR-0001](docs/adr/0001-one-repository-thin-package-addon-and-source.md)), and the connector's
vocabulary ([GLOSSARY.md](GLOSSARY.md)).

Migration: none, no project has taken the addon yet.
