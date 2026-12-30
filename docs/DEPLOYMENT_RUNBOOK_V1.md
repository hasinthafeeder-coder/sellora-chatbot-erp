# Sellora — Production Deployment Runbook (Webmin / Virtualmin VPS)

**Document type:** Deployment operations reference (not business-rules authority)  
**Checked against repo:** 2026-12-03  
**Authority:** `SELLORA_BUSINESS_RULES_V1` remains authoritative. Task 32 stays blocked (no role matrix, payment-provider subscriptions/webhooks, prepaid credit packs, or live outbound lifecycle notifications).

## 0. What this runbook covers

Automated (GitHub Actions → SSH) and manual deployment of the Laravel app to the existing **Webmin-managed VPS with Virtualmin** layout (Virtualmin is the hosting control panel on top of Webmin; domain/PHP-FPM/docroot settings live there):

| Item | Value |
| --- | --- |
| App path | `/home/sellora/app` |
| Deploy OS user | `sellora` (never root) |
| Expected document root | `/home/sellora/app/public` |
| PHP | 8.3 (+ `pdo_pgsql`, `pgsql`, `redis`, `mbstring`, `intl`, `pcntl` recommended) |
| Database | PostgreSQL (`DB_CONNECTION=pgsql`) |
| Queue / cache / session | Redis (`QUEUE_CONNECTION=redis`, etc.) |
| Production Git branch | `main` |

This workflow uses **in-place Git updates** under `/home/sellora/app` so Virtualmin’s document root can keep pointing at `…/public`. Release-directory symlink switching is **not** implemented (would require Virtualmin docroot + shared `storage` redesign).

**Rollback of schema-changing migrations is not claimed safe.** See §8.

### 0.1 Env flags that must stay aligned on production `.env`

Do **not** invent §32-blocked features during deploy. Confirm these after every update (also checked by `scripts/deploy/preflight.sh` and `scripts/deploy/post-deploy-smoke.sh`):

| Env | Safe update default | Notes |
| --- | --- | --- |
| `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED` | `false` / unset | Decision 12 kill-switch — stay off until separately authorized |
| `SELLORA_AI_ELIGIBILITY_ENFORCEMENT` | `false` until plans assigned; then `true` | See `docs/SELLORA_SAAS_PRODUCTION_FOUNDATIONS_V1.md` |
| `SELLORA_CREDIT_METERING_ENABLED` / `SELLORA_CREDIT_METERING_ENFORCEMENT` | unset (`true`) | Credit limits. AI is paused for every tenant until prices are loaded (§6A step 5) |
| `SELLORA_BILLING_EMAIL_ENABLED` | `true` once mail works | Low-credit and renewal emails. When off, they are only recorded for the admin |
| `MAIL_MAILER` + `MAIL_*` | Working SMTP | Password reset emails. The default `log` mailer sends nothing and writes reset links to the log |
| `APP_URL` | Public HTTPS URL | Password reset links are built from it |
| `AI_CHAT_RATE_LIMIT_PER_MINUTE` | `20` (or tighter) | `throttle:chat` |
| `META_OAUTH_LIVE_ENABLED` | `false` until Meta app approved | Not flipped by deploy |
| `CACHE_STORE` / `QUEUE_CONNECTION` / `SESSION_DRIVER` | `redis` | Required for AI eligibility locks under load |
| `SESSION_SECURE_COOKIE` | `true` behind HTTPS | Production checklist |

Deploy never overwrites `.env`. Operators merge new keys from `.env.example` manually when needed.

---

## 1. Repository provider status (local inspection)

At the time these files were added:

- The local workspace had **no `git remote` configured**.
- No Origin namespaces were available to this environment.
- No prior `.github/workflows` or deploy scripts existed.
- The only local branch was **`main`** → designated production deploy branch.

**Implication:** GitHub Actions will not run until this repository is pushed to GitHub (or a GitHub-compatible remote) and the secrets below are configured. Until then, use §6 manual deploy.

If you host elsewhere later, keep `scripts/deploy/*.sh` and adapt the CI trigger; do not invent a second production branch without updating `SELLORA_DEPLOY_BRANCH` and the workflow filter.

---

## 2. One-time VPS setup

