# Agent instructions

One repository holds three things: the package `esoul-cz/laravel-ai-connector`, the template addon `ai-connector` and the
guideline source `ai-connector`. The README's table says which files belong to which. Commits and terms follow
[CONTEXT.md](CONTEXT.md) and [GLOSSARY.md](GLOSSARY.md), and decisions are in [docs/adr/](docs/adr/).

## Checks before a push

The Jenkins queue is long, so Jenkins only confirms what you already checked locally. Finish a whole piece of work,
check it, and push it in one go:

1. **Package** (`src/`, `config/`, `database/`, `routes/`, `tests/`) changed: run `composer test`, `composer phpstan` and
   `composer cs` in the root.
2. **Addon layer** changed: in an app-templates `main` checkout, build every variant whose layer list in `addon.json`
   holds that layer, using a clone of your commit. In each built project, run its checks with the package taken from the
   same clone:

   ```bash
   git clone -q . /tmp/acm && git -C /tmp/acm checkout -q -B main HEAD
   bin/templates build <variant> --addon=/tmp/acm --out=/tmp/acv --commit=0000000   # in app-templates
   cd /tmp/acv/<variant>
   composer config repositories.addon '{"type":"path","url":"/tmp/acm","options":{"symlink":false,"versions":{"esoul-cz/laravel-ai-connector":"0.1.99"}}}'
   composer install && cp .env.example .env && php artisan key:generate
   composer cs && composer phpstan && composer test
   ```

   `laravel-inertia` also runs `php artisan wayfinder:generate` before the checks, and its JS checks after them
   (`pnpm install`, `lint`, `format:check`, `tsc`, `test`, `build`).
3. Applying the addon a second time (`bin/templates addon:apply /tmp/acm <project>`) changes nothing.

A release goes into the same push: `## Unreleased` becomes `## <version> - <date>` in the CHANGELOG, and the tag
follows. Make a release only when the package changed; changes to the addon or the guideline source need no tag.

## Maintainers

| Role | Person | GitHub | How changes land |
|---|---|---|---|
| Primary maintainer | Tomáš Vojík | `@Heroyt` | pushes to `main` after the checks above |
| Secondary maintainers | Tomáš Drvota, Jan Drlý | `@esoul-cz-user`, `@jdrly` | a branch and a pull request, reviewed by `@Heroyt` |

The organisation's rulesets ask every push to `main` for a pull request and a passing `Jenkins` check, and the primary
maintainer bypasses them. A secondary maintainer or a contributor who asks for a direct push gets a branch and a pull
request instead.
