#!/usr/bin/env bash
# Shared helpers for Sellora production deploy scripts.
# shellcheck disable=SC2034

set -euo pipefail

sellora_log() {
  printf '[sellora-deploy] %s\n' "$*"
}

sellora_warn() {
  printf '[sellora-deploy] WARNING: %s\n' "$*" >&2
}

sellora_die() {
  printf '[sellora-deploy] ERROR: %s\n' "$*" >&2
  exit 1
}

sellora_require_cmd() {
  local cmd="$1"
  command -v "$cmd" >/dev/null 2>&1 || sellora_die "Required command not found: ${cmd}"
}

sellora_is_truthy() {
  case "${1:-}" in
    1|true|TRUE|yes|YES|on|ON) return 0 ;;
    *) return 1 ;;
  esac
}

sellora_default_conf_candidates() {
  cat <<'EOF'
/home/sellora/deploy/deploy.conf
EOF
  if [[ -n "${SELLORA_APP_PATH:-}" ]]; then
    printf '%s\n' "${SELLORA_APP_PATH}/scripts/deploy/deploy.conf"
  fi
  printf '%s\n' "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/deploy.conf"
}

sellora_load_conf() {
  local conf_path="${1:-}"
  if [[ -z "${conf_path}" ]]; then
    local candidate
    while IFS= read -r candidate; do
      if [[ -f "${candidate}" ]]; then
        conf_path="${candidate}"
        break
      fi
    done < <(sellora_default_conf_candidates)
  fi

  # Safe defaults matching documented Virtualmin layout.
  SELLORA_APP_PATH="${SELLORA_APP_PATH:-/home/sellora/app}"
  SELLORA_DEPLOY_USER="${SELLORA_DEPLOY_USER:-sellora}"
  SELLORA_DEPLOY_BRANCH="${SELLORA_DEPLOY_BRANCH:-main}"
  SELLORA_GIT_REMOTE="${SELLORA_GIT_REMOTE:-origin}"
  SELLORA_DB_BACKUP_DIR="${SELLORA_DB_BACKUP_DIR:-/home/sellora/backups/postgresql}"
  SELLORA_DB_BACKUP_KEEP="${SELLORA_DB_BACKUP_KEEP:-10}"
  SELLORA_HEALTH_PATH="${SELLORA_HEALTH_PATH:-/up}"
  SELLORA_API_HEALTH_PATH="${SELLORA_API_HEALTH_PATH:-/api/health}"
  SELLORA_HEALTH_URL="${SELLORA_HEALTH_URL:-}"
  SELLORA_API_HEALTH_URL="${SELLORA_API_HEALTH_URL:-}"
  SELLORA_BUILD_ASSETS_ON_SERVER="${SELLORA_BUILD_ASSETS_ON_SERVER:-0}"
  SELLORA_PHP_FPM_SERVICE="${SELLORA_PHP_FPM_SERVICE:-}"
  SELLORA_DEPLOY_READY_FLAG="${SELLORA_DEPLOY_READY_FLAG:-/home/sellora/deploy/READY}"

  if [[ -n "${conf_path}" && -f "${conf_path}" ]]; then
    # shellcheck disable=SC1090
    source "${conf_path}"
    sellora_log "Loaded deploy config: ${conf_path}"
  else
    sellora_warn "No deploy.conf found; using built-in defaults for /home/sellora/app"
  fi

  export SELLORA_APP_PATH SELLORA_DEPLOY_USER SELLORA_DEPLOY_BRANCH SELLORA_GIT_REMOTE
  export SELLORA_DB_BACKUP_DIR SELLORA_DB_BACKUP_KEEP
  export SELLORA_HEALTH_PATH SELLORA_API_HEALTH_PATH SELLORA_HEALTH_URL SELLORA_API_HEALTH_URL
  export SELLORA_BUILD_ASSETS_ON_SERVER SELLORA_PHP_FPM_SERVICE SELLORA_DEPLOY_READY_FLAG
}

