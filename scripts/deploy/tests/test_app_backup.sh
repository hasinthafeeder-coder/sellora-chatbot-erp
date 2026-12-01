#!/usr/bin/env bash
# Automated tests for Sellora application-code backup helpers.
# Run from repo root or this directory:
#   bash scripts/deploy/tests/test_app_backup.sh
#
# Does not touch production paths, databases, or real deploy READY flags.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DEPLOY_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
# shellcheck source=../lib.sh
source "${DEPLOY_DIR}/lib.sh"

PASS=0
FAIL=0
WORK_ROOT="$(mktemp -d "${TMPDIR:-/tmp}/sellora-app-backup-tests.XXXXXX")"

cleanup() {
  rm -rf "${WORK_ROOT}"
}
trap cleanup EXIT

assert_eq() {
  local label="$1"
  local expected="$2"
  local actual="$3"
  if [[ "${expected}" == "${actual}" ]]; then
    sellora_log "PASS ${label}"
    PASS=$((PASS + 1))
  else
    sellora_warn "FAIL ${label}: expected='${expected}' actual='${actual}'"
    FAIL=$((FAIL + 1))
  fi
}

assert_true() {
  local label="$1"
  shift
  if "$@"; then
    sellora_log "PASS ${label}"
    PASS=$((PASS + 1))
  else
    sellora_warn "FAIL ${label}"
    FAIL=$((FAIL + 1))
  fi
}

assert_false() {
  local label="$1"
  shift
  if "$@"; then
    sellora_warn "FAIL ${label} (expected failure)"
    FAIL=$((FAIL + 1))
  else
    sellora_log "PASS ${label}"
    PASS=$((PASS + 1))
  fi
}

