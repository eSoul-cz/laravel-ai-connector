# AI connector: the content tools of the CMS

The addon layer `cms` adds the content tools of [ADR-0004](https://github.com/eSoul-cz/esoul-infrastructure/blob/master/docs/adr/0004-client-ai-connector.md)
(Decision 9) to the MCP server of [docs/ai-connector.md](ai-connector.md). They are project classes in
`app/Infrastructure/Mcp/Tools/Cms`, extend `ConnectorTool` through `CmsTool`, and `ConnectorServer` offers them by itself. They call the
revisions, drafts and block catalogue of the `laravel/cms` layer through `CommandBus` and `QueryBus` with the signed-in user and the
name of the assistant (the OAuth client name of the connection), which a revision shows as "<user> via <assistant>".

| Tool | Effect | What it does | What it returns |
|---|---|---|---|
| `list_pages` | read | the pages that are not deleted, `limit` (at most `ai-connector.limits.max_records_per_call`) and `offset` | id, title, slug, `is_published`, `is_home`, `updated_at`, `has_pending_revision`; `total`, `has_more` |
| `get_page` | read | one page | title, slug, description, `is_published`, `is_home`, `updated_at`, blocks, and the pending revision (title, slug, description, blocks, the labels of what it changes, who proposed it, when) |
| `list_block_types` | read | the block catalogue | `BlockCatalogue::describe()` |
| `list_revisions` | read | the newest revisions of a page | id, source, status, author label, date, title, slug, `is_published`, block count |
| `create_draft_page` | propose | `CreateDraftPageCommand`: a new page with `is_published=false`, never the home page, `noindex` or sorted | page id, revision id |
| `propose_page_revision` | propose | `ProposePageRevisionCommand`: title, slug, description and blocks of an existing page, as its one pending revision | page id, revision id, whether it is pending |
| `restore_revision` | propose | `RestorePageRevisionCommand` with the source Assistant: always a pending revision | page id, revision id, whether it is pending |

What there is not, on purpose: approving and rejecting a revision (a person does it in the admin), publishing, deleting, `is_published`,
`is_home`, `sort`, `noindex`, the social image, site settings, form submissions, users, and uploading images (ADR-0004, Decision 10: not in
the first delivery). An argument that a tool does not have is refused by name instead of ignored. The content is validated by the commands
against the block catalogue; every problem comes back as a tool error and nothing is saved. The `blocks` of the input schema of
`create_draft_page` and `propose_page_revision` is `BlockCatalogue::blocksJsonSchema()`, so a new block type of the project reaches the
assistant without a change of the tools.

**Personal data.** The tools return page content and the names of the users who proposed a change ("<user> via <assistant>"), nothing
else about a user and nothing from the forms. A project that changes this records it in its own ADR (ADR-0004, Decision 11).

**Language of the answers.** The tools answer in English. The domain names its problems and refusals by catalogue key (`Message`), and
`CmsTool::problemText()` renders them in English whatever the language of the application, so the assistant reads one language in a
whole answer. A tool that catches a refusal of the content layer renders its `Message` with `problemText()`, never `getMessage()`
(that is JSON for the logs).

**Adding a tool.** Add a class to `app/Infrastructure/Mcp/Tools/Cms` that extends `CmsTool`, declares its effect and has a static
`Description`; name the command it dispatches in `tests/Support/AiConnector/allowed-commands.json` in the same pull request, and write
its tests in `tests/Feature/AiConnector/Cms` (refused on a read only connection when it proposes, the happy path, the problems that
come back).