Run as a sudo-capable admin, then switch to `sellora` where noted. **Do not** overwrite production `.env` or wipe `storage/`.

### 2.1 Confirm Virtualmin document root and PHP-FPM

```bash
# As admin — adjust domain name as in Virtualmin
virtualmin list-domains --name-only
# Inspect the Sellora domain's document root; it must be:
#   /home/sellora/app/public
# If Virtualmin still uses public_html, either:
#   - point the domain document root to /home/sellora/app/public, or
#   - replace public_html with a symlink to app/public (only if you understand the impact)

# Identify PHP-FPM service (do not restart unrelated services)
systemctl list-units 'php*fpm*' --type=service --all
```

Record the active unit (often `php8.3-fpm`). Only put it in deploy config if `sellora` can reload it via a **minimal** sudoers rule:

```text
sellora ALL=(root) NOPASSWD: /bin/systemctl reload php8.3-fpm
```

If unsure, leave `SELLORA_PHP_FPM_SERVICE` empty — `queue:restart` still runs; PHP-FPM workers pick up new PHP files without reload in typical FPM setups.

### 2.2 Ensure the app directory is a clean Git working tree

```bash
sudo -u sellora -H bash -lc 'cd /home/sellora/app && git status && git remote -v'
```

**If it is already a Git checkout** of this project: keep `.env` and `storage/`; ensure the remote points at the GitHub repo (HTTPS deploy key or SSH). Working tree must be clean before automated deploys.

**If it is not a Git checkout** (copied files only):

1. Back up `/home/sellora/app/.env` and `/home/sellora/app/storage` to a path outside the app.
2. Clone into a sibling directory, then move code into place **without replacing** `.env` or `storage`:

```bash
sudo -u sellora -H bash -lc '
  set -euo pipefail
  cd /home/sellora
  git clone git@github.com:YOUR_ORG/Sellora.git app-git
  # Copy tracked code over a maintenance window, preserving .env + storage:
  rsync -a --delete \
    --exclude .env \
    --exclude storage/ \
    --exclude public/storage \
    --exclude node_modules/ \
    --exclude vendor/ \
    app-git/ app/
  # Keep .git for future deploys
  rsync -a app-git/.git/ app/.git/
'
```

3. Restore any missing `.env` from backup. Never commit it.

### 2.3 Deploy configuration and directories

```bash
sudo -u sellora -H bash -lc '
  mkdir -p /home/sellora/deploy \
           /home/sellora/deploy/backups/application \
           /home/sellora/deploy/backups/postgresql
  chmod 700 /home/sellora/deploy \
            /home/sellora/deploy/backups \
            /home/sellora/deploy/backups/application \
            /home/sellora/deploy/backups/postgresql
  cp /home/sellora/app/scripts/deploy/deploy.conf.example /home/sellora/deploy/deploy.conf
  # Edit non-secret settings only:
  #   nano /home/sellora/deploy/deploy.conf
'
```

Optional PHP-FPM line in `/home/sellora/deploy/deploy.conf`:

```bash
SELLORA_PHP_FPM_SERVICE=php8.3-fpm
```

Application-code and database backup settings (non-secret; already defaulted in `deploy.conf.example`):

```bash
SELLORA_APP_BACKUP_DIR=/home/sellora/deploy/backups/application
SELLORA_APP_BACKUP_KEEP=10
SELLORA_DB_BACKUP_DIR=/home/sellora/deploy/backups/postgresql
SELLORA_DB_BACKUP_KEEP=10
```

Every non-dry-run deploy creates a UTC-timestamped `sellora-app-*.tar.gz` of the **currently deployed** tracked Git tree (plus `public/build` when present) **before** any Git checkout, Composer install, asset replacement, or permission mutation. Archives are mode `0600`; the backup directory is mode `0700`. `.env`, uploads under `storage/`, `vendor/`, and PostgreSQL dumps stay **out** of the code archive and must be restored separately.
### 2.4 SSH deploy key (dedicated, non-root)

On the VPS as `sellora`:

```bash
sudo -u sellora -H bash -lc '
  mkdir -p ~/.ssh && chmod 700 ~/.ssh
  ssh-keygen -t ed25519 -f ~/.ssh/deploy_github_actions -N "" -C "sellora-gha-deploy"
  cat ~/.ssh/deploy_github_actions.pub >> ~/.ssh/authorized_keys
  chmod 600 ~/.ssh/authorized_keys ~/.ssh/deploy_github_actions
  # Copy the PRIVATE key once into GitHub Actions secret SSH_PRIVATE_KEY.
  # Do not commit the private key. You may delete the local private key copy after upload if desired.
'
```

Pin host identity from your workstation:

```bash
ssh-keyscan -p 22 YOUR_VPS_HOST
# Put the exact lines into GitHub secret SSH_KNOWN_HOSTS
```

### 2.5 Queue worker under supervision

Workers are required for Meta webhooks / outbound jobs. Example systemd user or system unit (adjust paths):

```ini
# /etc/systemd/system/sellora-queue.service
[Unit]
Description=Sellora Laravel queue worker
After=network.target redis-server.service postgresql.service

[Service]
User=sellora
Group=sellora
Restart=always
WorkingDirectory=/home/sellora/app
ExecStart=/usr/bin/php artisan queue:work redis --sleep=1 --tries=5 --timeout=120
# queue:restart during deploy signals this process to exit after the current job

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now sellora-queue.service
```

Queue workers **are** required for Meta webhooks / inbound AI jobs. Laravel’s `/up` health route and `/api/health` are used for post-deploy checks; run `scripts/deploy/post-deploy-smoke.sh` after each update.

### 2.5A Laravel scheduler (required)

`routes/console.php` registers scheduled work, so production **must** run the Laravel scheduler once per minute. Without it, stale credit reservations are never released, billing renewal reminders and notification retries never run, and Meta ads spend / conversation follow-ups stop.

| Schedule | Entry | Notes |
| --- | --- | --- |
| every 5 min | `ProcessDueConversationFollowUps` (queued job) | Only businesses with follow-ups enabled; outbound stays gated by `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED` |
| hourly | `SyncMetaAdsSpend` (queued job) | Only `connected` Meta marketing connections |
| every 5 min | `sellora:expire-stale-credit-reservations` | `withoutOverlapping` |
| daily 09:00 Asia/Colombo | `sellora:billing-renewal-reminders` | `withoutOverlapping` |
| every 15 min | `sellora:billing-notifications:retry` | `withoutOverlapping` |
| every 5 min | `sellora:meta-conversions:dispatch-due` | `withoutOverlapping`; nothing is sent while `META_CAPI_ENABLED=false` (see `SELLORA_META_CAPI_OPERATIONS_V1.md`) |
| every 10 min | `sellora:feeder-webhooks:process-pending` | `withoutOverlapping`; processes only `accepted` Feeder events older than 5 min and prunes expired webhook nonces (see `SELLORA_STAGE_4_2_DELIVERY_LIFECYCLE_V1.md`) |

`sellora:retry-failed-platform-webhooks` and `sellora:meta-conversions:requeue` are intentionally **not** scheduled; they are operator recovery commands. Retrying held or failed Feeder events (`sellora:feeder-webhooks:process-pending --include-held` / `--include-failed`) is likewise manual only and is recorded in the security audit log.

Install exactly **one** cron entry for the `sellora` user (Webmin → System → Scheduled Cron Jobs, or `crontab -e` as `sellora`). Never run it as root, and never add a second entry on the same host:

```cron
* * * * * cd /home/sellora/app && php artisan schedule:run >> /dev/null 2>&1
```

Requirements and checks:

- Use the same PHP CLI binary as deploys (`php -v` = 8.3). If Virtualmin installs several PHP versions, use the full path (e.g. `/usr/bin/php8.3`).
- `CACHE_STORE=redis` — `withoutOverlapping()` uses cache locks.
- The supervised queue worker (§2.5) must be running — `Schedule::job(...)` entries only enqueue work.
- Verify: `php artisan schedule:list` shows the six entries; `crontab -l -u sellora` shows one `schedule:run` line; `post-deploy-smoke.sh` warns if the cron entry is missing.
- Single VPS only. If more than one app server ever runs cron, the schedule needs `onOneServer()` first (not configured today).
- `php artisan schedule:work` is for local/Docker development only (`docker compose` `scheduler` service); do not use it as a production substitute for cron.