make_fake_app() {
  local app_path="$1"
  mkdir -p \
    "${app_path}/app" \
    "${app_path}/public/build/assets" \
    "${app_path}/storage/app/public" \
    "${app_path}/storage/logs" \
    "${app_path}/vendor/laravel/framework" \
    "${app_path}/node_modules/left-pad" \
    "${app_path}/bootstrap"

  printf '<?php\n' >"${app_path}/artisan"
  printf 'tracked\n' >"${app_path}/app/Example.php"
  printf 'manifest\n' >"${app_path}/public/build/manifest.json"
  printf 'asset\n' >"${app_path}/public/build/assets/app.js"
  printf 'SECRET=do-not-archive\n' >"${app_path}/.env"
  printf 'upload\n' >"${app_path}/storage/app/public/photo.jpg"
  printf 'log\n' >"${app_path}/storage/logs/laravel.log"
  printf 'vendor\n' >"${app_path}/vendor/laravel/framework/src.php"
  printf 'nm\n' >"${app_path}/node_modules/left-pad/index.js"
  # Tracked placeholder only (mirrors Laravel layout); runtime files stay untracked.
  printf "*\n!.gitignore\n" >"${app_path}/storage/app/public/.gitignore"
  printf "*\n!.gitignore\n" >"${app_path}/storage/logs/.gitignore"

  git -C "${app_path}" init -q
  git -C "${app_path}" config user.email "deploy-test@example.com"
  git -C "${app_path}" config user.name "Deploy Test"
  # Keep secrets / runtime out of the index (same intent as production .gitignore).
  cat >"${app_path}/.gitignore" <<'EOF'
.env
/vendor
/node_modules
/public/build
/storage/*.key
EOF
  git -C "${app_path}" add artisan app .gitignore storage/app/public/.gitignore storage/logs/.gitignore
  git -C "${app_path}" commit -qm "fixture"
}

run_backup_with_env() {
  local app_path="$1"
  local backup_dir="$2"
  local keep="$3"
  local dry_run="${4:-0}"
  SELLORA_APP_PATH="${app_path}" \
    SELLORA_APP_BACKUP_DIR="${backup_dir}" \
    SELLORA_APP_BACKUP_KEEP="${keep}" \
    sellora_backup_application "${dry_run}"
}

sellora_log "=== Application-code backup tests ==="
sellora_log "Work root: ${WORK_ROOT}"

# --- 1) Archive creation + exclusions + permissions ---
APP1="${WORK_ROOT}/app1"
BACKUP1="${WORK_ROOT}/backups1"
make_fake_app "${APP1}"
run_backup_with_env "${APP1}" "${BACKUP1}" 10 0

archives=("${BACKUP1}"/sellora-app-*.tar.gz)
assert_eq "creates exactly one archive" "1" "${#archives[@]}"
archive="${archives[0]}"
assert_true "archive filename is UTC-timestamped sellora-app-*.tar.gz" \
  bash -c '[[ "$1" =~ sellora-app-[0-9]{8}T[0-9]{6}Z-[0-9a-f]+\.tar\.gz$ ]]' _ "$(basename "${archive}")"

dir_mode="$(stat -c '%a' "${BACKUP1}" 2>/dev/null || stat -f '%OLp' "${BACKUP1}")"
file_mode="$(stat -c '%a' "${archive}" 2>/dev/null || stat -f '%OLp' "${archive}")"
assert_eq "backup directory mode 700" "700" "${dir_mode}"
assert_eq "archive mode 600" "600" "${file_mode}"

listing="$(tar -tzf "${archive}")"
assert_true "archive lists contents" bash -c '[[ -n "$1" ]]' _ "${listing}"
assert_true "includes tracked application file" \
  bash -c 'printf "%s\n" "$1" | grep -qx "app/Example.php"' _ "${listing}"
assert_true "includes deployed public/build assets" \
  bash -c 'printf "%s\n" "$1" | grep -q "public/build/manifest.json"' _ "${listing}"
assert_false "excludes .env" \
  bash -c 'printf "%s\n" "$1" | grep -E "(^|/)\.env$" >/dev/null' _ "${listing}"
assert_false "excludes .git" \
  bash -c 'printf "%s\n" "$1" | grep -E "(^|/)\.git/" >/dev/null' _ "${listing}"
assert_false "excludes vendor" \
  bash -c 'printf "%s\n" "$1" | grep -E "(^|/)vendor/" >/dev/null' _ "${listing}"
assert_false "excludes user uploads" \
  bash -c 'printf "%s\n" "$1" | grep -E "storage/app/public/photo\.jpg" >/dev/null' _ "${listing}"
assert_false "excludes runtime logs" \
  bash -c 'printf "%s\n" "$1" | grep -E "storage/logs/laravel\.log" >/dev/null' _ "${listing}"
assert_false "excludes node_modules" \
  bash -c 'printf "%s\n" "$1" | grep -E "(^|/)node_modules/" >/dev/null' _ "${listing}"

# --- 1b) Tracked .env.example is allowed; secret-bearing .env.* aborts publish ---
APP1B="${WORK_ROOT}/app1b"
BACKUP1B="${WORK_ROOT}/backups1b"
make_fake_app "${APP1B}"
printf "APP_NAME=Sellora\nAPP_KEY=\n" >"${APP1B}/.env.example"
git -C "${APP1B}" add .env.example
git -C "${APP1B}" commit -qm "track env example"
run_backup_with_env "${APP1B}" "${BACKUP1B}" 10 0
archives1b=("${BACKUP1B}"/sellora-app-*.tar.gz)
assert_eq "env.example backup creates exactly one archive" "1" "${#archives1b[@]}"
listing1b="$(tar -tzf "${archives1b[0]}")"
assert_true "archive includes tracked .env.example" \
  bash -c 'printf "%s\n" "$1" | grep -Eq "(^|/)\.env\.example$"' _ "${listing1b}"
assert_false "env.example backup still excludes .env" \
  bash -c 'printf "%s\n" "$1" | grep -E "(^|/)\.env$" >/dev/null' _ "${listing1b}"
assert_false "env.example backup still excludes .git" \
  bash -c 'printf "%s\n" "$1" | grep -E "(^|/)\.git/" >/dev/null' _ "${listing1b}"
assert_false "env.example backup still excludes vendor" \
  bash -c 'printf "%s\n" "$1" | grep -E "(^|/)vendor/" >/dev/null' _ "${listing1b}"
assert_false "env.example backup still excludes node_modules" \
  bash -c 'printf "%s\n" "$1" | grep -E "(^|/)node_modules/" >/dev/null' _ "${listing1b}"
assert_false "env.example backup still excludes user uploads" \
  bash -c 'printf "%s\n" "$1" | grep -E "storage/app/public/photo\.jpg" >/dev/null' _ "${listing1b}"
assert_false "env.example backup still excludes runtime logs" \
  bash -c 'printf "%s\n" "$1" | grep -E "storage/logs/laravel\.log" >/dev/null' _ "${listing1b}"

APP1C="${WORK_ROOT}/app1c"
BACKUP1C="${WORK_ROOT}/backups1c"
make_fake_app "${APP1C}"
mkdir -p "${BACKUP1C}"
chmod 700 "${BACKUP1C}"
seed1c="${BACKUP1C}/sellora-app-20200101T000000Z-cccccccccccc.tar.gz"
printf 'keep-existing-env-prod\n' >"${seed1c}"
chmod 600 "${seed1c}"
seed1c_hash="$(cksum "${seed1c}" | awk '{print $1" "$2}')"
printf "APP_KEY=secret-production-key\n" >"${APP1C}/.env.production"
git -C "${APP1C}" add .env.production
git -C "${APP1C}" commit -qm "track secret env production"
TMP_BEFORE1C="$(find "${TMPDIR:-/tmp}" -maxdepth 1 -type f -name 'sellora-app-backup.*' 2>/dev/null | wc -l | tr -d ' ')"
set +e
out1c="$(run_backup_with_env "${APP1C}" "${BACKUP1C}" 10 0 2>&1)"
rc1c=$?
set -e
assert_eq "tracked .env.production backup exits non-zero" "1" "${rc1c}"
assert_true "tracked .env.production refusal mentions excluded paths" \
  bash -c 'printf "%s" "$1" | grep -qiE "excluded paths|refusing deploy"' _ "${out1c}"
count1c="$(find "${BACKUP1C}" -maxdepth 1 -type f -name 'sellora-app-*.tar.gz' | wc -l | tr -d ' ')"
assert_eq "tracked .env.production publishes no new archive" "1" "${count1c}"
remaining1c="$(find "${BACKUP1C}" -maxdepth 1 -type f -name 'sellora-app-*.tar.gz' -printf '%f\n')"
assert_eq "tracked .env.production residual archive is only the seed" "$(basename "${seed1c}")" "${remaining1c}"
seed1c_hash_after="$(cksum "${seed1c}" | awk '{print $1" "$2}')"
assert_eq "tracked .env.production preserves existing archive contents" "${seed1c_hash}" "${seed1c_hash_after}"
TMP_AFTER1C="$(find "${TMPDIR:-/tmp}" -maxdepth 1 -type f -name 'sellora-app-backup.*' 2>/dev/null | wc -l | tr -d ' ')"
assert_eq "tracked .env.production leaves no extra temp archives" "${TMP_BEFORE1C}" "${TMP_AFTER1C}"

# --- 2) Retention prune after successful archive ---
APP2="${WORK_ROOT}/app2"
BACKUP2="${WORK_ROOT}/backups2"
make_fake_app "${APP2}"
mkdir -p "${BACKUP2}"
chmod 700 "${BACKUP2}"
# Seed older archives with distinct mtimes.
for i in 1 2 3 4 5; do
  seed="${BACKUP2}/sellora-app-2020010${i}T000000Z-deadbeef${i}.tar.gz"
  printf 'old-%s' "${i}" >"${seed}"
  chmod 600 "${seed}"
  # Ensure deterministic newest-first order for ls -1t.
  touch -t "2020010${i}0100" "${seed}" 2>/dev/null || touch "${seed}"
  sleep 0.05
done
run_backup_with_env "${APP2}" "${BACKUP2}" 3 0
count="$(find "${BACKUP2}" -maxdepth 1 -type f -name 'sellora-app-*.tar.gz' | wc -l | tr -d ' ')"
assert_eq "retains newest 3 archives after prune" "3" "${count}"
# Newest should be the just-created archive (stamp from "now"), not the 2020 seeds.
newest="$(ls -1t "${BACKUP2}"/sellora-app-*.tar.gz | head -n 1)"
assert_true "newest archive is the newly created one" \
  bash -c '[[ "$(basename "$1")" != sellora-app-202001* ]]' _ "${newest}"

# --- 3) Invalid / zero retention refused ---
APP3="${WORK_ROOT}/app3"
BACKUP3="${WORK_ROOT}/backups3"
make_fake_app "${APP3}"
set +e
out="$(run_backup_with_env "${APP3}" "${BACKUP3}" 0 0 2>&1)"
rc=$?
set -e
assert_eq "zero keep exits non-zero" "1" "${rc}"
assert_true "zero keep error mentions SELLORA_APP_BACKUP_KEEP" \
  bash -c 'printf "%s" "$1" | grep -q SELLORA_APP_BACKUP_KEEP' _ "${out}"
assert_false "zero keep creates no archives" \
  bash -c 'compgen -G "$1"/sellora-app-*.tar.gz >/dev/null' _ "${BACKUP3}"

set +e
out="$(run_backup_with_env "${APP3}" "${BACKUP3}" "abc" 0 2>&1)"
rc=$?
set -e
assert_eq "non-numeric keep exits non-zero" "1" "${rc}"
assert_true "non-numeric keep error mentions invalid" \
  bash -c 'printf "%s" "$1" | grep -qi invalid' _ "${out}"

# --- 4) Dry-run: no archive, no prune, no permission mutation of missing dir ---
APP4="${WORK_ROOT}/app4"
BACKUP4="${WORK_ROOT}/backups4-missing"
make_fake_app "${APP4}"
# Seed a "would-be-pruned" file in a separate existing dir to prove dry-run does not prune.
KEEP_PROBE="${WORK_ROOT}/backups4-probe"
mkdir -p "${KEEP_PROBE}"
old_probe="${KEEP_PROBE}/sellora-app-20190101T000000Z-aaaaaaaaaaaa.tar.gz"
printf 'keep-me\n' >"${old_probe}"
chmod 600 "${old_probe}"

set +e
out="$(
  SELLORA_APP_PATH="${APP4}" \
    SELLORA_APP_BACKUP_DIR="${BACKUP4}" \
    SELLORA_APP_BACKUP_KEEP=10 \
    sellora_backup_application 1 2>&1
)"
rc=$?
set -e
assert_eq "dry-run exits zero" "0" "${rc}"
assert_true "dry-run logs intended archive action" \
  bash -c 'printf "%s" "$1" | grep -q "DRY-RUN: would archive application"' _ "${out}"
assert_false "dry-run does not create backup directory" \
  bash -c '[[ -d "$1" ]]' _ "${BACKUP4}"
assert_false "dry-run does not create archives" \
  bash -c 'compgen -G "$1"/sellora-app-*.tar.gz >/dev/null' _ "${BACKUP4}"
assert_true "dry-run does not delete probe archives elsewhere" \
  bash -c '[[ -f "$1" ]]' _ "${old_probe}"

# Dry-run with existing backup dir must not chmod-mutate away restrictive perms either.
BACKUP4B="${WORK_ROOT}/backups4b"
mkdir -p "${BACKUP4B}"
chmod 755 "${BACKUP4B}"
before_mode="$(stat -c '%a' "${BACKUP4B}" 2>/dev/null || stat -f '%OLp' "${BACKUP4B}")"
run_backup_with_env "${APP4}" "${BACKUP4B}" 10 1 >/dev/null
after_mode="$(stat -c '%a' "${BACKUP4B}" 2>/dev/null || stat -f '%OLp' "${BACKUP4B}")"
assert_eq "dry-run does not change backup dir permissions" "${before_mode}" "${after_mode}"
assert_false "dry-run creates no archives in existing dir" \
  bash -c 'compgen -G "$1"/sellora-app-*.tar.gz >/dev/null' _ "${BACKUP4B}"

# --- 5) Backup failure blocks further deploy mutation (ordering + die) ---
APP5="${WORK_ROOT}/app5"
BACKUP5="${WORK_ROOT}/backups5"
make_fake_app "${APP5}"
# Make backup directory a file so mkdir -p / write fails after dry-run checks.
mkdir -p "${WORK_ROOT}"
conflict="${BACKUP5}"
printf 'not-a-dir\n' >"${conflict}"

HEAD_BEFORE="$(git -C "${APP5}" rev-parse HEAD)"
TMP_BEFORE="$(find "${TMPDIR:-/tmp}" -maxdepth 1 -type f -name 'sellora-app-backup.*' 2>/dev/null | wc -l | tr -d ' ')"
set +e
out="$(
  SELLORA_APP_PATH="${APP5}" \
    SELLORA_APP_BACKUP_DIR="${conflict}" \
    SELLORA_APP_BACKUP_KEEP=10 \
    sellora_backup_application 0 2>&1
)"
rc=$?
set -e
assert_eq "failed backup exits non-zero" "1" "${rc}"
assert_true "failed backup reports refusal" \
  bash -c 'printf "%s" "$1" | grep -qiE "refusing|failed|ERROR"' _ "${out}"
HEAD_AFTER="$(git -C "${APP5}" rev-parse HEAD)"
assert_eq "failed backup does not mutate git HEAD" "${HEAD_BEFORE}" "${HEAD_AFTER}"
assert_true "failed backup leaves working tree clean" \
  bash -c '[[ -z "$(git -C "$1" status --porcelain)" ]]' _ "${APP5}"
TMP_AFTER="$(find "${TMPDIR:-/tmp}" -maxdepth 1 -type f -name 'sellora-app-backup.*' 2>/dev/null | wc -l | tr -d ' ')"
assert_eq "failed backup leaves no extra temp archives" "${TMP_BEFORE}" "${TMP_AFTER}"

# Simulated deploy prefix: backup failure must prevent later mutation steps from running.
MARKERS="${WORK_ROOT}/mutation-markers"
rm -rf "${MARKERS}"
mkdir -p "${MARKERS}"
set +e
(
  set -euo pipefail
  SELLORA_APP_PATH="${APP5}"
  SELLORA_APP_BACKUP_DIR="${conflict}"
  SELLORA_APP_BACKUP_KEEP=10
  # Mirror deploy.sh critical order without READY/lock/identity/production side effects.
  sellora_backup_application 0
  touch "${MARKERS}/git-fetch"
  touch "${MARKERS}/composer"
  touch "${MARKERS}/assets"
  touch "${MARKERS}/cache"
  touch "${MARKERS}/migrate"
) >/dev/null 2>&1
harness_rc=$?
set -e
assert_eq "simulated deploy prefix exits non-zero when backup fails" "1" "${harness_rc}"
assert_false "backup failure prevents git-fetch marker" test -f "${MARKERS}/git-fetch"
assert_false "backup failure prevents composer marker" test -f "${MARKERS}/composer"
assert_false "backup failure prevents assets marker" test -f "${MARKERS}/assets"
assert_false "backup failure prevents cache marker" test -f "${MARKERS}/cache"
assert_false "backup failure prevents migrate marker" test -f "${MARKERS}/migrate"

# Ordering guard: deploy.sh must call application backup before mutating steps.
deploy_src="$(cat "${DEPLOY_DIR}/deploy.sh")"
line_of() {
  local pat="$1"
  printf '%s\n' "${deploy_src}" | grep -n "${pat}" | head -n 1 | cut -d: -f1
}
line_of_re() {
  local pat="$1"
  printf '%s\n' "${deploy_src}" | grep -nE "${pat}" | head -n 1 | cut -d: -f1
}
backup_line="$(line_of 'sellora_backup_application')"
fetch_line="$(line_of_re '^[[:space:]]*git fetch')"
composer_line="$(line_of_re '^[[:space:]]*composer install')"
migrate_line="$(line_of_re '^[[:space:]]*php artisan migrate --force')"
cache_line="$(line_of_re '^[[:space:]]*php artisan optimize:clear')"
pg_backup_line="$(line_of_re '^[[:space:]]*sellora_backup_postgres')"
assert_true "deploy.sh invokes application backup before git fetch" \
  bash -c '[[ "$1" -gt 0 && "$2" -gt 0 && "$1" -lt "$2" ]]' _ "${backup_line}" "${fetch_line}"
assert_true "deploy.sh invokes application backup before composer install" \
  bash -c '[[ "$1" -gt 0 && "$2" -gt 0 && "$1" -lt "$2" ]]' _ "${backup_line}" "${composer_line}"
assert_true "deploy.sh invokes application backup before migrate --force" \
  bash -c '[[ "$1" -gt 0 && "$2" -gt 0 && "$1" -lt "$2" ]]' _ "${backup_line}" "${migrate_line}"
assert_true "deploy.sh invokes application backup before optimize:clear" \
  bash -c '[[ "$1" -gt 0 && "$2" -gt 0 && "$1" -lt "$2" ]]' _ "${backup_line}" "${cache_line}"

# Identity helper must use actual_user (not the actual_use typo).
lib_src="$(cat "${DEPLOY_DIR}/lib.sh")"
assert_true "sellora_assert_deploy_identity declares local actual_user" \
  bash -c 'printf "%s" "$1" | grep -q "local actual_user"' _ "${lib_src}"
assert_false "sellora_assert_deploy_identity does not declare local actual_use typo" \
  bash -c 'printf "%s" "$1" | grep -Eq "local actual_use[[:space:]]|local actual_use$"' _ "${lib_src}"

# --- 6) Refuse overwrite of an existing application backup archive ---
APP6="${WORK_ROOT}/app6"
BACKUP6="${WORK_ROOT}/backups6"
make_fake_app "${APP6}"
mkdir -p "${BACKUP6}"
chmod 700 "${BACKUP6}"
commit_short6="$(git -C "${APP6}" rev-parse --short=12 HEAD)"
fixed_stamp="20260315T120000Z"
existing6="${BACKUP6}/sellora-app-${fixed_stamp}-${commit_short6}.tar.gz"
printf 'preexisting-archive-bytes\n' >"${existing6}"
chmod 600 "${existing6}"
before_hash6="$(cksum "${existing6}" | awk '{print $1" "$2}')"

MOCK_BIN6="${WORK_ROOT}/mock-bin6"
mkdir -p "${MOCK_BIN6}"
cat >"${MOCK_BIN6}/date" <<EOF
#!/usr/bin/env bash
if [[ "\$#" -eq 2 && "\$1" == "-u" && "\$2" == "+%Y%m%dT%H%M%SZ" ]]; then
  printf '%s\\n' "${fixed_stamp}"
  exit 0
fi
exec /usr/bin/date "\$@"
EOF
chmod +x "${MOCK_BIN6}/date"

TMP_BEFORE6="$(find "${TMPDIR:-/tmp}" -maxdepth 1 -type f -name 'sellora-app-backup.*' 2>/dev/null | wc -l | tr -d ' ')"
set +e
out="$(
  PATH="${MOCK_BIN6}:${PATH}" \
    SELLORA_APP_PATH="${APP6}" \
    SELLORA_APP_BACKUP_DIR="${BACKUP6}" \
    SELLORA_APP_BACKUP_KEEP=10 \
    sellora_backup_application 0 2>&1
)"
rc=$?
set -e
assert_eq "overwrite refusal exits non-zero" "1" "${rc}"
assert_true "overwrite refusal mentions already exists / overwrite" \
  bash -c 'printf "%s" "$1" | grep -qiE "already exists|refusing to overwrite"' _ "${out}"
assert_true "existing archive file preserved" test -f "${existing6}"
after_hash6="$(cksum "${existing6}" | awk '{print $1" "$2}')"
assert_eq "existing archive contents unchanged" "${before_hash6}" "${after_hash6}"
count6="$(find "${BACKUP6}" -maxdepth 1 -type f -name 'sellora-app-*.tar.gz' | wc -l | tr -d ' ')"
assert_eq "overwrite refusal creates no additional archives" "1" "${count6}"
TMP_AFTER6="$(find "${TMPDIR:-/tmp}" -maxdepth 1 -type f -name 'sellora-app-backup.*' 2>/dev/null | wc -l | tr -d ' ')"
assert_eq "overwrite refusal leaves no extra temp archives" "${TMP_BEFORE6}" "${TMP_AFTER6}"

# Dry-run must still be non-mutating even when target archive already exists.
set +e
out="$(
  PATH="${MOCK_BIN6}:${PATH}" \
    SELLORA_APP_PATH="${APP6}" \
    SELLORA_APP_BACKUP_DIR="${BACKUP6}" \
    SELLORA_APP_BACKUP_KEEP=10 \
    sellora_backup_application 1 2>&1
)"
rc=$?
set -e
assert_eq "dry-run with existing archive exits zero" "0" "${rc}"
assert_true "dry-run with existing archive still only logs intent" \
  bash -c 'printf "%s" "$1" | grep -q "DRY-RUN: would archive application"' _ "${out}"
after_hash6b="$(cksum "${existing6}" | awk '{print $1" "$2}')"
assert_eq "dry-run does not alter existing archive" "${before_hash6}" "${after_hash6b}"

# --- 7) chmod 600 failure on completed archive is fatal; new archive cleaned up ---
APP7="${WORK_ROOT}/app7"
BACKUP7="${WORK_ROOT}/backups7"
make_fake_app "${APP7}"
mkdir -p "${BACKUP7}"
chmod 700 "${BACKUP7}"
# Seed an unrelated existing archive that must be preserved.
seed7="${BACKUP7}/sellora-app-20200101T000000Z-aaaaaaaaaaaa.tar.gz"
printf 'keep-existing\n' >"${seed7}"
chmod 600 "${seed7}"
seed7_hash="$(cksum "${seed7}" | awk '{print $1" "$2}')"

MOCK_BIN7="${WORK_ROOT}/mock-bin7"
mkdir -p "${MOCK_BIN7}"
cat >"${MOCK_BIN7}/chmod" <<'EOF'
#!/usr/bin/env bash
# Fail only when locking down a published sellora-app-<UTC>-*.tar.gz archive.
# Temp names use sellora-app-backup.* and must still succeed.
if [[ "${1:-}" == "600" ]]; then
  for arg in "$@"; do
    case "${arg}" in
      */sellora-app-[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]T*.tar.gz)
        if [[ -f "${arg}" ]]; then
          exit 1
        fi
        ;;
    esac
  done
