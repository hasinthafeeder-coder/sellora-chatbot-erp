#!/usr/bin/env bash
# Sellora production deployment for Virtualmin VPS.
# Run as the sellora Linux user from the application host.
#
# Usage:
#   ./scripts/deploy/deploy.sh --dry-run
#   ./scripts/deploy/deploy.sh
#   ./scripts/deploy/deploy.sh --ref abcdef123
#   ./scripts/deploy/deploy.sh --conf /home/sellora/deploy/deploy.conf
#   ./scripts/deploy/deploy.sh --skip-migrate
#
# Safety:
# - Never overwrites .env
# - Never deletes storage uploads
# - Never runs git reset --hard on a dirty tree
# - Never runs composer update
# - Backs up application code (git archive) before any Git/composer/asset mutation
# - Backs up PostgreSQL before migrate (unless --skip-migrate)
# - Fails on any command error; concurrency locked via flock

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib.sh
source "${SCRIPT_DIR}/lib.sh"

DRY_RUN=0
SKIP_MIGRATE=0
SKIP_BACKUP=0
TARGET_REF=""
CONF_PATH=""
MAINTENANCE=0
ASSETS_ARCHIVE=""

usage() {
  cat <<'EOF'
Sellora production deploy

Options:
  --dry-run              Print actions without mutating Git, vendor, DB, caches, or backups
  --ref <sha|tag>        Deploy this commit/ref (must be on the allowed branch ancestry)
  --conf <path>          Path to deploy.conf
  --skip-migrate         Skip DB backup + php artisan migrate --force
  --skip-backup          Skip DB backup (refused when migrations run)
  --maintenance          Put app in maintenance mode during migrate/cache steps
  --assets-archive <tg>  Extract this .tar.gz into public/build after checkout (CI)
  -h, --help             Show help
EOF
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --dry-run) DRY_RUN=1; shift ;;
    --ref) TARGET_REF="${2:-}"; shift 2 ;;
    --conf) CONF_PATH="${2:-}"; shift 2 ;;
    --skip-migrate) SKIP_MIGRATE=1; shift ;;
    --skip-backup) SKIP_BACKUP=1; shift ;;
    --maintenance) MAINTENANCE=1; shift ;;
    --assets-archive) ASSETS_ARCHIVE="${2:-}"; shift 2 ;;
    -h|--help) usage; exit 0 ;;
    *) sellora_die "Unknown argument: $1" ;;
  esac
done

if [[ "${SKIP_BACKUP}" -eq 1 && "${SKIP_MIGRATE}" -eq 0 && "${DRY_RUN}" -eq 0 ]]; then
  sellora_die "--skip-backup with migrations is refused. Use --skip-migrate or keep backups enabled."
fi

sellora_load_conf "${CONF_PATH}"
sellora_assert_deploy_identity
sellora_require_cmd php
sellora_require_cmd composer
sellora_require_cmd git

if [[ "${DRY_RUN}" -eq 0 ]]; then
  if [[ ! -f "${SELLORA_DEPLOY_READY_FLAG}" ]]; then
    sellora_die "Missing ready flag ${SELLORA_DEPLOY_READY_FLAG}. Create it after completing one-time VPS setup (see docs/DEPLOYMENT_RUNBOOK_V1.md)."
  fi
  sellora_acquire_lock
fi

cd "${SELLORA_APP_PATH}"

sellora_log "=== Sellora deploy starting ==="
sellora_log "dry_run=${DRY_RUN} branch=${SELLORA_DEPLOY_BRANCH} ref=${TARGET_REF:-HEAD-of-branch}"
sellora_log "app_path=${SELLORA_APP_PATH} user=$(id -un)"

sellora_git_assert_clean_for_deploy

PREVIOUS_COMMIT="$(git rev-parse HEAD)"
sellora_log "Current commit: ${PREVIOUS_COMMIT}"

# --- Application-code backup (must run before any deploy mutation) ---
sellora_backup_application "${DRY_RUN}"

# --- Fetch & checkout ---
if [[ "${DRY_RUN}" -eq 1 ]]; then
  sellora_log "DRY-RUN: would git fetch ${SELLORA_GIT_REMOTE} and checkout ${TARGET_REF:-${SELLORA_DEPLOY_BRANCH}}"
