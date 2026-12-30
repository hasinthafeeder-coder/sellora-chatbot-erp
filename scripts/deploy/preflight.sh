#!/usr/bin/env bash
# Sellora production deploy preflight / dry inspection.
# Does not mutate the application, database, or Git working tree.
#
# Usage (on VPS as sellora):
#   ./scripts/deploy/preflight.sh
#   ./scripts/deploy/preflight.sh --conf /home/sellora/deploy/deploy.conf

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
      sed -n '1,12p' "$0"
      exit 0
      ;;
    *)
      sellora_die "Unknown argument: $1"
      ;;
  esac
done

sellora_load_conf "${CONF_PATH}"
sellora_assert_deploy_identity

sellora_log "=== Sellora deploy preflight ==="
sellora_log "User: $(id -un)  Host: $(hostname -f 2>/dev/null || hostname)"
sellora_log "App path: ${SELLORA_APP_PATH}"
sellora_log "Deploy branch: ${SELLORA_DEPLOY_BRANCH}"

failures=0

check() {
  local label="$1"
  shift
  if "$@"; then
    sellora_log "OK  ${label}"
  else
    sellora_warn "FAIL ${label}"
    failures=$((failures + 1))
  fi
}

check "php present" command -v php >/dev/null
check "composer present" command -v composer >/dev/null
check "git present" command -v git >/dev/null
check "curl present" command -v curl >/dev/null
check "tar present" command -v tar >/dev/null
check "gzip present" command -v gzip >/dev/null
check "pg_dump present" command -v pg_dump >/dev/null
check "flock present" command -v flock >/dev/null

php_version="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
if [[ "${php_version}" == "8.3" || "${php_version}" == "8.4" ]]; then
  sellora_log "OK  PHP version ${php_version}"
else
  sellora_warn "FAIL PHP version ${php_version} (expected 8.3+)"
  failures=$((failures + 1))
fi

# Capture modules once to avoid pipefail/SIGPIPE false failures.
php_modules="$(php -m)"

for ext in pdo_pgsql pgsql mbstring openssl tokenizer xml ctype fileinfo; do
  if grep -qi "^${ext}$" <<< "${php_modules}"; then
    sellora_log "OK  PHP extension ${ext}"
  else
    sellora_warn "FAIL PHP extension missing: ${ext}"
    failures=$((failures + 1))
  fi
done

for ext in redis intl bcmath pcntl; do
  if grep -qi "^${ext}$" <<< "${php_modules}"; then
    sellora_log "OK  PHP extension ${ext} (optional/recommended)"
  else
    sellora_log "INFO Optional PHP extension not loaded: ${ext}"
  fi
done

if [[ -d "${SELLORA_APP_PATH}/.git" ]]; then
  sellora_log "OK  Git working tree present"
  if [[ -n "$(git -C "${SELLORA_APP_PATH}" status --porcelain)" ]]; then
    sellora_warn "FAIL Working tree is dirty (deploy will refuse)"
    git -C "${SELLORA_APP_PATH}" status --short | head -n 40
    failures=$((failures + 1))
  else
    sellora_log "OK  Working tree clean"
  fi

  current="$(git -C "${SELLORA_APP_PATH}" rev-parse --abbrev-ref HEAD 2>/dev/null || true)"
  head_sha="$(git -C "${SELLORA_APP_PATH}" rev-parse --short HEAD 2>/dev/null || true)"
  sellora_log "INFO current branch=${current} commit=${head_sha}"

  if git -C "${SELLORA_APP_PATH}" remote get-url "${SELLORA_GIT_REMOTE}" >/dev/null 2>&1; then
    remote_url="$(git -C "${SELLORA_APP_PATH}" remote get-url "${SELLORA_GIT_REMOTE}")"
    # Redact credentials if present in URL.
    redacted="$(printf '%s' "${remote_url}" | sed -E 's#://[^/@]+@#://***@#')"
    sellora_log "OK  Git remote ${SELLORA_GIT_REMOTE}=${redacted}"
  else
    sellora_warn "FAIL Git remote '${SELLORA_GIT_REMOTE}' not configured"
    failures=$((failures + 1))
  fi