### 2.6 Ready flag

After preflight passes:

```bash
sudo -u sellora -H bash -lc '
  cd /home/sellora/app && bash scripts/deploy/preflight.sh
  touch /home/sellora/deploy/READY
'
```

Non-dry-run deploys refuse to proceed without this flag.

---

## 3. One-time GitHub configuration

1. Create/push the GitHub repository; set default branch to `main`.
2. Add a local remote (example only — use your real URL):

```bash
git remote add origin git@github.com:YOUR_ORG/Sellora.git
git push -u origin main
```

3. Create a GitHub **Environment** named `production` (workflow references it). Prefer required reviewers / a wait timer before the first live deploy.
4. Add repository or environment secrets:

| Secret | Purpose |
| --- | --- |
| `SSH_HOST` | VPS hostname or IP |
| `SSH_USER` | Must be `sellora` (workflow refuses any other value) |
| `SSH_PRIVATE_KEY` | Private key authorized for `sellora` |
| `SSH_KNOWN_HOSTS` | Output of `ssh-keyscan` for the host (pinned; StrictHostKeyChecking=yes) |
| `SSH_PORT` | Optional; default `22` if omitted — set explicitly if non-standard |
| `SELLORA_APP_PATH` | Optional; default `/home/sellora/app` (workflow refuses other paths) |

5. Leave push-triggered deploys **off** until a dry-run succeeds. Set repository variable `SELLORA_ENABLE_PUSH_DEPLOY=true` only after §5 step 4. Until then, only `workflow_dispatch` runs the job.

**Never** store production `.env`, database passwords, Meta secrets, or Gemini keys in GitHub Actions secrets for this workflow — they remain on the VPS `.env` only.

---

## 4. How a future push triggers deployment

1. Merge/commit to **`main`** and `git push origin main`.
2. GitHub Actions workflow `.github/workflows/deploy-production.yml` runs **only if** repository variable `SELLORA_ENABLE_PUSH_DEPLOY=true` (or via manual `workflow_dispatch`). Concurrency group `sellora-production-deploy` does not cancel in-flight deploys.
3. Runner builds Vite assets (`npm ci && npm run build`), uploads `public/build` as a tarball over SCP.
4. Runner SSHs as `sellora` with pinned `SSH_KNOWN_HOSTS` (`StrictHostKeyChecking=yes`) and runs:
   - `bash scripts/deploy/preflight.sh`
   - `bash scripts/deploy/deploy.sh --ref <sha> --assets-archive /tmp/sellora-build-<sha>.tgz`
5. Remote script: verifies user/path, acquires flock, fetches Git, fast-forward (or detached checkout of the SHA), `composer install --no-dev`, extracts assets, preserves `.env` + storage, backs up PostgreSQL, `php artisan migrate --force`, rebuilds caches, `queue:restart`, optional PHP-FPM reload, HTTP health checks, writes `storage/app/deploy/REVISION`.

Manual/dry-run from Actions: **Actions → Deploy production → Run workflow** with `dry_run=true`.

---

## 5. First deployment of these scripts

Chicken-and-egg: the VPS must already contain `scripts/deploy/*` before Actions can call them.

1. Commit the deploy files on `main` and push **or** copy `scripts/deploy/` to the VPS once. First push is safe while `SELLORA_ENABLE_PUSH_DEPLOY` is unset (job skipped) and/or secrets are missing.
2. On VPS: complete §2, run preflight, create `READY`.
3. Configure §3 secrets (and the `production` environment protections).
4. Run workflow_dispatch with `dry_run=true`.
5. Run a real deploy via workflow_dispatch (recommended) or set `SELLORA_ENABLE_PUSH_DEPLOY=true` and push.

---

## 6. Manual deploy (no CI yet)

From a trusted machine with SSH access and Node.js:

```bash
export SELLORA_SSH_HOST=YOUR_VPS_HOST
export SELLORA_SSH_USER=sellora
# optional: export SELLORA_SSH_IDENTITY=~/.ssh/sellora_deploy

# Dry-run
./scripts/deploy/manual-deploy.sh --dry-run

# Production deploy of remote main tip
./scripts/deploy/manual-deploy.sh
```

Or SSH interactively:

```bash
ssh sellora@YOUR_VPS_HOST
cd /home/sellora/app
bash scripts/deploy/preflight.sh
bash scripts/deploy/deploy.sh --dry-run
bash scripts/deploy/deploy.sh
bash scripts/deploy/post-deploy-smoke.sh
```

If assets are built on the server instead of CI:

```bash
# in /home/sellora/deploy/deploy.conf
SELLORA_BUILD_ASSETS_ON_SERVER=1
```

---

## 6A. Updating an existing Webmin / Virtualmin build (recommended sequence)

Use this when an older Sellora build is already live under `/home/sellora/app` and you need to land the latest `main` changes **without** enabling §32-blocked items.

### Preconditions

1. VPS app tree is a clean Git checkout (or convert once per §2.2).
2. `/home/sellora/deploy/deploy.conf` exists (from `deploy.conf.example`).
3. `READY` flag exists after a successful preflight: `/home/sellora/deploy/READY`.
4. Production `.env` already has PostgreSQL + Redis; do **not** copy local `.env`.
5. Supervised queue worker exists (`sellora-queue.service` or equivalent).
6. Do **not** set `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED=true`.
7. Only set `SELLORA_AI_ELIGIBILITY_ENFORCEMENT=true` after Super Admin has assigned billing plans.

### Step-by-step (on VPS as `sellora`, or via `manual-deploy.sh`)

```bash
# 0) SSH as sellora (never root for deploy)
ssh sellora@YOUR_VPS_HOST
cd /home/sellora/app

# 1) Preflight (read-only) — PHP 8.3, extensions, clean tree, env flag INFO lines
bash scripts/deploy/preflight.sh

# 2) Optional: merge NEW keys into .env from .env.example by hand
#    (deploy will NOT overwrite .env). Typical new keys since older builds:
#      SELLORA_AI_ELIGIBILITY_ENFORCEMENT=false
#      # SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED=false
#      AI_CHAT_RATE_LIMIT_PER_MINUTE=20
#      SESSION_SECURE_COOKIE=true
#    Leave outbound false. Flip AI enforcement only after plans exist.

# 3) Dry-run (no Git/composer/DB/cache mutation; no backups written)
bash scripts/deploy/deploy.sh --dry-run

# 4) Live update (order inside deploy.sh):
#    - application-code tar.gz backup
#    - git fetch + ff-only (or --ref SHA)
#    - composer install --no-dev (never composer update)
#    - assets archive or SELLORA_BUILD_ASSETS_ON_SERVER=1
#    - storage/bootstrap/cache permissions + storage:link if missing
#    - PostgreSQL pg_dump backup
#    - php artisan migrate --force
#    - optimize:clear + config/route/view(/event):cache
#    - queue:restart
#    - optional PHP-FPM reload
#    - HTTP /up + /api/health
bash scripts/deploy/deploy.sh
# Prefer maintenance window for schema-heavy releases:
# bash scripts/deploy/deploy.sh --maintenance

# 5) Load AI prices and the exchange rate. Needed once after the first deploy, then after
#    every change to config/ai_pricing.php or when the rate changes. Safe to repeat.
php artisan sellora:sync-ai-prices --usd-lkr=<LKR per 1 USD>

# 6) Post-deploy smoke (read-only verification + flag checks)
bash scripts/deploy/post-deploy-smoke.sh
```

From a workstation (builds Vite locally, uploads archive, then runs remote deploy):

```bash
export SELLORA_SSH_HOST=YOUR_VPS_HOST
export SELLORA_SSH_USER=sellora
./scripts/deploy/manual-deploy.sh --dry-run
./scripts/deploy/manual-deploy.sh
# then SSH and run post-deploy-smoke.sh, or:
ssh sellora@YOUR_VPS_HOST 'cd /home/sellora/app && bash scripts/deploy/post-deploy-smoke.sh'
```

### What deploy does **not** do (by design)

- Does not enable outbound lifecycle notifications, payment providers, prepaid packs, or role matrices
- Does not run `composer update`, `migrate:fresh`, `db:wipe`, or `git reset --hard` on dirty trees
- Does not install or modify the `schedule:run` cron entry — that is a one-time server setup step (§2.5A); deploy leaves the existing crontab untouched
- Does not restart Redis/PostgreSQL

