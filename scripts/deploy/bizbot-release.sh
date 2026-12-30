#!/usr/bin/env bash
set -euo pipefail

root="${1:?deployment root required}"
action="${2:?action required}"
release_id="${3:?release ID required}"
package_hash="${4:?package hash required}"

[[ "$root" =~ ^(/[A-Za-z0-9._-]+)+$ && "$root" != /home/sellora/app ]] || { echo "Invalid deployment root" >&2; exit 1; }
[[ ! "$root" =~ (^|/)\.\.?(/|$) && "$root" != /home/sellora/app/* ]] || { echo "Invalid deployment root" >&2; exit 1; }
[[ "$release_id" =~ ^[0-9a-f]{40}-[0-9]+-[0-9]+$ ]] || { echo "Invalid release ID" >&2; exit 1; }
[[ "$action" == stage || "$action" == activate ]] || { echo "Invalid action" >&2; exit 1; }
[[ -f "$root/.bizbot-deploy-root" && -f "$root/shared/.env" && -d "$root/shared/storage" && -d "$root/releases" && -d "$root/incoming" ]] || {
  echo "Dedicated root is not provisioned" >&2; exit 1;
}
[[ "$(realpath -e -- "$root")" == "$root" ]] || { echo "Deployment root must be a canonical directory, not a symlink" >&2; exit 1; }
[[ ! -L "$root/.bizbot-deploy-root" ]] || { echo "Deployment marker must not be a symlink" >&2; exit 1; }
for dir in incoming releases shared; do
  [[ ! -L "$root/$dir" && "$(realpath -e -- "$root/$dir")" == "$root/$dir" ]] || {
    echo "Deployment directories must not be symlinks" >&2; exit 1;
  }
done
command -v flock >/dev/null
command -v curl >/dev/null
exec 9>"$root/.deploy.lock"
flock -n 9 || { echo "Another deployment is running" >&2; exit 1; }

release="$root/releases/$release_id"
current="$root/current"
temp_link="$root/.current-$release_id"
server_pid=""
switched=0
previous=""

cleanup() {
  if [[ -n "$server_pid" ]]; then
    kill "$server_pid" 2>/dev/null || true
    wait "$server_pid" 2>/dev/null || true
  fi
}

finish() {
  local status=$?
  trap - EXIT
  cleanup
  if [[ "$switched" == 1 ]]; then
    echo "Activation failed; restoring previous release pointer" >&2
    if [[ ! -L "$current" || "$(readlink "$current")" != "$release" ]]; then
      echo "ROLLBACK REFUSED: current pointer changed externally; inspect it manually" >&2
    elif [[ -n "$previous" ]]; then
      ln -s -- "$previous" "$temp_link" && mv -Tf -- "$temp_link" "$current" || {
        echo "ROLLBACK FAILED: restore the current pointer manually" >&2
      }
    else
      rm -- "$current" || echo "ROLLBACK FAILED: remove current pointer manually" >&2
    fi
    echo "Verify the live site and restore Apache's previous document root if needed; database changes are not rolled back." >&2
  fi
  exit "$status"
}
trap finish EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

http_body() {
  local response status
  response="$(curl -fsS --max-time 15 --write-out $'\n%{http_code}' "$1")" || return 1
  status="${response##*$'\n'}"
  [[ "$status" == 200 ]] || { echo "Health endpoint returned HTTP $status" >&2; return 1; }
  printf '%s' "${response%$'\n'*}"
}

local_health() {
  local port="${BIZBOT_STAGE_PORT:-18765}" actual i router
  [[ "$port" =~ ^[0-9]+$ ]] || { echo "Invalid staging port" >&2; return 1; }
  (( port >= 1024 && port <= 65535 )) || { echo "Invalid staging port range" >&2; return 1; }

  router="$(mktemp "${TMPDIR:-/tmp}/bizbot-router.XXXXXX.php")" || return 1

  cat > "$router" <<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$file = rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', '/') . $path;

if ($path !== '/' && is_file($file)) {
    return false;
}

require getenv('BIZBOT_STAGE_PUBLIC') . '/index.php';
PHP

  BIZBOT_STAGE_PUBLIC="$release/public" \
    php -S "127.0.0.1:$port" -t "$release/public" "$router" \
    > /dev/null 2>&1 &
  server_pid=$!

  for i in {1..20}; do
    if ! kill -0 "$server_pid" 2>/dev/null; then
      echo "Staging server exited; check port availability and PHP" >&2
      rm -f -- "$router"
      return 1
    fi

    actual="$(http_body "http://127.0.0.1:$port/.well-known/bizbot-release.txt" 2>/dev/null || true)"

    if [[ "$actual" == "$release_id" ]]; then
      if ! http_body "http://127.0.0.1:$port/up" > /dev/null; then
        rm -f -- "$router"
        return 1
      fi

      if ! http_body "http://127.0.0.1:$port/api/health" |
        php -r '$v=json_decode(stream_get_contents(STDIN), true); exit(($v["status"] ?? null) === "ok" ? 0 : 1);'
      then
        rm -f -- "$router"
        return 1
      fi

      cleanup
      server_pid=""
      rm -f -- "$router"
      return 0
    fi

    sleep 1
  done

  echo "Staging health check failed" >&2
  rm -f -- "$router"
  return 1
}

if [[ "$action" == stage ]]; then
  [[ "$package_hash" =~ ^[0-9a-f]{64}$ ]] || { echo "Invalid package hash" >&2; exit 1; }
  package="$root/incoming/$release_id.tgz"
  [[ -f "$package" && ! -e "$release" && ! -L "$release" ]] || { echo "Package missing or release already exists" >&2; exit 1; }
  printf '%s  %s\n' "$package_hash" "$package" | sha256sum --check --status
  mkdir -- "$release"
  tar -xzf "$package" -C "$release"
  [[ "$(cat "$release/public/.well-known/bizbot-release.txt")" == "$release_id" ]]
  ln -s "$root/shared/.env" "$release/.env"
  ln -s "$root/shared/storage" "$release/storage"
  ln -s "$root/shared/storage/app/public" "$release/public/storage"
  cd "$release"
  composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader
  local_health
  echo "Staged and locally verified $release_id; no pointer or database changed."
else
  [[ -d "$release" && ! -L "$release" && -f "$release/vendor/autoload.php" ]] || { echo "Staged release missing" >&2; exit 1; }
  [[ "$(cat "$release/public/.well-known/bizbot-release.txt")" == "$release_id" ]]
  [[ ! -e "$temp_link" && ! -L "$temp_link" ]] || { echo "Temporary pointer already exists" >&2; exit 1; }
  [[ ! -e "$current" || -L "$current" ]] || { echo "Current exists and is not a symlink" >&2; exit 1; }
  local_health
migration_status="$(
  cd "$release" &&
    php artisan migrate:status --pending=1 --no-interaction --no-ansi
)" || {
  echo "Migration status command failed; activation blocked" >&2
  exit 1
}

if grep -Eiq '(^|[[:space:]])pending([[:space:]]|$)' <<< "$migration_status"; then
  echo "Pending migrations detected; activation blocked" >&2
  printf '%s\n' "$migration_status" >&2
  exit 1
  fi
  if [[ -L "$current" ]]; then previous="$(readlink "$current")"; fi
  ln -s -- "$release" "$temp_link"
  mv -Tf -- "$temp_link" "$current"
  switched=1
  actual="$(http_body https://bizbot.lk/.well-known/bizbot-release.txt)"
  [[ "$actual" == "$release_id" ]]
  http_body https://bizbot.lk/up > /dev/null
  http_body https://bizbot.lk/api/health | php -r '$v=json_decode(stream_get_contents(STDIN), true); exit(($v["status"] ?? null) === "ok" ? 0 : 1);'
  switched=0
  echo "Activated and externally verified $release_id"
fi
