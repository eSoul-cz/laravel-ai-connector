# Release checklist

ADR-0004 Decision 14 asks for this before every package minor: a run against claude.ai and ChatGPT on a public HTTPS
staging URL (both call from their cloud), and with MCP Inspector. Copy the table of a run into the release notes of the
version and into [Runs](#runs) below; a failed row is fixed or written down as a known limit before the tag.

## Before the run

- The staging deployment has `AI_CONNECTOR_ENABLED=true`, its own `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY`, the
  login route, and the migrations ran.
- `curl -s https://<host>/.well-known/oauth-protected-resource/mcp` and `…/.well-known/oauth-authorization-server`
  answer JSON whose URLs are all `https://<host>/…`, and `resource` equals `https://<host>/mcp`.
- `curl -si https://<host>/mcp` answers `401` JSON with `WWW-Authenticate: Bearer resource_metadata="…"`.
- Two accounts: one that may connect (an administrator) and one that may not.

## Steps

Run every step with each client: **claude.ai** (Settings → Connectors → Add custom connector), **ChatGPT** (Settings →
Apps & Connectors → developer mode, Create; write actions need a Business or Enterprise workspace) and **MCP Inspector**
(`npx @modelcontextprotocol/inspector`, transport Streamable HTTP, OAuth flow).

| # | Step | Expected |
|---|---|---|
| 1 | Add the connector with the URL `https://<host>/mcp` | The client discovers the server and registers: CIMD (`client_id` is a URL) or DCR; the registration is in the audit/log |
| 2 | Sign in as the account that may **not** connect | The consent page refuses; no token is issued |
| 3 | Sign in as an administrator, consent with **read only** | The consent page shows the client's name, its redirect host (and CIMD URL); the client lists the read tools only |
| 4 | Call `whoami` and a read tool | Correct answer; one audit row each with the client, token id and the caller's IP; note the IP |
| 5 | Note the client's approval prompt for a read tool and, with **read and propose**, for a propose tool | Write down what the client asks and whether "always allow" exists |
| 6 | Wait over an hour (the access token's lifetime) and call again | The client refreshes without a new sign-in; the old refresh token is refused when replayed (Inspector) |
| 7 | Disconnect the client on the connections page | The next call fails with 401 and the client asks to reconnect |
| 8 | Block the user, then switch the connector off on the connections page | Calls fail while blocked and while off; they work again after unblock / on |
| 9 | Revoke every connection: `php artisan ai-connector:revoke --force` | Every client has to reconnect |

## What the run closes

The open questions of ADR-0004 this run answers, with the row that answers them: ChatGPT live (1, 3, 5), the approval
prompts (5), refresh rotation (6), the assistants' egress IPs (4), Claude's CIMD `client_id` (1). Path mode (`/admin`
with a session cookie limited to it) needs a project in path mode; a run on a project at the site root leaves it open.

## Runs

| Date | Version | Host | Variant | Claude | ChatGPT | Inspector | Notes |
|---|---|---|---|---|---|---|---|
