#!/usr/bin/env bash
# Sellora post-deploy smoke checks (read-only).
# Does not mutate Git, vendor, database, caches, .env, or storage uploads.
#
# Usage (on VPS as sellora):
#   ./scripts/deploy/post-deploy-smoke.sh
#   ./scripts/deploy/post-deploy-smoke.sh --conf /home/sellora/deploy/deploy.conf
#
# Exit codes:
#   0 — required checks passed (warnings may still be printed)
#   1 — one or more required checks failed

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib.sh
source "${SCRIPT_DIR}/lib.sh"

CONF_PATH=""
while [[ $# -gt 0 ]]; do
  case "$1" in
    --conf)
      CONF_PATH="${2:-}"
      shift 2
      ;;
    -h|--help)
      sed -n '1,16p' "$0"
      exit 0
      ;;
    *)
      sellora_die "Unknown argument: $1"
      ;;
  esac
done

sellora_load_conf "${CONF_PATH}"
sellora_assert_deploy_identity

cd "${SELLORA_APP_PATH}"

sellora_log "=== Sellora post-deploy smoke ==="
sellora_log "User: $(id -un)  Host: $(hostname -f 2>/dev/null || hostname)"
sellora_log "App path: ${SELLORA_APP_PATH}"

failures=0
warnings=0

pass() { sellora_log "OK  $1"; }
warn() { sellora_warn "WARN $1"; warnings=$((warnings + 1)); }
fail() { sellora_warn "FAIL $1"; failures=$((failures + 1)); }

# --- Revision / Git ---
if [[ -f storage/app/deploy/REVISION ]]; then
  pass "REVISION present"
  sed 's/^/  /' storage/app/deploy/REVISION
else
  warn "REVISION missing (deploy.sh writes this on successful deploy)"
fi

if [[ -d .git ]]; then
  pass "Git tree present @ $(git rev-parse --short HEAD 2>/dev/null || echo unknown)"
else
  fail "Not a Git working tree"
fi

# --- PHP CLI vs expected ---
php_version="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
if [[ "${php_version}" == "8.3" || "${php_version}" == "8.4" ]]; then
  pass "PHP CLI ${php_version}"
else
  fail "PHP CLI ${php_version} (expected 8.3+; Webmin/Virtualmin FPM version must match CLI)"
fi

php_modules="$(php -m)"
for ext in pdo_pgsql pgsql redis; do
  if grep -qi "^${ext}$" <<< "${php_modules}"; then
    pass "PHP extension ${ext}"
  else
    if [[ "${ext}" == "redis" ]]; then
      warn "PHP extension redis not loaded in CLI (queue/cache may still work via predis if configured; phpredis is preferred)"
    else
      fail "PHP extension missing: ${ext}"
    fi
  fi
done

# --- Writable paths (non-destructive probe) ---
for dir in storage storage/logs storage/framework bootstrap/cache; do
  if [[ -d "${dir}" && -w "${dir}" ]]; then
    pass "Writable ${dir}"
  else
    fail "Not writable: ${dir} (fix ownership for sellora / Virtualmin domain user)"
  fi
done

# --- Production env flags (values only; never print secrets) ---
app_env="$(sellora_env_get APP_ENV)"
app_debug="$(sellora_env_get APP_DEBUG)"
queue_conn="$(sellora_env_get QUEUE_CONNECTION)"
cache_store="$(sellora_env_get CACHE_STORE)"
session_driver="$(sellora_env_get SESSION_DRIVER)"
db_conn="$(sellora_env_get DB_CONNECTION)"
session_secure="$(sellora_env_get SESSION_SECURE_COOKIE)"
ai_enforce="$(sellora_env_get SELLORA_AI_ELIGIBILITY_ENFORCEMENT)"
outbound="$(sellora_env_get SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED)"
chat_limit="$(sellora_env_get AI_CHAT_RATE_LIMIT_PER_MINUTE)"
meta_oauth_live="$(sellora_env_get META_OAUTH_LIVE_ENABLED)"