### Webmin / Virtualmin gotchas

| Topic | Guidance |
| --- | --- |
| Document root | Virtualmin domain must serve `/home/sellora/app/public`, not `public_html` with an old copy |
| PHP CLI vs FPM | `php -v` for `sellora` CLI must match the Virtualmin PHP-FPM version (8.3). Mismatched CLI breaks `artisan` while the site “looks fine” |
| Permissions | `storage/` and `bootstrap/cache` must be writable by the FPM/pool user (`sellora`). Deploy runs `chmod -R ug+rwX` on those trees only |
| Queue worker | Use systemd `sellora-queue.service` (`queue:work redis`). Webmin “Custom Commands” alone are not durable supervision |
| Scheduler | **Required.** One `* * * * * cd /home/sellora/app && php artisan schedule:run` cron entry for user `sellora` (§2.5A). Webmin “Scheduled Cron Jobs” is fine for this; use the PHP 8.3 CLI path |
| Redis | Production: `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, `SESSION_DRIVER=redis`, `REDIS_CLIENT=phpredis` with PHP `redis` ext preferred |
| Secrets | Keep Gemini/Meta/DB credentials only in VPS `.env`. Never paste into Webmin notes or GitHub deploy secrets |
| Asset builds | Prefer CI/`manual-deploy.sh` Vite build; server Node is optional via `SELLORA_BUILD_ASSETS_ON_SERVER=1` |

---

## 7. Verify the live commit

```bash
sudo -u sellora -H bash -lc '
  cd /home/sellora/app
  git rev-parse HEAD
  cat storage/app/deploy/REVISION
  bash scripts/deploy/post-deploy-smoke.sh
  curl -fsS "$(grep ^APP_URL= .env | cut -d= -f2- | tr -d "\"")/up"
  curl -fsS "$(grep ^APP_URL= .env | cut -d= -f2- | tr -d "\"")/api/health"
