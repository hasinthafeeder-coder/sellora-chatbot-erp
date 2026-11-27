# Local authentication setup

Sellora uses Laravel session authentication with **two dedicated login surfaces** on the same guard:

| Surface | URL | Purpose |
| --- | --- | --- |
| Tenant Owner | `/sign-in` | Business workspace access via verified membership |
| System Admin (Super Admin) | `/admin/sign-in` | Platform administration (`users.is_platform_admin`) |

Guests cannot access the business workspace. Business-scoped pages also require an **active business membership** resolved server-side via `BusinessContext`. Client-supplied business IDs are never authorization.

Platform administration requires an explicit `is_platform_admin` flag. A tenant membership `role` label (including any “owner” string) **never** grants System Admin access.

---

## 1. Tenant Owner — local development account

Development-only seeder (refuses to run when `APP_ENV=production`):

```bash
php artisan db:seed --class=DevWorkspaceSeeder
```

This creates:

| Field | Value |
| --- | --- |
| Email | `dev@sellora.test` |
| Password | `password` |
| Business | `Test Catalog Business` (`test-catalog-business`) |
| Membership role | `member` (infrastructure placeholder; not a locked permission matrix) |
| Platform admin | **No** |

It also seeds the fictional test catalog via `TestProductSeeder`.

Optional one-shot after migrate:

```bash
php artisan migrate
php artisan db:seed --class=DevWorkspaceSeeder
```

`DatabaseSeeder` does **not** call `DevWorkspaceSeeder` automatically, so production `migrate --seed` will not create this account.

### Tenant provisioning (current process)

Public self-registration is **not** implemented. Local/dev tenants are provisioned by:

1. `DevWorkspaceSeeder` (above), or
2. Creating a user in the database / tinker, then signing in at `/sign-in` and using **Create business** (`/businesses/create`) when the user has no membership.

Do not invent a new onboarding/billing registration flow here.

### Sign in to the workspace

1. Start the app: `php artisan serve` (and `npm run dev` if assets are not built).
2. Open [http://127.0.0.1:8000/sign-in](http://127.0.0.1:8000/sign-in).
3. Sign in with `dev@sellora.test` / `password`.
4. You are redirected to `/dashboard` with server-resolved business context.
5. Use the sidebar for Products, Inventory, Orders, etc.

Sign out from the user menu (top bar). Logout invalidates the session and returns to `/sign-in`.

### Users without membership

An authenticated user with no active membership can open `/dashboard` and sees a clear empty state. Catalog, inventory, and order routes remain forbidden — Sellora does not invent or assign a business silently.

---

## 2. System Admin (Super Admin) — provisioning

### Local development account

Development-only seeder (refuses production):

```bash
php artisan db:seed --class=DevPlatformAdminSeeder
```

| Field | Value |
| --- | --- |
| Email | `admin@sellora.test` |
| Password | `password` |
| Platform admin | **Yes** (`is_platform_admin = true`) |
| Tenant membership | None (by design) |

Open [http://127.0.0.1:8000/admin/sign-in](http://127.0.0.1:8000/admin/sign-in).

### Safe explicit provisioning (any environment)

No undocumented default production password exists. Create or elevate a platform administrator with operator-supplied credentials:

```bash
php artisan sellora:create-platform-admin admin@example.com --name="Platform Admin"
```

You will be prompted for a password (or pass `--password=` in non-interactive scripts you control). The command sets `is_platform_admin = true` and never grants access via membership role.

Then sign in at `/admin/sign-in`.

### Manual browser checks

1. Guest → `/admin` redirects to `/admin/sign-in`.
2. Platform admin credentials → System Admin landing and business directory.
3. Tenant Owner (`dev@sellora.test`) → `/admin` returns **403**.
4. Membership role `owner` without `is_platform_admin` → `/admin` returns **403**.
5. Platform-only admin → workspace catalog/inventory/orders remain **403** without membership.

---

## 3. Start commands

```bash
php artisan migrate
php artisan db:seed --class=DevWorkspaceSeeder
php artisan db:seed --class=DevPlatformAdminSeeder
php artisan serve
npm run dev
```

With Docker (when Compose is available), follow `docs/README.md` for Postgres/Redis and `docker compose exec app php artisan …`.

---

## 4. Automated auth tests

```bash
composer test:with-sqlite -- --filter=AuthenticationTest
composer test:with-sqlite -- --filter=PlatformAdminAccessBoundaryTest
composer test:with-sqlite -- --filter=AdminAuthenticationTest
composer test:with-sqlite
```
