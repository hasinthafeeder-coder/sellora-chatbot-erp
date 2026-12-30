# BizBot release runbook

This is a proposed process, not evidence that the VPS supports it. The old
Sellora deployment must remain intact until separately approved for retirement.
The existing `DEPLOYMENT_RUNBOOK_V1.md` and `scripts/deploy/deploy.sh` describe
the old in-place deployment and must not be used for BizBot.

## Read-only VPS audit

An authorized administrator needs shell access to the actual VPS, including
read-only sudo where necessary. Do not send credentials, private keys, `.env`,
session cookies, database connection strings, complete cron entries, or service
environment files. Do not run these commands through an unverified SSH host key.
Report only non-secret results and permission failures.

```sh
id
hostname -f
sudo -n virtualmin list-domains --name-only
sudo -n virtualmin list-domains --domain bizbot.lk --multiline |
  grep -Ei '^(domain name|home directory|document root|html directory|php execution mode|php version|ssl)'
sudo -n apachectl -S 2>&1
sudo -n systemctl list-units --all --type=service --no-pager |
  grep -Ei 'apache|httpd|php.*fpm|postgres|mysql|mariadb|redis|queue|sellora|bizbot'
sudo -n systemctl list-unit-files --type=service --no-pager |
  grep -Ei 'php.*fpm|queue|sellora|bizbot'
php -v
php -m
command -v composer node npm psql mysql mariadb redis-cli || true
composer --version
node --version
npm --version
df -h / /home
getenforce 2>/dev/null || true
curl -sSI https://bizbot.lk/
openssl s_client -connect bizbot.lk:443 -servername bizbot.lk -verify_return_error </dev/null 2>/dev/null |
  openssl x509 -noout -subject -issuer -dates
sudo -n ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub
```

Use the Virtualmin/Apache output to identify the actual vhost, document root,
PHP-FPM handler/socket, pool, PHP binary, service account and owners. Inspect the
relevant FPM pool and Apache files with privileged read-only tools, reporting
only paths, directives needed for PHP routing, usernames and permission bits.
Avoid printing environment, authentication, or password directives.
For the actual root, candidate application parent, and every parent directory:

```sh
namei -l /path/to/actual/document/root
ls -ldZ /path/to/actual/document/root /path/to/candidate/parent
```

Ask the DBA to report the database engine and version, server availability,
whether a separate database and least-privilege application role can be
created, and whether the chosen engine is compatible with every migration.
Do not create a database or print credentials. Confirm Redis reachability,
authentication requirements and isolated key prefixes/databases without
printing connection details. Check disk/inodes, filesystem and mount semantics,
symlink support, atomic same-filesystem `rename`, GNU `mv -T`, `flock`,
`realpath`, `sha256sum`, PHP CLI/FPM versions and matching extensions.
PHP-FPM access to the release, private storage, `bootstrap/cache`, and shared
storage must be verified for the actual service identity, including SELinux.

For each known application/service user, report only the count of scheduler
entries, not their contents:

```sh
sudo -n crontab -l -u ACTUAL_USER 2>/dev/null | grep -c '[a]rtisan schedule:run' || true
```

Inspect relevant systemd unit definitions without revealing environment values;
report working directory, executable, user and whether a worker is running.
Determine whether GitHub-hosted runners can connect to the SSH port and
whether an approved deploy user can write only the dedicated root. A host
fingerprint obtained from the server console must be checked independently
against the public host key placed in `SSH_KNOWN_HOSTS`; `ssh-keyscan` alone
does not authenticate the host.

## Required GitHub setup

- Create the `production` GitHub Environment and configure required reviewers
  and deployment branch restrictions for `main`. Verify the repository plan
  actually enforces reviewers. Merely naming the environment in YAML does not
  enforce approval. The environment gates both staging and activation.
- Environment secrets: `SSH_HOST`, `SSH_PORT`, `SSH_USER`, `SSH_PRIVATE_KEY`,
  `SSH_KNOWN_HOSTS`, `BIZBOT_DEPLOY_ROOT`. The port is mandatory.
- Use a dedicated non-root SSH identity and key. Restrict its access to the
  dedicated deployment root and required commands where feasible. Do not add a
  key or alter access until separately approved.
- Pin SSH host keys using a fingerprint independently verified through the VPS
  console or another trusted channel. Account for the SSH port in known_hosts.
- Set repository branch protection and required CI checks as appropriate.
  The workflow is manual only; its named environment approval is essential.

## Provisioning prerequisites — separate approval required

Choose a canonical absolute directory distinct from the old application and
its descendants. The deploy script requires GNU/Linux `bash`, `tar`, `flock`,
`realpath`, `sha256sum`, `curl`, `php` and Composer 2. Verify PHP CLI/FPM
compatibility and required extensions using the actual lockfile and database.
`BIZBOT_STAGE_PORT` defaults to 18765 on loopback; make sure it is available.

