# AI connector: Lunar staff as the principals

The addon layer `lunar` ([ADR-0004](https://github.com/eSoul-cz/esoul-infrastructure/blob/master/docs/adr/0004-client-ai-connector.md),
Decisions 3 and 4) makes the **staff of the Lunar admin panel** the people who connect an assistant, in the MCP server of
[docs/ai-connector.md](ai-connector.md). A customer (`users`) never connects one. This layer has the `whoami` tool of `core` only; the catalogue
tools are the layer `lunar-catalogue`, described in the section [The catalogue tools](#the-catalogue-tools-layer-lunar-catalogue) below (the variant has both layers).

| Part | Where | What it does |
|---|---|---|
| `App\Infrastructure\Models\Staff` | `app/Infrastructure/Models/Staff.php` | `Lunar\Admin\Models\Staff` with Passport's `HasApiTokens` and `OAuthenticatable`; the model of the auth provider `staff` |
| `StaffPrincipalPolicy` | `app/Infrastructure/AiConnector/` | the `ConnectorPrincipalPolicy`: who may connect, who administers, names, lookups |
| `AiConnectorLunarServiceProvider` | `app/Domain/Providers/` | defaults of the guard, provider and policy; the staff model; adds the page to Lunar's panel. Registered by `AiConnectorServiceProvider` of `core` (the `providers` slot is `core`'s) |
| `ConnectedAssistants` | `app/Infrastructure/Filament/Pages/` (layer `filament-page`) | the page "Connected assistants" in the panel, at `/admin/connected-assistants` |
| `.env.example` | `AI_CONNECTOR_WEB_GUARD=staff`, `AI_CONNECTOR_USER_PROVIDER=staff`, `AI_CONNECTOR_PRINCIPAL_POLICY`, `AI_CONNECTOR_LOGIN_ROUTE=filament.lunar.auth.login` | the same values are the provider's defaults, except the login route |

## Who may connect

**Staff with the `admin` flag**, and nobody else (the default of the template): `StaffPrincipalPolicy::mayConnect()` and `isAdministrator()` are
`$staff->admin`. The same check runs on every tool call, so taking the flag away (or deleting the staff member) cuts their assistants off at once.
Administrators of the connections (all connections, revoke for every user, block, switch) are the same people.

Where the panel **requires a second factor** (`LunarPanel::forceTwoFactorAuth()`), an administrator who has not set it up cannot connect: the
consent step is outside the panel, so the panel's "set up two-factor" redirect would not stop them. One who has set it up signed in with the
challenge, so the session at the consent step is a verified one. Resetting someone's second factor or password does **not** cut their tokens
(they do not belong to the session): block them on the connections page or with `php artisan ai-connector:block-user <email>`.

## Principals and the customer `User`

The guard `staff` and its provider come from Lunar (`LunarPanelProvider` of the package). `AiConnectorLunarServiceProvider::boot()` sets the model of the
provider `staff` to `App\Infrastructure\Models\Staff`, which extends Lunar's model, so the panel and the connector find the same people in
`lunar_staff` with Passport's tokens. Lunar does not register its staff model in the `ModelManifest` (its `Staff` is used by class), so there is no
other place for it. The class keeps Lunar's morph name `staff` (`getMorphClass()`), so Spatie roles, permissions and the activity log are written
as Lunar writes them.

The connector keys blocks, audit rows and tokens by the **auth provider and the id** (`staff` and the id). A token holds the provider it was issued
for: a token of a customer (`users`) never finds a staff member with the same id. The variant does not give the customer `User` Passport's traits (the layer
`users` is not in it), so a customer cannot become an OAuth principal.

## Widening who may connect

The template default is the `admin` flag. A project that lets more staff connect (a staff role, a Lunar permission such as
`catalog:manage-products`, a permission of its own) writes its own policy, records the reason in its ADR, and names it in `AI_CONNECTOR_PRINCIPAL_POLICY`
(`.env.example` and the stack). Keep answering "no" for anyone who is not a `Staff`:

```php
final readonly class ProjectPrincipalPolicy implements ConnectorPrincipalPolicy
{
    public function __construct(private StaffPrincipalPolicy $admins) {}

    public function mayConnect(Authenticatable $principal): bool
    {
        // Administrators as before (with the second factor check), and the staff with the permission of the project.
        return $this->admins->mayConnect($principal)
            || ($principal instanceof Staff && $principal->hasPermissionTo('ai-connector:connect'));
    }

    // isAdministrator(), displayName(), find(), findByEmail(), displayNames(), displayNamesExcept(): delegate to $this->admins
}
```