else
  sellora_warn "FAIL Not a Git working tree at ${SELLORA_APP_PATH}"
  failures=$((failures + 1))
fi

if [[ -f "${SELLORA_APP_PATH}/.env" ]]; then
  sellora_log "OK  .env present (contents not printed)"
  app_env="$(sellora_env_get APP_ENV)"
  app_debug="$(sellora_env_get APP_DEBUG)"
  app_url="$(sellora_env_get APP_URL)"
  queue_conn="$(sellora_env_get QUEUE_CONNECTION)"
  cache_store="$(sellora_env_get CACHE_STORE)"
  db_conn="$(sellora_env_get DB_CONNECTION)"
  sellora_log "INFO APP_ENV=${app_env} APP_DEBUG=${app_debug} DB_CONNECTION=${db_conn}"
  sellora_log "INFO QUEUE_CONNECTION=${queue_conn} CACHE_STORE=${cache_store}"
  sellora_log "INFO APP_URL=${app_url}"

  if [[ "${app_env}" != "production" ]]; then
    sellora_warn "APP_ENV is '${app_env}' (expected production on VPS)"
  fi
  if [[ "${app_debug}" == "true" || "${app_debug}" == "1" ]]; then
    sellora_warn "APP_DEBUG is enabled — disable in production"
  fi

  # SaaS / Task-32 safety flags (values only; never print secrets).
  # Aligns with docs/SELLORA_SAAS_PRODUCTION_FOUNDATIONS_V1.md §3–§4.
  ai_enforce="$(sellora_env_get SELLORA_AI_ELIGIBILITY_ENFORCEMENT)"
  outbound="$(sellora_env_get SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED)"
  chat_limit="$(sellora_env_get AI_CHAT_RATE_LIMIT_PER_MINUTE)"
  session_secure="$(sellora_env_get SESSION_SECURE_COOKIE)"
  sellora_log "INFO SELLORA_AI_ELIGIBILITY_ENFORCEMENT=${ai_enforce:-'(unset/default false)'}"
  sellora_log "INFO SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED=${outbound:-'(unset/default false)'}"
  sellora_log "INFO AI_CHAT_RATE_LIMIT_PER_MINUTE=${chat_limit:-'(unset/default 20)'}"
  sellora_log "INFO SESSION_SECURE_COOKIE=${session_secure:-'(unset)'}"

  case "${outbound:-false}" in
    1|true|TRUE|yes|YES|on|ON)
      sellora_warn "SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED is enabled — keep false until separately authorized"
      ;;
    *)
      sellora_log "OK  Order lifecycle outbound kill-switch is off"
      ;;
  esac

  case "${ai_enforce:-false}" in
    1|true|TRUE|yes|YES|on|ON)
      sellora_log "OK  AI eligibility enforcement on (confirm billing plans assigned)"
      ;;
    *)
      sellora_log "INFO AI eligibility enforcement off — enable after Super Admin assigns plans"
      ;;
  esac

  # Credit limits (on by default). The running release may be older than the price command.
  credit_metering="$(sellora_env_get SELLORA_CREDIT_METERING_ENABLED)"
  credit_enforce="$(sellora_env_get SELLORA_CREDIT_METERING_ENFORCEMENT)"
  sellora_log "INFO SELLORA_CREDIT_METERING_ENABLED=${credit_metering:-'(unset/default true)'}"
  sellora_log "INFO SELLORA_CREDIT_METERING_ENFORCEMENT=${credit_enforce:-'(unset/default true)'}"
  if [[ -f "${SELLORA_APP_PATH}/app/Console/Commands/SyncAiPricesCommand.php" ]]; then
    if (cd "${SELLORA_APP_PATH}" && php artisan sellora:sync-ai-prices --check --no-interaction >/dev/null 2>&1); then
      sellora_log "OK  AI prices loaded (or credit limits off)"
    else
      sellora_warn "AI prices are missing — AI is paused for every tenant until: php artisan sellora:sync-ai-prices --usd-lkr=<rate>"
    fi
  else
    sellora_log "INFO After this deploy run: php artisan sellora:sync-ai-prices --usd-lkr=<rate> (AI stays paused until then)"
  fi

  if [[ "${queue_conn}" != "redis" ]]; then
    sellora_warn "QUEUE_CONNECTION is '${queue_conn}' (production expects redis + supervised worker)"
  fi
  if [[ "${cache_store}" != "redis" ]]; then
    sellora_warn "CACHE_STORE is '${cache_store}' (production expects redis for AI eligibility locks)"
  fi
