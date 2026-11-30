# AI connector

The connector lets a client's own AI assistant work with their eSoul application: read its content and propose changes
that a person accepts.

## Language

**Assistant**:
The client's AI product (Claude, ChatGPT) that calls the application's tools on a user's behalf.
_Avoid_: agent, bot, AI client

**Connector**:
The application's endpoint that an assistant connects to, together with its sign-in and consent.
_Avoid_: MCP server (for the whole thing), integration, plugin

**Connection**:
One user's authorisation of one assistant, with an access level; the user or an admin can revoke it.
_Avoid_: token, session, grant

**Principal**:
Whoever an assistant acts as: the signed-in user who approved the connection, whichever table they are in (customers, staff). Named by its auth provider and id; a policy says who may connect and who administers the connections.
_Avoid_: account, identity

**Access level**:
What a connection may do: *read only* or *read and propose changes*; never more than its user may do.
_Avoid_: scope (in conversation), permission, role

**Tool**:
One action an assistant can call, with a declared effect: *read* or *propose*.
_Avoid_: function, command, endpoint

**Proposal**:
A change a tool made that has no effect on the live application until a person accepts it.
_Avoid_: edit, suggestion, AI change

**Draft page**:
A new page a tool created; it stays unpublished until a person publishes it.
_Avoid_: new page, AI page

**Pending revision**:
A proposed change to an existing page, kept apart from the page until a person accepts or rejects it.
_Avoid_: draft (for a change to an existing page), suggestion

**Kill switch**:
The runtime switch that turns every connection off at once, without a deploy.
_Avoid_: feature flag, disable flag