With explicit approval, prepare this layout and verify access for the deploy
user and PHP-FPM user. The deploy user must be able to create release files,
write `bootstrap/cache`, and lock the root; the FPM and worker users need only
the necessary traversal/read access plus narrowly scoped writes to shared
storage. Keep `.env` and private storage outside any document root.

```text
DEPLOY_ROOT/
  .bizbot-deploy-root
  incoming/
  releases/
  shared/
    .env
    storage/app/public/
    storage/framework/{cache/data,sessions,views}/
    storage/logs/
  current -> releases/<release-id>    # created only on activation
```

The marker is an empty administrator-created file; it is not an authorization
mechanism. The workflow never creates the root, `.env`, storage directories,
database, or cron entries, and does not reload services. Do not use shared
storage belonging to the old application. Determine retention, encrypted
backups and recovery before accepting uploads. The workflow retains uploaded
archives and releases; cleanup is a separate reviewed operation.

Prepare a fresh `.env` outside releases: `APP_ENV=production`,
`APP_DEBUG=false`, `APP_URL=https://bizbot.lk`, a new `APP_KEY`, secure cookies,
fresh database credentials, logging and mail. Configure `DB_CONNECTION` and
drivers for the audited engine. The example uses PostgreSQL and Redis; neither
is a verified VPS fact. Configure cache, session and queue using an isolated
appropriate backend, and configure trusted proxies only if present.
The application depends on queue workers and the seven scheduled tasks in
`routes/console.php`; install and enable them only after separate approval and
use a queue/cache namespace isolated from the old application. Do not enable
order-lifecycle outbound notifications.

Re-authorize required Meta/WhatsApp accounts and configure
`https://bizbot.lk/integrations/meta/oauth/callback` and
`https://bizbot.lk/integrations/meta/webhook`. Review Gemini, Feeder
(`/integrations/feeder/webhook`), Stripe (`/integrations/stripe/webhook`),
PayHere (`/integrations/payhere/notify`), mail and any commerce endpoints
separately. Keep integrations disabled until their credentials, callbacks and
owner approvals are in place. Never copy old credentials automatically.

## Separately approved first deployment

1. Complete the VPS audit, review every migration and `DatabaseSeeder`, check
   test results, confirm fresh database and backup/recovery plans, and approve
   the exact commit. The deploy workflow/script itself must exist at that SHA.
2. Obtain explicit permission to commit and push these local changes. Commit,
   push to `main`, and obtain a passing CI run for the approved full SHA.
3. Configure and verify the protected `production` Environment and secrets.
   Provision the dedicated root, `.env`, fresh database and storage only after
   their separate approvals. Do not reuse the old setup.
4. Dispatch **Deploy BizBot production**, action `stage`, with the full SHA.
   An Environment reviewer must approve. The run repeats tests/build, checks
   main ancestry, uploads a release, installs locked production Composer
   dependencies and checks loopback health. Record the printed release ID.
   Staging does not change `current`, the document root, or database schema.
5. Review the migration plan and explicitly approve a separate production
   migration. Under an approved maintenance window, an authorized operator
   uses the staged release's PHP binary and runs
   `php artisan migrate --force --no-interaction`, then `migrate:status`.
   Do not run `migrate:fresh`, `db:wipe`, or unreviewed seeders. The workflow
   never migrates. Schema changes cannot be undone by pointer rollback.
6. Approve the first live cutover separately. Arrange a maintenance window,
   trusted certificate, and a documented Apache/Virtualmin restore procedure.
   The vhost must serve `DEPLOY_ROOT/current/public`, allow the Laravel
   `.htaccess` rules, and be able to access the release and shared storage.
   Changing/reloading that vhost is an administrator action outside this
   workflow. On the first cutover, changing the vhost before `current` exists
   can cause downtime; prepare an approved temporary maintenance response.
7. Dispatch action `activate` with the same full SHA and recorded release ID;
   obtain the Environment approval again. The script rechecks loopback health
   and requires a successful read-only migration status check with no pending
   migrations. It atomically switches `current`, then requires trusted HTTPS, the exact
   release marker, `/up`, and JSON `/api/health`. On failure it restores the
   previous pointer or removes the new first pointer. It **cannot** restore
   Apache configuration or roll back the database; an administrator must do
   that using the approved recovery plan. Confirm the old site remains intact.
8. Under separate approval provision a platform admin using
   `php artisan sellora:create-platform-admin EMAIL` with the interactive
   password prompt; do not put the password in shell history or arguments.
   Verify login/registration, tenant isolation, uploads, mail, queues,
   scheduler, logs, HTTPS and each enabled webhook/integration. Existing workers
   are not restarted by this workflow: a separately approved supervisor restart
   or deployment-compatible worker handoff is needed when code changes.
9. Verify rollback with a staged, schema-compatible prior release and the
   approved procedure. Do not retire the old app, workers or configuration
   without a further explicit approval.

For later rollback, dispatch `activate` for a previously staged approved SHA
and release ID after reviewing schema and queued-job compatibility. The
workflow only permits SHAs in the current `main` ancestry. Database restoration
and Apache restoration remain separate, explicitly approved operations.