else
  sellora_warn "FAIL .env missing"
  failures=$((failures + 1))
fi

if [[ -L "${SELLORA_APP_PATH}/public/storage" || -d "${SELLORA_APP_PATH}/public/storage" ]]; then
  sellora_log "OK  public/storage link or directory present"
else
  sellora_warn "public/storage missing (deploy will run storage:link)"
fi

if [[ -f "${SELLORA_APP_PATH}/public/build/manifest.json" ]]; then
  sellora_log "OK  Vite build manifest present"
else
  sellora_warn "public/build/manifest.json missing (CI must sync assets or enable server build)"
fi

docroot_hint="${SELLORA_APP_PATH}/public"
sellora_log "INFO Expected Virtualmin document root: ${docroot_hint}"
if [[ -n "${SELLORA_PHP_FPM_SERVICE}" ]]; then
  if systemctl list-unit-files "${SELLORA_PHP_FPM_SERVICE}.service" >/dev/null 2>&1 \
    || systemctl status "${SELLORA_PHP_FPM_SERVICE}" >/dev/null 2>&1; then
    sellora_log "OK  PHP-FPM service configured: ${SELLORA_PHP_FPM_SERVICE}"
  else
    sellora_warn "Configured PHP-FPM service not found: ${SELLORA_PHP_FPM_SERVICE}"
  fi
else
  sellora_log "INFO SELLORA_PHP_FPM_SERVICE empty — deploy will not reload PHP-FPM"
fi

sellora_log "INFO Application-code backups: dir=${SELLORA_APP_BACKUP_DIR} keep=${SELLORA_APP_BACKUP_KEEP}"
sellora_log "INFO PostgreSQL backups: dir=${SELLORA_DB_BACKUP_DIR} keep=${SELLORA_DB_BACKUP_KEEP}"
if [[ -d "${SELLORA_APP_BACKUP_DIR}" ]]; then
  sellora_log "OK  Application-code backup directory present"
else
  sellora_log "INFO Application-code backup directory missing (deploy will create ${SELLORA_APP_BACKUP_DIR})"
fi
if [[ -d "${SELLORA_DB_BACKUP_DIR}" ]]; then
  sellora_log "OK  PostgreSQL backup directory present"
else
  sellora_log "INFO PostgreSQL backup directory missing (deploy will create ${SELLORA_DB_BACKUP_DIR} before migrate)"
fi

if [[ -f "${SELLORA_DEPLOY_READY_FLAG}" ]]; then
  sellora_log "OK  Ready flag present: ${SELLORA_DEPLOY_READY_FLAG}"
else
  sellora_warn "Ready flag missing: ${SELLORA_DEPLOY_READY_FLAG} (required before non-dry-run deploy)"
fi

if [[ -f "${SELLORA_APP_PATH}/storage/app/deploy/REVISION" ]]; then
  sellora_log "INFO Last recorded revision:"
  sed 's/^/  /' "${SELLORA_APP_PATH}/storage/app/deploy/REVISION"
fi

sellora_log "=== Preflight complete ==="
if [[ "${failures}" -gt 0 ]]; then
  sellora_die "Preflight reported ${failures} failure(s)."
fi
sellora_log "Preflight passed."