A project that keeps its staff roles in an enum (`StaffRole`, `StaffPermission`) maps the permission from there. Every method of the policy
must answer for a customer with "no" (an empty name), and a test of the project proves it the way `tests/Feature/AiConnector/Lunar/StaffPrincipalTest.php` does.
A project that forces two-factor sign-in puts the same check in its `mayConnect()`.

## The panel and the page

`ConnectedAssistants` is added to the registered panel in `register()` (the panel `lunar`, `LunarPanel::getPanel()`), because the panel's callback
(`LunarPanel::panel(...)`) is the project's. So the project's panel provider has to register the panel before `AiConnectorServiceProvider` (it does:
`AiConnectorServiceProvider` is the last line of `bootstrap/providers.php`). The page takes the signed-in person from the guard of its panel
(`Filament::auth()`), shows only while `AI_CONNECTOR_ENABLED=true`, and is open to who passes the ability `ai-connector.use`.

A project that moves the panel (another path, another panel id) changes `AI_CONNECTOR_LOGIN_ROUTE` accordingly. A project that answers the panel on one
host only (market addresses) serves `/mcp`, `/oauth/*` and `/.well-known/oauth-*` on that host too, and checks the `resource` of the discovery
documents: the tokens are bound to `APP_URL` + the MCP path.

## The catalogue tools (layer `lunar-catalogue`)

The layer `lunar-catalogue` ([ADR-0004](https://github.com/eSoul-cz/esoul-infrastructure/blob/master/docs/adr/0004-client-ai-connector.md),
Decision 3, plan slice AC10c) gives the assistant the catalogue of the shop: it reads products, collections, product types and languages, **proposes**
texts and collections of existing products, and **creates drafts** of new ones. It never touches prices, stock, images, the status of a product, orders or
customers. The tools are classes in `app/Infrastructure/Mcp/Tools/Catalogue` that extend `ConnectorTool` (so `ConnectorServer` offers them by itself), call
commands and queries only, and have their commands in `tests/Support/AiConnector/allowed-commands.json`.

| Tool | Effect | Input | What it does |
|---|---|---|---|
| `list_products` | read | `search`, `status` (`draft`/`published`), `limit`, `offset` | products that are not deleted, newest change first: id, name, status, product type, SKUs, whether a change waits |
| `get_product` | read | `product_id` | status, the `version`, product type, the texts of **every language** (`texts.<field>.<code>`), collections, variants (id and SKU only), the open pending change |
| `list_collections` | read | `search`, `limit`, `offset` | id, name, parent, group |
| `list_product_types` | read | none | the product types (with the text fields each has an attribute for) and the tax classes, which a draft has to name |
| `list_languages` | read | none | the shop's languages and the default one |
| `list_pending_changes` | read | `status` (default `pending`), `limit`, `offset` | the proposed changes with the value the assistant saw and the proposed one, who proposed them, who decided |
| `propose_product_texts` | propose | `product_id`, `version`, `language`, `name`, `description`, `seo_title`, `seo_description` (the ones the project offers) | puts the texts of **one language** into the product's pending change |
| `propose_product_collections` | propose | `product_id`, `version`, `collection_ids` | puts the complete list of collections into the pending change |
| `create_product_draft` | propose | `name`, `product_type_id`, `tax_class_id`, `language`, `description`, `seo_*`, `collection_ids` | creates a **draft** product |

A list is read with `limit` and `offset`: at most 50 records, and never more than the connector's `ai-connector.limits.max_records_per_call` (20 unless the
project raises it). Unknown arguments are refused, so an assistant never believes it set a price. `search` is plain text: `%`, `_` and `!` are literal characters (an SKU such as `ABC_123` is found as written).

### Who may use it

Connecting stays with the `admin` flag (the layer `lunar`). Every command and query of the catalogue asks Lunar's permission **`catalog:manage-products`**,
on the staff member the assistant acts as, with Lunar's own gate: an administrator has every permission. The same permission lets a person apply or discard
a proposal and open the page. So in a project that lets more staff connect (see above) a staff member without the permission still gets "not allowed" from
every catalogue tool, and a customer is never staff (`CatalogueAccess` refuses anything that is not a Lunar `Staff` before it asks the gate). At indcom_eshop
the permission is held by Admin, Management, Sales and Dispatch: Sales and Dispatch can approve what an administrator's assistant proposed, but cannot connect.

### Pending changes: nothing changes in the shop before a person approves

A change to an **existing** product is never written. `propose_product_texts` and `propose_product_collections` merge it into the product's **one open pending
change** (`ai_connector_catalogue_changes`, model `CataloguePendingChange`):

