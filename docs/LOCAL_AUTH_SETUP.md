# Local authentication setup

Sellora uses Laravel session authentication with **two dedicated login surfaces** on the same guard:

| Surface | URL | Purpose |
| --- | --- | --- |
| Tenant signup | `/register` | Self-serve account creation (never grants platform admin) |
| Tenant Owner | `/sign-in` | Business workspace access via verified membership |
| System Admin (Super Admin) | `/admin/sign-in` | Platform administration (`users.is_platform_admin`) |

Auth POSTs are additionally IP-throttled (`throttle:auth`). Credential lockout remains email|ip in `LoginRequest`.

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

It also seeds the fictional linen-dress proof catalog via `TestProductSeeder`.

Optional one-shot after migrate:

```bash
php artisan migrate
php artisan db:seed --class=DevWorkspaceSeeder
```

`DatabaseSeeder` does **not** call `DevWorkspaceSeeder` automatically, so production `migrate --seed` will not create this account.

### Demo store catalog (25 products) for chatbot manual testing

After the test tenant exists, seed the fictional electronics / home / lifestyle demo catalog with an **explicit business selector**. This command is **not** part of `DatabaseSeeder` or production migrate-seed.

```bash
php artisan sellora:seed-demo-catalog --business=test-catalog-business
```

| Option | Meaning |
| --- | --- |
| `--business=` | Required business **id** or **slug**. Never inferred; refuses ambiguous selectors. |
| `--confirm-demo-seed` | Required when `APP_ENV` is not `local`/`testing`, or when the target is not `test-catalog-business`. |

Behaviour:

- Creates missing `DEMO-*` products (25) with categories, LKR prices, and opening stock via `StockMovementService`.
- Re-runs are idempotent: no duplicate SKUs; existing on-hand quantities are never reset.
- Prints created / already-present counts, stock initialization summary, and final `DEMO-*` count.
- Does not create tenants, truncate tables, or call external AI/messaging APIs.

VPS / non-local example (existing PostgreSQL tenant):

```bash
php artisan sellora:seed-demo-catalog --business=test-catalog-business --confirm-demo-seed
```

Manual check after seeding:

1. Sign in at `/sign-in` as `dev@sellora.test` / `password` (or your VPS tenant owner).
2. Open **Products** (`/products`) and **Inventory** (`/inventory`) — confirm the 25 `DEMO-*` rows.
3. Open **Chatbot** (`/chatbot`), ensure knowledge/delivery rules are configured if you want real delivery answers (do not invent fees).
4. Use Conversations / connected WhatsApp (or your usual chatbot test path) with sample questions such as:
   - `Do you have Samsung Galaxy A15?`
   - `Samsung Galaxy A15 eke price eka kiyada?`
   - `Wireless headphones monawada thiyenne?`
   - `Anker power bank 2k ganna puluwanda?`
   - `iPhone 13 ekak stock thiyenawada?`

### Tenant provisioning (current process)

Public self-registration is **not** implemented. Local/dev tenants are provisioned by:

1. `DevWorkspaceSeeder` (above), or
2. `php artisan sellora:create-demo-workspace …` (any environment; see §5), or
3. Creating a user in the database / tinker, then signing in at `/sign-in` and using **Create business** (`/businesses/create`) when the user has no membership.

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
composer test:with-sqlite -- --filter=CreateDemoWorkspaceCommandTest
composer test:with-sqlite -- --filter=DemoCatalogSeederTest
composer test:with-sqlite
```

---

## 5. Production VPS provisioning (PostgreSQL already migrated)

App path: `/home/sellora/app`. Run as the `sellora` Linux user (not root). Migrations are assumed already applied — do **not** run `migrate:fresh`, `db:wipe`, or truncate.

Passwords must be supplied at execution time. Prefer an interactive prompt, or a short-lived shell variable. Do not commit passwords, put them in source, or leave them in shell history if you can avoid it.

### 5.1 Create the Super Admin (platform admin)

```bash
sudo -u sellora -H bash -lc 'cd /home/sellora/app && php artisan sellora:create-platform-admin YOUR_ADMIN_EMAIL --name="Platform Admin"'
```

You will be prompted for a password (not echoed). Then open `/admin/sign-in` and sign in with that email.

Verify:

1. `/admin/sign-in` accepts the new credentials and lands on System Admin.
2. The same user without a tenant membership still cannot open workspace catalog routes (expected 403).
3. A Tenant Owner account still gets **403** on `/admin`.

### 5.2 Create the Tenant Owner + demo business + sample catalog/stock

This reuses `BusinessService` and `DemoCatalogSeeder` (25 fictional `DEMO-*` products with opening balances via `StockMovementService`). It does **not** run from ordinary `db:seed` / `DatabaseSeeder`.

Interactive (recommended — password prompted, never printed):

```bash
sudo -u sellora -H bash -lc 'cd /home/sellora/app && php artisan sellora:create-demo-workspace YOUR_OWNER_EMAIL --name="Demo Owner" --with-demo-catalog --confirm-demo-seed'
```

Using a short-lived environment variable (still do not log or echo it):

```bash
sudo -u sellora -H bash -lc 'cd /home/sellora/app && read -s SELLORA_DEMO_WORKSPACE_PASSWORD && export SELLORA_DEMO_WORKSPACE_PASSWORD && php artisan sellora:create-demo-workspace YOUR_OWNER_EMAIL --name="Demo Owner" --with-demo-catalog --confirm-demo-seed && unset SELLORA_DEMO_WORKSPACE_PASSWORD'
```

Defaults:

| Field | Value |
| --- | --- |
| Business name | `Test Catalog Business` |
| Business slug | `test-catalog-business` |
| Membership role | `member` (infrastructure placeholder; roles matrix unlocked) |
| Platform admin | **No** |
| Catalog | 25 `DEMO-*` products when `--with-demo-catalog` is set |

Idempotent: re-running updates the user’s password/name, reuses the business slug, does not duplicate memberships/products, and does not reset existing stock.

If the demo business already exists and you only need catalog/stock:

```bash
sudo -u sellora -H bash -lc 'cd /home/sellora/app && php artisan sellora:seed-demo-catalog --business=test-catalog-business --confirm-demo-seed'
```

### 5.3 Log in and verify

| Check | How |
| --- | --- |
| Super Admin | Open `/admin/sign-in` → System Admin landing + tenant directory |
| Tenant Owner | Open `/sign-in` → dashboard for `Test Catalog Business` |
| Products | `/products` shows 25 `DEMO-*` SKUs for that business only |
| Stock | `/inventory` shows opening quantities matching the demo seed |
| Isolation | Tenant Owner gets **403** on `/admin`; Super Admin without membership gets **403** on `/products` |
| Idempotency | Re-run §5.2 — product/stock counts must not double |

Do not create fake Meta/WhatsApp connections as part of this provisioning.