fi
exec /usr/bin/chmod "$@"
EOF
chmod +x "${MOCK_BIN7}/chmod"

TMP_BEFORE7="$(find "${TMPDIR:-/tmp}" -maxdepth 1 -type f -name 'sellora-app-backup.*' 2>/dev/null | wc -l | tr -d ' ')"
set +e
out="$(
  PATH="${MOCK_BIN7}:${PATH}" \
    SELLORA_APP_PATH="${APP7}" \
    SELLORA_APP_BACKUP_DIR="${BACKUP7}" \
    SELLORA_APP_BACKUP_KEEP=10 \
    sellora_backup_application 0 2>&1
)"
rc=$?
set -e
assert_eq "chmod failure exits non-zero" "1" "${rc}"
assert_true "chmod failure reports mode 0600 / refusing" \
  bash -c 'printf "%s" "$1" | grep -qiE "0600|mode 600|refusing deploy"' _ "${out}"
assert_true "existing archive preserved after chmod failure" test -f "${seed7}"
seed7_hash_after="$(cksum "${seed7}" | awk '{print $1" "$2}')"
assert_eq "existing archive contents preserved after chmod failure" "${seed7_hash}" "${seed7_hash_after}"
# Only the seed should remain; the new archive must be removed after chmod failure.
count7="$(find "${BACKUP7}" -maxdepth 1 -type f -name 'sellora-app-*.tar.gz' | wc -l | tr -d ' ')"
assert_eq "chmod failure leaves only pre-existing archives" "1" "${count7}"
remaining7="$(find "${BACKUP7}" -maxdepth 1 -type f -name 'sellora-app-*.tar.gz' -printf '%f\n')"
assert_eq "chmod failure residual archive is only the seed" "$(basename "${seed7}")" "${remaining7}"
TMP_AFTER7="$(find "${TMPDIR:-/tmp}" -maxdepth 1 -type f -name 'sellora-app-backup.*' 2>/dev/null | wc -l | tr -d ' ')"
assert_eq "chmod failure leaves no extra temp archives" "${TMP_BEFORE7}" "${TMP_AFTER7}"