else
  sellora_log "Fetching ${SELLORA_GIT_REMOTE}"
  git fetch --prune "${SELLORA_GIT_REMOTE}"

  local_branch="${SELLORA_DEPLOY_BRANCH}"
  remote_ref="${SELLORA_GIT_REMOTE}/${SELLORA_DEPLOY_BRANCH}"

  if ! git rev-parse --verify "${remote_ref}" >/dev/null 2>&1; then
    sellora_die "Remote branch not found: ${remote_ref}"
  fi

  if [[ -n "${TARGET_REF}" ]]; then
    # Ensure requested ref exists and is contained in the production branch history.
    if ! git rev-parse --verify "${TARGET_REF}^{commit}" >/dev/null 2>&1; then
      sellora_die "Unknown ref: ${TARGET_REF}"
    fi
    target_commit="$(git rev-parse "${TARGET_REF}^{commit}")"
    if ! git merge-base --is-ancestor "${target_commit}" "${remote_ref}"; then
      # Also allow deploying the tip itself when TARGET_REF equals remote tip.
      if [[ "$(git rev-parse "${remote_ref}^{commit}")" != "${target_commit}" ]]; then
        sellora_die "Ref ${TARGET_REF} is not an ancestor of ${remote_ref}. Refusing deploy off production branch."
      fi
    fi
    sellora_log "Checking out commit ${target_commit}"
    git checkout --detach "${target_commit}"
  else
    sellora_log "Checking out branch ${local_branch} @ ${remote_ref}"
    # Prefer updating the local branch without hard reset.
    if git show-ref --verify --quiet "refs/heads/${local_branch}"; then
      git checkout "${local_branch}"
      git merge --ff-only "${remote_ref}"
    else
      git checkout -B "${local_branch}" "${remote_ref}"
    fi
  fi
fi

DEPLOYED_COMMIT="$(git rev-parse HEAD)"
sellora_log "Target commit: ${DEPLOYED_COMMIT}"

# --- Composer (never composer update) ---
if [[ "${DRY_RUN}" -eq 1 ]]; then
  sellora_log "DRY-RUN: would composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction"
else
  sellora_log "Installing production Composer dependencies (no-dev)"
  composer install \
    --no-dev \
    --prefer-dist \
    --optimize-autoloader \
    --no-interaction \
    --no-ansi
fi