sellora_log "INFO APP_ENV=${app_env:-'(unset)'} APP_DEBUG=${app_debug:-'(unset)'} DB_CONNECTION=${db_conn:-'(unset)'}"
sellora_log "INFO QUEUE_CONNECTION=${queue_conn:-'(unset)'} CACHE_STORE=${cache_store:-'(unset)'} SESSION_DRIVER=${session_driver:-'(unset)'}"
sellora_log "INFO SELLORA_AI_ELIGIBILITY_ENFORCEMENT=${ai_enforce:-'(unset/default false)'}"
sellora_log "INFO SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED=${outbound:-'(unset/default false)'}"
sellora_log "INFO AI_CHAT_RATE_LIMIT_PER_MINUTE=${chat_limit:-'(unset/default 20)'}"
sellora_log "INFO META_OAUTH_LIVE_ENABLED=${meta_oauth_live:-'(unset/default false)'}"
sellora_log "INFO SESSION_SECURE_COOKIE=${session_secure:-'(unset)'}"

[[ "${app_env}" == "production" ]] || warn "APP_ENV is '${app_env}' (expected production on VPS)"
if [[ "${app_debug}" == "true" || "${app_debug}" == "1" ]]; then
  fail "APP_DEBUG is enabled — must be false in production"
fi
[[ "${db_conn}" == "pgsql" ]] || fail "DB_CONNECTION is '${db_conn}' (expected pgsql)"
[[ "${queue_conn}" == "redis" ]] || warn "QUEUE_CONNECTION is '${queue_conn}' (production expects redis + queue worker)"
[[ "${cache_store}" == "redis" ]] || warn "CACHE_STORE is '${cache_store}' (production expects redis for AI eligibility locks)"
[[ "${session_driver}" == "redis" ]] || warn "SESSION_DRIVER is '${session_driver}' (production expects redis)"

# Outbound lifecycle notifications stay off until separately authorized (§32 / Decision 12).
case "${outbound:-false}" in
  1|true|TRUE|yes|YES|on|ON)
    fail "SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED is enabled — keep false until separately authorized"
    ;;
  *)
    pass "Order lifecycle outbound notifications disabled"
    ;;
esac

case "${ai_enforce:-false}" in
  1|true|TRUE|yes|YES|on|ON)
    pass "AI eligibility enforcement enabled (ensure plans are assigned to tenants)"
    ;;
  *)
    warn "SELLORA_AI_ELIGIBILITY_ENFORCEMENT is off — enable only after Super Admin assigns plans"
    ;;
esac

# Credit limits are on by default; without prices AI is paused for every tenant.
credit_metering="$(sellora_env_get SELLORA_CREDIT_METERING_ENABLED)"
credit_enforce="$(sellora_env_get SELLORA_CREDIT_METERING_ENFORCEMENT)"
sellora_log "INFO SELLORA_CREDIT_METERING_ENABLED=${credit_metering:-'(unset/default true)'}"
sellora_log "INFO SELLORA_CREDIT_METERING_ENFORCEMENT=${credit_enforce:-'(unset/default true)'}"
if php artisan sellora:sync-ai-prices --check --no-interaction; then
  pass "AI price check"
else
  fail "AI prices missing — run: php artisan sellora:sync-ai-prices --usd-lkr=<rate>"
fi

if [[ -n "${chat_limit}" && ! "${chat_limit}" =~ ^[1-9][0-9]*$ ]]; then
  warn "AI_CHAT_RATE_LIMIT_PER_MINUTE='${chat_limit}' looks invalid (expected positive integer)"
else
  pass "AI_CHAT_RATE_LIMIT_PER_MINUTE=${chat_limit:-20 (config default)}"
fi

case "${meta_oauth_live:-false}" in
  1|true|TRUE|yes|YES|on|ON)
    warn "META_OAUTH_LIVE_ENABLED is true — only OK with a configured Meta app and separate approval"
    ;;
  *)
    pass "META_OAUTH_LIVE_ENABLED off (safe default)"
    ;;