# --- 8) chmod 600 failure on temporary archive files is fatal; temps cleaned; no publish ---
APP8="${WORK_ROOT}/app8"
BACKUP8="${WORK_ROOT}/backups8"
make_fake_app "${APP8}"
mkdir -p "${BACKUP8}"
chmod 700 "${BACKUP8}"
seed8="${BACKUP8}/sellora-app-20200101T000000Z-bbbbbbbbbbbb.tar.gz"
printf 'keep-existing-temp-chmod\n' >"${seed8}"
chmod 600 "${seed8}"
seed8_hash="$(cksum "${seed8}" | awk '{print $1" "$2}')"

MOCK_BIN8="${WORK_ROOT}/mock-bin8"
mkdir -p "${MOCK_BIN8}"
cat >"${MOCK_BIN8}/chmod" <<'EOF'
#!/usr/bin/env bash
# Fail only when locking down temporary sellora-app-backup.* archive files.
# Published sellora-app-<UTC>-*.tar.gz and directory modes must still succeed.
if [[ "${1:-}" == "600" ]]; then
  for arg in "$@"; do
    case "${arg}" in
      */sellora-app-backup.*)
        exit 1
        ;;
    esac
  done
fi
exec /usr/bin/chmod "$@"
EOF
chmod +x "${MOCK_BIN8}/chmod"