# --- Frontend assets ---
if [[ -n "${ASSETS_ARCHIVE}" ]]; then
  if [[ "${DRY_RUN}" -eq 1 ]]; then
    sellora_log "DRY-RUN: would extract assets archive ${ASSETS_ARCHIVE} into public/build"
  else
    [[ -f "${ASSETS_ARCHIVE}" ]] || sellora_die "Assets archive not found: ${ASSETS_ARCHIVE}"
    sellora_log "Extracting CI assets archive into public/build"
    mkdir -p public/build
    # Archive is expected to contain the `build/` directory entries or files for public/build.
    tmp_assets="$(mktemp -d "${SELLORA_APP_PATH}/storage/app/deploy/assets.XXXXXX")"
    tar -xzf "${ASSETS_ARCHIVE}" -C "${tmp_assets}"
    if [[ -f "${tmp_assets}/build/manifest.json" ]]; then
      rm -rf public/build
      mkdir -p public
      mv "${tmp_assets}/build" public/build
    elif [[ -f "${tmp_assets}/manifest.json" ]]; then
      rm -rf public/build
      mkdir -p public/build
      # Copy contents only; do not delete unrelated public files.
      shopt -s dotglob nullglob
      mv "${tmp_assets}"/* public/build/
      shopt -u dotglob nullglob
    else
      rm -rf "${tmp_assets}"
      sellora_die "Assets archive missing manifest.json (expected build/manifest.json or manifest.json at archive root)"
    fi
    rm -rf "${tmp_assets}"
    # Remove the uploaded archive from /tmp if path is outside the app.
    case "${ASSETS_ARCHIVE}" in
      /tmp/sellora-build*.tgz) rm -f "${ASSETS_ARCHIVE}" ;;
    esac
  fi
fi

if [[ -f "public/build/manifest.json" ]]; then
  sellora_log "Vite manifest present at public/build/manifest.json"
elif sellora_is_truthy "${SELLORA_BUILD_ASSETS_ON_SERVER}"; then
  if [[ "${DRY_RUN}" -eq 1 ]]; then
    sellora_log "DRY-RUN: would npm ci && npm run build"
  else
    sellora_require_cmd npm
    sellora_log "Building frontend assets on server"
    npm ci
    npm run build
  fi
else
  sellora_die "Missing public/build/manifest.json. Pass --assets-archive, sync CI-built assets, or set SELLORA_BUILD_ASSETS_ON_SERVER=1."
fi

# --- Permissions / storage link (never wipe storage) ---
sellora_ensure_permissions "${DRY_RUN}"

if [[ "${DRY_RUN}" -eq 0 ]]; then
  if [[ ! -L public/storage && ! -e public/storage ]]; then
    php artisan storage:link --no-interaction
  else
    sellora_log "public/storage already present — leaving uploads untouched"
  fi
else
  sellora_log "DRY-RUN: would ensure storage:link if missing"
fi

maintenance_started=0
cleanup() {
  if [[ "${maintenance_started}" -eq 1 && "${DRY_RUN}" -eq 0 ]]; then
    php artisan up || sellora_warn "Failed to leave maintenance mode — run: php artisan up"
  fi
}
trap cleanup EXIT

if [[ "${MAINTENANCE}" -eq 1 && "${DRY_RUN}" -eq 0 ]]; then
  php artisan down --retry=60 --no-interaction || true
  maintenance_started=1
elif [[ "${MAINTENANCE}" -eq 1 ]]; then
  sellora_log "DRY-RUN: would php artisan down"
fi

# --- Database backup + migrate ---
if [[ "${SKIP_MIGRATE}" -eq 1 ]]; then
  sellora_log "Skipping migrations (--skip-migrate)"
else
  if [[ "${SKIP_BACKUP}" -eq 0 ]]; then
    sellora_backup_postgres "${DRY_RUN}"
  fi

  if [[ "${DRY_RUN}" -eq 1 ]]; then
    sellora_log "DRY-RUN: would php artisan migrate --force --no-interaction"
  else
    sellora_log "Running production migrations (php artisan migrate --force)"
    php artisan migrate --force --no-interaction
  fi
fi

# --- Caches ---
if [[ "${DRY_RUN}" -eq 1 ]]; then
  sellora_log "DRY-RUN: would refresh config/route/view/event caches"
else
  sellora_log "Refreshing Laravel caches"
  php artisan optimize:clear --no-interaction
  php artisan config:cache --no-interaction
  php artisan route:cache --no-interaction
  php artisan view:cache --no-interaction
  if php artisan list --raw 2>/dev/null | grep -q '^event:cache'; then
    php artisan event:cache --no-interaction
  fi
fi

# --- Queue workers (graceful) ---
if [[ "${DRY_RUN}" -eq 1 ]]; then
  sellora_log "DRY-RUN: would php artisan queue:restart"
else
  sellora_log "Signalling queue workers to restart after current job"
  php artisan queue:restart --no-interaction
fi

# --- PHP-FPM reload (optional, only if configured) ---
if [[ -n "${SELLORA_PHP_FPM_SERVICE}" ]]; then
  if [[ "${DRY_RUN}" -eq 1 ]]; then
    sellora_log "DRY-RUN: would systemctl reload ${SELLORA_PHP_FPM_SERVICE}"
  else
    if systemctl is-active --quiet "${SELLORA_PHP_FPM_SERVICE}"; then
      sellora_log "Reloading PHP-FPM service: ${SELLORA_PHP_FPM_SERVICE}"
      # Prefer non-root sudo rule limited to this unit; fail clearly if unavailable.
      if sudo -n systemctl reload "${SELLORA_PHP_FPM_SERVICE}"; then
        sellora_log "PHP-FPM reloaded"
      else
        sellora_die "Could not reload ${SELLORA_PHP_FPM_SERVICE}. Configure passwordless sudo for that unit only, or clear SELLORA_PHP_FPM_SERVICE."
      fi
    else
      sellora_die "Configured PHP-FPM service is not active: ${SELLORA_PHP_FPM_SERVICE}"
    fi
  fi
else
  sellora_log "PHP-FPM reload skipped (SELLORA_PHP_FPM_SERVICE unset)"
fi

# --- Health checks ---
sellora_health_check "${DRY_RUN}"

if [[ "${DRY_RUN}" -eq 0 ]]; then
  sellora_record_revision "success" "${DEPLOYED_COMMIT}" "from=${PREVIOUS_COMMIT}"
  sellora_log "=== Deploy succeeded ==="
  sellora_log "Deployed commit: ${DEPLOYED_COMMIT}"
  sellora_log "Previous commit: ${PREVIOUS_COMMIT}"
  sellora_log "Recorded at: ${SELLORA_APP_PATH}/storage/app/deploy/REVISION"
else
  sellora_log "=== DRY-RUN complete (no changes applied) ==="
  sellora_log "Would deploy commit: ${DEPLOYED_COMMIT}"
fi
