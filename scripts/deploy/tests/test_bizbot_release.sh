
#!/usr/bin/env bash
set -Eeuo pipefail

script="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/bizbot-release.sh"
test_dir="$(mktemp -d)"
trap 'rm -rf -- "$test_dir"' EXIT

root="$test_dir/bizbot"
bin="$test_dir/bin"
release_id="0123456789abcdef0123456789abcdef01234567-123-1"

export BIZBOT_TEST_EXPECTED="$release_id"

mkdir -p \
  "$bin" \
  "$root/shared/storage/app/public" \
  "$root/releases" \
  "$root/incoming" \
  "$test_dir/package/public/.well-known" \
  "$test_dir/old"

touch "$root/.bizbot-deploy-root" "$root/shared/.env"

printf '%s\n' "$release_id" \
  > "$test_dir/package/public/.well-known/bizbot-release.txt"

# Mock Composer
cat > "$bin/composer" <<'EOF'
#!/usr/bin/env bash
set -Eeuo pipefail

mkdir -p vendor
touch vendor/autoload.php
EOF

# Mock PHP CLI
cat > "$bin/php" <<'EOF'
#!/usr/bin/env bash
set -Eeuo pipefail

if [[ "${1:-}" == "-S" ]]; then
  exec sleep 300
fi

if [[ "${1:-}" == "-r" ]]; then
  cat >/dev/null
  exit 0
fi

if [[ "${1:-}" == "artisan" && "${2:-}" == "migrate:status" ]]; then
  if [[ "${BIZBOT_TEST_STATUS_FAIL:-0}" == "1" ]]; then
    echo "simulated migration status failure" >&2
    exit 1
  fi

  if [[ "${BIZBOT_TEST_PENDING:-0}" == "1" ]]; then
    printf '%s\n' 'Migration name ............ Pending'
  else
    printf '%s\n' 'Migration name ............ Ran'
  fi

  exit 0
fi

echo "Unexpected PHP mock arguments: $*" >&2
exit 1
EOF

# Mock curl
cat > "$bin/curl" <<'EOF'
#!/usr/bin/env bash
set -Eeuo pipefail

url="${!#}"

if [[ "$url" == https://* && "${BIZBOT_TEST_FAIL_LIVE:-0}" == "1" ]]; then
  exit 22
fi

if [[ "$url" == https://* && "${BIZBOT_TEST_FAIL_LIVE:-0}" == "redirect" ]]; then
  printf 'redirect\n302'
  exit 0
fi

case "$url" in
  */.well-known/bizbot-release.txt)
    printf '%s\n200' "$BIZBOT_TEST_EXPECTED"
    ;;
  */api/health)
    printf '{"status":"ok"}\n200'
    ;;
  */up)
    printf 'ok\n200'
    ;;
  *)
    echo "Unexpected curl URL: $url" >&2
    exit 1
    ;;
esac
EOF

chmod +x "$bin/composer" "$bin/php" "$bin/curl"
export PATH="$bin:$PATH"

# Prepare test package and checksum
tar -czf "$root/incoming/$release_id.tgz" \
  -C "$test_dir/package" .

hash="$(sha256sum "$root/incoming/$release_id.tgz" | cut -d' ' -f1)"

# 1. Staging should succeed
bash "$script" "$root" stage "$release_id" "$hash"

[[ ! -e "$root/current" ]]
[[ -f "$root/releases/$release_id/vendor/autoload.php" ]]

# 2. Duplicate staging must fail
if bash "$script" "$root" stage "$release_id" "$hash"; then
  echo "Duplicate stage unexpectedly succeeded" >&2
  exit 1
fi

# Set up an existing release to verify rollback
ln -s "$test_dir/old" "$root/current"

# 3. Pending migrations must block activation
if BIZBOT_TEST_PENDING=1 \
  bash "$script" "$root" activate "$release_id" none; then
  echo "Pending migrations unexpectedly allowed activation" >&2
  exit 1
fi

[[ "$(readlink "$root/current")" == "$test_dir/old" ]]

# 4. Migration-status command failure must block activation
if BIZBOT_TEST_STATUS_FAIL=1 \
  bash "$script" "$root" activate "$release_id" none; then
  echo "Migration status failure unexpectedly allowed activation" >&2
  exit 1
fi

[[ "$(readlink "$root/current")" == "$test_dir/old" ]]

# 5. Failed live health check must roll back
if BIZBOT_TEST_FAIL_LIVE=1 \
  bash "$script" "$root" activate "$release_id" none; then
  echo "Failed health check unexpectedly succeeded" >&2
  exit 1
fi

[[ "$(readlink "$root/current")" == "$test_dir/old" ]]

# 6. HTTP redirects must not count as a successful health check
if BIZBOT_TEST_FAIL_LIVE=redirect \
  bash "$script" "$root" activate "$release_id" none; then
  echo "Redirect unexpectedly passed health check" >&2
  exit 1
fi

[[ "$(readlink "$root/current")" == "$test_dir/old" ]]

# 7. Successful health checks should activate the release
bash "$script" "$root" activate "$release_id" none

[[ "$(readlink "$root/current")" == "$root/releases/$release_id" ]]

# 8. Failed first activation must remove the current symlink
rm "$root/current"

if BIZBOT_TEST_FAIL_LIVE=1 \
  bash "$script" "$root" activate "$release_id" none; then
  echo "First activation failure unexpectedly succeeded" >&2
  exit 1
fi

[[ ! -e "$root/current" && ! -L "$root/current" ]]

# 9. Concurrent deployment must be blocked by the lock
(
  exec 8>"$root/.deploy.lock"
  flock -n 8

  if bash "$script" "$root" activate "$release_id" none; then
    echo "Concurrent deploy unexpectedly succeeded" >&2
    exit 1
  fi
)

echo "BizBot release tests passed"
