# AI connector: Lunar staff as the principals

The addon layer `lunar` ([ADR-0004](https://github.com/eSoul-cz/esoul-infrastructure/blob/master/docs/adr/0004-client-ai-connector.md),
Decisions 3 and 4) makes the **staff of the Lunar admin panel** the people who connect an assistant, in the MCP server of
[docs/ai-connector.md](ai-connector.md). A customer (`users`) never connects one. This layer has the `whoami` tool of `core` only; the catalogue
tools are a later layer.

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

## Tests

`tests/Feature/AiConnector/Lunar/`: a staff token resolves to the staff member (not to a customer with the same id), a customer's token and session
are nobody's, non-administrators are refused at the consent step and on a tool call, the second factor, the guest's redirect to the Lunar login, and
the page in the panel (revoke, block, unblock, switch). `tests/Support/AiConnector/InteractsWithLunarStaff.php` makes staff and customers.