sellora_assert_deploy_identity() {
  local expected_user="${SELLORA_DEPLOY_USER}"
  local actual_user
  actual_user="$(id -un)"

  if [[ "${actual_user}" == "root" ]]; then
    sellora_die "Refusing to deploy as root. Run as ${expected_user}."
  fi

  if [[ "${actual_user}" != "${expected_user}" ]]; then
    sellora_die "Refusing to deploy as '${actual_user}'. Expected user '${expected_user}'."
  fi

  if [[ ! -d "${SELLORA_APP_PATH}" ]]; then
    sellora_die "Application path does not exist: ${SELLORA_APP_PATH}"
  fi

  if [[ ! -f "${SELLORA_APP_PATH}/artisan" ]]; then
    sellora_die "Not a Laravel app root (missing artisan): ${SELLORA_APP_PATH}"
  fi

  if [[ ! -f "${SELLORA_APP_PATH}/.env" ]]; then
    sellora_die "Missing production .env at ${SELLORA_APP_PATH}/.env — aborting (will not create or overwrite)."
  fi
}

# Read KEY=value from .env without printing secrets.
sellora_env_get() {
  local key="$1"
  local env_file="${SELLORA_APP_PATH}/.env"
  local line value

  line="$(grep -E "^${key}=" "${env_file}" | tail -n 1 || true)"
  if [[ -z "${line}" ]]; then
    printf ''
    return 0
  fi

  value="${line#*=}"
  value="${value%$'\r'}"
  if [[ "${value}" =~ ^\".*\"$ ]]; then
    value="${value:1:-1}"
  elif [[ "${value}" =~ ^\'.*\'$ ]]; then
    value="${value:1:-1}"
  fi
  printf '%s' "${value}"
}

sellora_acquire_lock() {
  local lock_file="${SELLORA_APP_PATH}/storage/app/deploy/deploy.lock"
  mkdir -p "$(dirname "${lock_file}")"
  exec 9>"${lock_file}"
  if ! flock -n 9; then
    sellora_die "Another deployment holds ${lock_file}. Aborting to prevent concurrent deploys."
  fi
  sellora_log "Acquired deploy lock: ${lock_file}"
}

sellora_git_assert_clean_for_deploy() {
  local app_path="${SELLORA_APP_PATH}"
  if [[ ! -d "${app_path}/.git" ]]; then
    sellora_die "VPS app path is not a Git working tree: ${app_path}. Initialize Git on the VPS before automated deploy (see runbook)."
  fi

  # Never mutate a dirty tree with hard reset.
  if [[ -n "$(git -C "${app_path}" status --porcelain)" ]]; then
    sellora_die "Production working tree is dirty. Resolve or stash changes manually before deploying. Refusing destructive git reset."
  fi
}

sellora_record_revision() {
  local status="$1"
  local commit="$2"
  local note="${3:-}"
  local dir="${SELLORA_APP_PATH}/storage/app/deploy"
  local stamp
  stamp="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

  mkdir -p "${dir}"
  umask 077
  {
    printf 'status=%s\n' "${status}"
    printf 'commit=%s\n' "${commit}"
    printf 'branch=%s\n' "${SELLORA_DEPLOY_BRANCH}"
    printf 'deployed_at_utc=%s\n' "${stamp}"
    printf 'deploy_user=%s\n' "$(id -un)"
    printf 'hostname=%s\n' "$(hostname -f 2>/dev/null || hostname)"
    if [[ -n "${note}" ]]; then
      printf 'note=%s\n' "${note}"
    fi
  } >"${dir}/REVISION"

  printf '%s\t%s\t%s\t%s\n' "${stamp}" "${status}" "${commit}" "${note}" >>"${dir}/deployments.log"
  chmod 600 "${dir}/REVISION" "${dir}/deployments.log" 2>/dev/null || true
}

sellora_backup_postgres() {
  local dry_run="${1:-0}"
  sellora_require_cmd pg_dump

  local db_connection db_host db_port db_database db_username db_password
  db_connection="$(sellora_env_get DB_CONNECTION)"
  db_host="$(sellora_env_get DB_HOST)"
  db_port="$(sellora_env_get DB_PORT)"
  db_database="$(sellora_env_get DB_DATABASE)"
  db_username="$(sellora_env_get DB_USERNAME)"
  db_password="$(sellora_env_get DB_PASSWORD)"

  if [[ "${db_connection}" != "pgsql" ]]; then
    sellora_die "Expected DB_CONNECTION=pgsql for production backup; found '${db_connection}'."
  fi
  [[ -n "${db_database}" ]] || sellora_die "DB_DATABASE missing from .env"
  [[ -n "${db_username}" ]] || sellora_die "DB_USERNAME missing from .env"

  local stamp outfile
  stamp="$(date -u +%Y%m%dT%H%M%SZ)"
  outfile="${SELLORA_DB_BACKUP_DIR}/${db_database}-${stamp}.dump"

  if sellora_is_truthy "${dry_run}"; then
    sellora_log "DRY-RUN: would pg_dump database='${db_database}' host='${db_host:-127.0.0.1}' -> ${outfile}"
    return 0
  fi

  mkdir -p "${SELLORA_DB_BACKUP_DIR}"
  chmod 700 "${SELLORA_DB_BACKUP_DIR}"

  sellora_log "Backing up PostgreSQL database '${db_database}' (custom format, credentials not logged)"
  PGPASSWORD="${db_password}" pg_dump \
    --host="${db_host:-127.0.0.1}" \
    --port="${db_port:-5432}" \
    --username="${db_username}" \
    --dbname="${db_database}" \
    --format=custom \
    --file="${outfile}" \
    --no-owner \
    --no-acl

  unset PGPASSWORD
  chmod 600 "${outfile}"
  sellora_log "Database backup written: ${outfile}"

  # Prune old backups (keep newest N).
  local keep="${SELLORA_DB_BACKUP_KEEP}"
  if [[ "${keep}" =~ ^[0-9]+$ ]] && [[ "${keep}" -gt 0 ]]; then
    mapfile -t old_files < <(ls -1t "${SELLORA_DB_BACKUP_DIR}"/*.dump 2>/dev/null || true)
    if [[ "${#old_files[@]}" -gt "${keep}" ]]; then
      local i
      for ((i = keep; i < ${#old_files[@]}; i++)); do
        rm -f "${old_files[$i]}"
        sellora_log "Pruned old backup: ${old_files[$i]}"
      done
    fi
  fi
}

sellora_ensure_permissions() {
  local dry_run="${1:-0}"
  local app_path="${SELLORA_APP_PATH}"

  if sellora_is_truthy "${dry_run}"; then
    sellora_log "DRY-RUN: would ensure writable storage and bootstrap/cache under ${app_path}"
    return 0
  fi

  mkdir -p \
    "${app_path}/storage/app/public" \
    "${app_path}/storage/app/deploy" \
    "${app_path}/storage/framework/cache" \
    "${app_path}/storage/framework/sessions" \
    "${app_path}/storage/framework/views" \
    "${app_path}/storage/logs" \
    "${app_path}/bootstrap/cache"

  chmod -R ug+rwX "${app_path}/storage" "${app_path}/bootstrap/cache"
}

sellora_health_check() {
  local dry_run="${1:-0}"
  local app_url health_url api_health_url

  app_url="$(sellora_env_get APP_URL)"
  app_url="${app_url%/}"

  health_url="${SELLORA_HEALTH_URL}"
  api_health_url="${SELLORA_API_HEALTH_URL}"

  if [[ -z "${health_url}" && -n "${app_url}" ]]; then
    health_url="${app_url}${SELLORA_HEALTH_PATH}"
  fi
  if [[ -z "${api_health_url}" && -n "${app_url}" ]]; then
    api_health_url="${app_url}${SELLORA_API_HEALTH_PATH}"
  fi

  if sellora_is_truthy "${dry_run}"; then
    sellora_log "DRY-RUN: would GET ${health_url:-'(unset)'} and ${api_health_url:-'(unset)'}"
    return 0
  fi

  sellora_require_cmd curl

  if [[ -z "${health_url}" ]]; then
    sellora_warn "APP_URL / SELLORA_HEALTH_URL unset; skipping HTTP health checks"
    return 0
  fi

  local code
  code="$(curl -fsS -o /tmp/sellora-health-body.$$ -w '%{http_code}' --max-time 20 "${health_url}" || true)"
  if [[ "${code}" != "200" ]]; then
    rm -f /tmp/sellora-health-body.$$
    sellora_die "Health check failed for ${health_url} (HTTP ${code:-000})"
  fi
  rm -f /tmp/sellora-health-body.$$
  sellora_log "Health OK: ${health_url}"

  if [[ -n "${api_health_url}" ]]; then
    code="$(curl -fsS -o /tmp/sellora-api-health-body.$$ -w '%{http_code}' --max-time 20 "${api_health_url}" || true)"
    if [[ "${code}" != "200" ]]; then
      rm -f /tmp/sellora-api-health-body.$$
      sellora_die "API health check failed for ${api_health_url} (HTTP ${code:-000})"
    fi
    rm -f /tmp/sellora-api-health-body.$$
    sellora_log "API health OK: ${api_health_url}"
  fi
}