TMP_BEFORE8="$(find "${TMPDIR:-/tmp}" -maxdepth 1 -type f -name 'sellora-app-backup.*' 2>/dev/null | wc -l | tr -d ' ')"
set +e
out="$(
  PATH="${MOCK_BIN8}:${PATH}" \
    SELLORA_APP_PATH="${APP8}" \
    SELLORA_APP_BACKUP_DIR="${BACKUP8}" \
    SELLORA_APP_BACKUP_KEEP=10 \
    sellora_backup_application 0 2>&1
)"
rc=$?
set -e
assert_eq "temp chmod failure exits non-zero" "1" "${rc}"
assert_true "temp chmod failure reports mode 0600 / temporary / refusing" \
  bash -c 'printf "%s" "$1" | grep -qiE "temporary.*0600|0600 on temporary|refusing deploy"' _ "${out}"
assert_true "existing archive preserved after temp chmod failure" test -f "${seed8}"
seed8_hash_after="$(cksum "${seed8}" | awk '{print $1" "$2}')"
assert_eq "existing archive contents preserved after temp chmod failure" "${seed8_hash}" "${seed8_hash_after}"
count8="$(find "${BACKUP8}" -maxdepth 1 -type f -name 'sellora-app-*.tar.gz' | wc -l | tr -d ' ')"
assert_eq "temp chmod failure publishes no new archives" "1" "${count8}"
remaining8="$(find "${BACKUP8}" -maxdepth 1 -type f -name 'sellora-app-*.tar.gz' -printf '%f\n')"
assert_eq "temp chmod failure residual archive is only the seed" "$(basename "${seed8}")" "${remaining8}"
TMP_AFTER8="$(find "${TMPDIR:-/tmp}" -maxdepth 1 -type f -name 'sellora-app-backup.*' 2>/dev/null | wc -l | tr -d ' ')"
assert_eq "temp chmod failure leaves no extra temp archives" "${TMP_BEFORE8}" "${TMP_AFTER8}"