esac

if [[ "${session_secure}" == "true" || "${session_secure}" == "1" ]]; then
  pass "SESSION_SECURE_COOKIE enabled"
elif [[ "${app_env}" == "production" ]]; then
  warn "SESSION_SECURE_COOKIE unset/false — set true behind HTTPS"
fi

# --- Artisan read-only probes ---
if php artisan migrate:status --no-interaction >/tmp/sellora-migrate-status.$$ 2>/dev/null; then
  pass "migrate:status readable (review for any pending rows before traffic)"
  # Show last few lines for operator context (no secrets).
  tail -n 12 /tmp/sellora-migrate-status.$$ | sed 's/^/  /' || true
  rm -f /tmp/sellora-migrate-status.$$
else
  fail "php artisan migrate:status failed"
  rm -f /tmp/sellora-migrate-status.$$
fi

if php artisan about --only=environment --no-interaction >/dev/null 2>&1 \
  || php artisan --version >/dev/null 2>&1; then
  pass "Artisan boots"
else
  fail "Artisan failed to boot (config/cache/autoload issue)"
fi

# Queue failed jobs count (read-only).
if failed_out="$(php artisan queue:failed --no-interaction 2>/dev/null || true)"; then
  if printf '%s' "${failed_out}" | grep -qiE 'No failed jobs|\[\]|^$'; then
    pass "queue:failed empty (or none listed)"
  else
    warn "Failed queue jobs present — inspect with: php artisan queue:failed"
  fi
fi

# --- HTTP health ---
sellora_health_check 0

# --- Scheduler (read-only: never edits crontab) ---
if php artisan schedule:list --no-interaction >/tmp/sellora-schedule-list.$$ 2>/dev/null; then
  scheduled_count="$(grep -cE '^\s*[0-9*/,-]+\s' /tmp/sellora-schedule-list.$$ || true)"
  pass "schedule:list readable (${scheduled_count} scheduled entr(y/ies))"
else
  fail "php artisan schedule:list failed"
fi
rm -f /tmp/sellora-schedule-list.$$

cron_entries="$(crontab -l 2>/dev/null | grep -v '^\s*#' | grep -c 'artisan schedule:run' || true)"
if [[ "${cron_entries}" == "1" ]]; then
  pass "crontab has one schedule:run entry for $(id -un)"
elif [[ "${cron_entries}" == "0" ]]; then
  warn "No schedule:run cron entry for $(id -un) — scheduled billing/credit jobs will not run (see DEPLOYMENT_RUNBOOK_V1.md §2.5A)"
else
  warn "${cron_entries} schedule:run cron entries for $(id -un) — keep exactly one"
fi

if systemctl is-active --quiet sellora-queue.service 2>/dev/null; then
  pass "systemd sellora-queue.service is active"
elif systemctl list-units --type=service --all 2>/dev/null | grep -qi sellora-queue; then
  warn "sellora-queue.service exists but is not active"
else
  warn "sellora-queue.service not detected — ensure a supervised queue:work redis process is running"
fi

if [[ -n "${SELLORA_PHP_FPM_SERVICE}" ]]; then
  if systemctl is-active --quiet "${SELLORA_PHP_FPM_SERVICE}" 2>/dev/null; then
    pass "PHP-FPM ${SELLORA_PHP_FPM_SERVICE} active"
  else
    warn "Configured PHP-FPM service not active: ${SELLORA_PHP_FPM_SERVICE}"
  fi
else
  sellora_log "INFO SELLORA_PHP_FPM_SERVICE unset — FPM reload not managed by deploy"
fi

sellora_log "=== Smoke complete (failures=${failures} warnings=${warnings}) ==="
if [[ "${failures}" -gt 0 ]]; then
  sellora_die "Post-deploy smoke reported ${failures} failure(s)."
fi
sellora_log "Post-deploy smoke passed."
