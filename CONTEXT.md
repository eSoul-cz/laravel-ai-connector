## Commit convention

Commit messages are English and describe what the commit does (required). This repository uses the recommended Gitmoji format below; a developer MAY use their own commit standard, and the agents of a developer who has none use this one. Use the `gitmoji-commit` skill for agent-authored commits in this format.

```text
:sparkles: [package] Bind tokens to the MCP resource

optional explanatory details
```

In the Gitmoji format use one shortcode per commit and split commits by intention. Context is optional (here the role or area: `[package]`, `[addon/core]`, `[addon/cms]`, `[guidelines]`, `[ci]`). The message is imperative and starts with an uppercase letter. Keep the complete subject line at 72 characters or fewer when practical.

## Project profile

Internal repository: the guideline profile is `profile/internal`. The product is a package, a template addon and a guideline source, not an application.

## Tracker

GitHub issues of this repository.

## Tasking convention

TBD

## Business time zone

Not applicable: no business domain.

## Locales

The client guide and the consent page are Czech and English; everything else is English.

## Language per place

English everywhere except the client-facing texts above.

## Sources of truth

ADR-0004, ADR-0005 and ADR-0006 of `eSoul-cz/esoul-infrastructure`, this repository's `docs/adr/`, the guidelines of `esoul-cz/guidelines`, and the app-templates README for the addon contract.