# --- 9) Defaults from sellora_load_conf ---
unset SELLORA_APP_BACKUP_DIR SELLORA_APP_BACKUP_KEEP SELLORA_DB_BACKUP_DIR SELLORA_DB_BACKUP_KEEP || true
# Explicit missing conf path skips sourcing; defaults must apply when unset.
sellora_load_conf "${WORK_ROOT}/no-such-deploy.conf" >/dev/null 2>/dev/null || true
assert_eq "default SELLORA_APP_BACKUP_DIR" "/home/sellora/deploy/backups/application" "${SELLORA_APP_BACKUP_DIR}"
assert_eq "default SELLORA_APP_BACKUP_KEEP" "10" "${SELLORA_APP_BACKUP_KEEP}"
assert_eq "default SELLORA_DB_BACKUP_DIR" "/home/sellora/deploy/backups/postgresql" "${SELLORA_DB_BACKUP_DIR}"
assert_eq "default SELLORA_DB_BACKUP_KEEP" "10" "${SELLORA_DB_BACKUP_KEEP}"

# Postgres backup helper and exclusion rules remain present (not regressed by app-backup work).
assert_true "postgres backup helper still defined in lib.sh" \
  bash -c 'printf "%s\n" "$1" | grep -q "^sellora_backup_postgres()"' _ "${lib_src}"
assert_true "deploy.sh still backs up postgres before migrate when enabled" \
  bash -c '[[ "$1" -gt 0 && "$2" -gt 0 && "$1" -lt "$2" ]]' _ "${pg_backup_line}" "${migrate_line}"
assert_true "app backup still excludes .env in verification" \
  bash -c 'printf "%s" "$1" | grep -q "\\.env" && printf "%s" "$1" | grep -q "excluded paths"' _ "${lib_src}"

sellora_log "=== Results: ${PASS} passed, ${FAIL} failed ==="
if [[ "${FAIL}" -gt 0 ]]; then
  exit 1
fi
exit 0