- one row per product while it is `pending` (a unique `open_product_id`); a later proposal is **merged** into it: an entry for the same field and language (or for
  the collections) replaces the earlier one, entries for other fields and languages are kept; an entry that equals what the shop holds is nothing to propose and
  withdraws the earlier entry of its key, and when nothing is left the change is withdrawn (status `discarded`, no decider);
- the entries are per field and language (`name:cs`, `description:en`) and for the collections, each with **the value the assistant saw** (`from`), the
  proposed value (`to`), who proposed it (the principal by auth provider and id, their name then, the assistant's name) and when;
- `revision` counts the writes of the change (a merge moves it); a person decides on the revision they were shown;
- `status` is `pending`, `applied` or `discarded`; `decided_by_provider`, `decided_by_id`, `decided_by_name` and `decided_at` say who decided and when.

Staff with `catalog:manage-products` decide on the page **Pending changes** (Czech: Čekající změny) in the *Catalog* group of the Lunar panel
(`/admin/catalogue-pending-changes`, added by `AiConnectorLunarCatalogueServiceProvider`, which `core` registers). It lists the changes (filter: status, search by
product), shows the old and the new value per field and language in a modal, and has **Apply** and **Discard**. It is there while the connector is switched off, so
nothing proposed is lost. The page decides nothing itself: `ApplyPendingChangeCommand` and `DiscardPendingChangeCommand` check the permission, work in a transaction
with `lockForUpdate`, refuse a change that is not pending (`PendingChangeNotPending`, "somebody decided first"), refuse one whose `revision` is not the one the person was shown (`PendingChangeModified`: the confirmation modal shows what is applied and carries its revision, so a proposal that an assistant merges in after it was opened is never applied or discarded unseen) and record the decider (by the connector's auth provider and id; staff who are not principals of that provider are refused rather than recorded under it): the pattern of indcom_eshop's
`ParameterProposals` and `ReviewParameterProposalCommandHandler`.

**What the assistant saw.** `get_product` returns a `version` (a fingerprint of the texts of the offered fields in every language and of the collections) and a proposal has to send it back: it is refused, with nothing saved, when the product changed after the assistant read it. So the `from` of an entry is the value the assistant read, not merely the one at the moment it proposed. The version covers the whole product, so a change to any offered text or to the collections makes the assistant read again (conservative on purpose).

**The stale check.** From the proposal on, applying refuses an entry whose live value is no longer what the assistant saw (the `from` of the entry): a person edited the name meanwhile, an import wrote it, the
collections changed. Nothing is applied (not even the entries that are fine), the message says which field and language changed, and the page marks the
change and disables **Apply**. The person discards it, or the assistant proposes again: a new proposal for the same field is based on what the shop holds
now and replaces the stale entry. This is what protects an ERP's overwrites (below).

**Languages.** A text proposal names its `language` (a code from `list_languages`) and defaults to the shop's default language. The write puts that one language
into the attribute's translated text and keeps every other language and every other attribute as it is. An empty description removes that language.

### Which texts: name, description, SEO

`config/ai-connector-catalogue.php` says which Lunar attribute stands behind each field:

| Field | Environment key | Default |
|---|---|---|
| `name` | `AI_CONNECTOR_CATALOGUE_NAME_ATTRIBUTE` | `name` (Lunar's installer) |
| `description` | `AI_CONNECTOR_CATALOGUE_DESCRIPTION_ATTRIBUTE` | `description` (Lunar's installer, a rich text) |
| `seo_title` | `AI_CONNECTOR_CATALOGUE_SEO_TITLE_ATTRIBUTE` | none |
| `seo_description` | `AI_CONNECTOR_CATALOGUE_SEO_DESCRIPTION_ATTRIBUTE` | none |

**Lunar has no SEO attributes of its own** (the installer creates `name` and `description` only; the URL, i.e. the slug, is a `lunar_urls` row), so the two SEO
fields are off until the project has attributes for them: create them in the panel (type *Translated text*, for products), map them to the product types, and name
their handles. A field with no handle is not in the tools' input and a proposal for it is refused. A text is written only into an attribute that the product's
type maps and that is a translated text; one that does not depend on the language (type *Text*) is shown under `*` by `get_product` and is not proposed.
A text is cleaned before it is stored: a name and the SEO texts have no markup; a rich text attribute keeps `p`, `br`, `strong`, `b`, `em`, `i`, `u`, `ul`, `ol`, `li`,
`h2` to `h4` and `a` with a `http(s)`, `mailto`, `tel` or site-relative `href`, and nothing else (no attributes, no script), because the shop prints it as HTML. Plain text with
blank lines becomes paragraphs. Maximum lengths: 255 (name, SEO title), 500 (SEO description), 20,000 (description).

### New products are drafts

`create_product_draft` creates a product with status **`draft`**, which nobody in the shop sees, of the **product type and tax class the tool names**: both are required,
`list_product_types` lists them, and nothing is guessed (an unknown id is refused with every other problem, and nothing is created). It sets the name (required), and the
description, the SEO texts and the collections if given, in one language. It needs no approval, because it is invisible.

The draft gets **one variant with the tax class, an empty SKU, no price and no stock**. Lunar's panel creates its own products the same way (a draft with one variant) and
every page of the panel reads the variant, so a draft without one would not open. The SKU is left empty, not guessed: the panel requires one that is unique, and a person sets it
(an ERP project's SKU comes from the ERP). A person also sets the price and stock, adds images and publishes the product in the panel: the layer's test opens the draft's pages in
the panel. Lunar makes the product's URL (slug) from the name when the product is created.

### Prices, stock and images are not here

By design (ADR-0004, Decisions 3 and 10): an ERP often owns prices and stock (indcom_eshop: ABRA), a wrong price is a worse mistake than a wrong sentence, and images need the
upload rules of Decision 10. A project that wants them adds, in its own pull request and ADR: a command that **proposes** (a new kind of entry in the pending change with the
old and the new value, which `ApplyPendingChangeCommandHandler` writes and the stale check covers), a tool that calls it, the command in `allowed-commands.json`, and tests
(refused on a read only connection, the stale case, nothing changed before approval). Never a tool that writes a price or stock directly.

### Notes for indcom_eshop (and any project with its own Lunar setup)

- **ModelManifest.** indcom replaces `Product` and `ProductVariant` with `ModelManifest::replace()`, and a `created` hook makes a settings row. The layer never names a Lunar model for
  a query or a write: `LunarModels` returns `Product::modelClass()` and the others, so reads, the draft (`new <replacement>`, then its variant) and the apply use the replacement and
  its hooks run. A replacement has to extend Lunar's class. A test registers one and proves it is used.
- **ERP-owned fields.** The text tools touch texts and collections only, never SKU, stock, prices or the tax class of an existing product. A draft's variant has the tax class that
  the tool was given and an empty SKU, which the ERP sync or a person fills: check that the sync does not overwrite or delete a variant it did not make. If the ERP also owns the
  names or the descriptions, empty the handle of that field in `.env` and the field disappears from the tools. A value the ERP changed after the assistant read it makes the
  proposal stale instead of being overwritten.
- **Languages.** `attribute_data` holds a translated text per language code; the tools write the language they name and leave the others. Name the language explicitly when the shop's
  default is not the language of the text.
- **Product types.** indcom has several; the tool requires the id, and each type says which text fields it has. A type that does not map `seo_title` cannot get one.
- **Two queues.** `Pending changes` (this layer, texts and collections proposed by an assistant) and `ParameterProposals` (parameters derived from product descriptions by an import) are
  different, and both sit in the Catalog group. Staff approve each on its own page.
- **Panel middleware.** The page is a page of the panel, not a resource: where the project's panel has `authMiddleware` or a market-address middleware (`RequireAdminMarketAddress`) that
  names resources or pages, check that this page is let through.
- Where the project widens who may connect, the permission `catalog:manage-products` is still what the tools check.

### Tests of the layer

`tests/Feature/AiConnector/Catalogue/`: the read tools; each propose tool records or merges a pending change and changes nothing live; the draft is created invisible with the named type
and tax class and refused for unknown ids; applying writes the right language only and records the decider; discarding; a decided change is not decided again; a stale entry is refused; staff
without the permission are refused (the commands and the page); staff who are not administrators and customers cannot call a tool; the annotations and effects; the replacement of `Product`
in the `ModelManifest` is used. `tests/Support/AiConnector/InteractsWithLunarCatalogue.php` makes the shop (languages, attributes, product type, tax class, products, collections) and staff with and
without the permission.

## Tests

`tests/Feature/AiConnector/Lunar/`: a staff token resolves to the staff member (not to a customer with the same id), a customer's token and session
are nobody's, non-administrators are refused at the consent step and on a tool call, the second factor, the guest's redirect to the Lunar login, and
the page in the panel (revoke, block, unblock, switch). `tests/Support/AiConnector/InteractsWithLunarStaff.php` makes staff and customers.