'
```

GitHub Actions also prints `REVISION` in the “Show deployed revision” step.

Manual verification checklist after an update:

- [ ] `storage/app/deploy/REVISION` matches expected `main` commit
- [ ] `GET /up` and `GET /api/health` return HTTP 200
- [ ] `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED` still false/unset
- [ ] `SELLORA_AI_ELIGIBILITY_ENFORCEMENT` matches operator intent (plans assigned ⇒ true)
- [ ] `php artisan sellora:sync-ai-prices --check` passes
- [ ] `php artisan queue:failed` empty or understood
- [ ] `systemctl status sellora-queue` active (or equivalent worker)
- [ ] Sign-in / register / one tenant dashboard page loads
- [ ] "Forgot password?" delivers an email (needs the queue worker) and the link changes the password. Platform admins are excluded: reset them with `php artisan sellora:create-platform-admin`
- [ ] No live Meta outbound or lifecycle notifications enabled without approval

---

## 8. Recovery

### 8.1 Failed deploy before migrations

1. Read the Actions / SSH log for the first failing step.
2. Ensure working tree is clean: `git status`.
3. If Git/composer already mutated the tree, consider restoring tracked files from the newest application-code archive under `/home/sellora/deploy/backups/application/` (see §8.4) **without** overwriting `.env` or `storage/`.
4. Fix the cause (permissions, composer, missing assets).
5. Re-run deploy. The flock prevents concurrent retries.

### 8.2 Failed migrations

1. App may be mid-migration — check `php artisan migrate:status`.
2. Latest dump: `/home/sellora/deploy/backups/postgresql/*.dump`.
3. Prefer fixing forward with a corrected migration in a new commit.
4. Restore from dump **only** with explicit authorization and a maintenance window:

```bash
# Example — destructive; do not run casually
# pg_restore --clean --if-exists -d "$DB" /home/sellora/deploy/backups/postgresql/….dump
```

5. `php artisan up` if maintenance mode was left on (`bash scripts/deploy/deploy.sh --maintenance`).

### 8.3 Code rollback (no schema incompatibility)

Preferred when the previous commit is still on `origin/main` ancestry:

```bash
sudo -u sellora -H bash -lc '
  cd /home/sellora/app
  bash scripts/deploy/deploy.sh --ref PREVIOUS_GOOD_SHA
'
```

Only safe when the DB schema remains compatible with that commit. **Do not claim rollback is safe across destructive migrations.**

### 8.4 Restore from application-code archive

Use when you need the exact pre-deploy tree (including the then-deployed `public/build`) and Git history alone is insufficient.

```bash
# Inspect archives (mode 0600; directory 0700)
ls -lt /home/sellora/deploy/backups/application/sellora-app-*.tar.gz

# Extract to a staging directory — never extract straight over a live tree blindly
sudo -u sellora -H bash -lc '
  set -euo pipefail
  ARCHIVE=/home/sellora/deploy/backups/application/sellora-app-YYYYMMDDTHHMMSSZ-COMMIT.tar.gz
  STAGE=$(mktemp -d /tmp/sellora-app-restore.XXXXXX)
  tar -xzf "$ARCHIVE" -C "$STAGE"
  # Review $STAGE, then copy tracked files into /home/sellora/app while preserving:
  #   - /home/sellora/app/.env
  #   - /home/sellora/app/storage/ (uploads, logs, caches)
  #   - PostgreSQL (restore separately from SELLORA_DB_BACKUP_DIR if needed)
  # Example (maintenance window; review paths first):
  # rsync -a --delete \
  #   --exclude .env \
  #   --exclude storage/ \
  #   --exclude .git/ \
  #   --exclude vendor/ \
  #   "$STAGE"/ /home/sellora/app/
'
```

Application-code archives are **not** a substitute for `.env`, user-upload, or database backups. Keep those separate.
---

## 9. Safety rules (non-negotiable)

- Never commit `.env`, private keys, or `*.pem`.
- Never run `composer update` on production.
- Never `git reset --hard` on a dirty production tree (script refuses dirty trees).
- Never delete `storage/` or user uploads.
- Never change Meta / Gemini / DB credentials as part of deploy.
- Deploy only from `main` (or an ancestor commit of `origin/main`).
- Do not deploy to the real VPS from CI until secrets + READY flag + dry-run succeed.
- Application-code backup must succeed before any deploy mutation; dry-run must not create or prune archives.
- Keep application-code archives, PostgreSQL dumps, and `.env`/uploads as separate restore channels.

---

## 10. Troubleshooting

| Symptom | Check |
| --- | --- |
| “Missing ready flag” | `touch /home/sellora/deploy/READY` after preflight |
| “Working tree is dirty” | `git status`; resolve manually; do not force reset blindly |
| “Missing public/build/manifest.json” | Ensure CI/manual asset upload or `SELLORA_BUILD_ASSETS_ON_SERVER=1` |
| Health check fail | `APP_URL`, TLS, Virtualmin docroot → `public`, `php artisan optimize:clear` |
| Queue jobs stuck | `systemctl status sellora-queue`, Redis up, `php artisan queue:restart` |
| Concurrent deploy error | Wait for flock release; check `storage/app/deploy/deploy.lock` |
| SSH host key failure | Refresh `SSH_KNOWN_HOSTS` from `ssh-keyscan` |
| CLI artisan fails, site OK | PHP CLI version ≠ Virtualmin PHP-FPM 8.3; align both |
| Smoke fails on outbound flag | Set `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED=false` (or unset) |
| AI locks / eligibility flaky | Ensure `CACHE_STORE=redis` + phpredis; not `array`/`file` under multi-worker |

---

## 11. Related docs

- `docs/SELLORA_SAAS_PRODUCTION_FOUNDATIONS_V1.md` — production env flags, AI eligibility, operator checklist
- `docs/LOCAL_AUTH_SETUP.md` §5 — VPS admin/demo provisioning (not part of deploy)
- `docs/chatbot/CHATBOT_OPERATIONS_RUNBOOK_V1.md` — queue / Meta / Gemini ops
- `scripts/deploy/deploy.conf.example` — non-secret deploy settings
- `scripts/deploy/preflight.sh` — read-only pre-deploy checks
- `scripts/deploy/deploy.sh` — non-destructive-guarded production update
- `scripts/deploy/post-deploy-smoke.sh` — read-only post-deploy verification
- `scripts/deploy/manual-deploy.sh` — workstation SSH wrapper with Vite asset upload
