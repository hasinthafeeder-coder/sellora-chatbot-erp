#!/usr/bin/env bash
# Operator helper: run a production deploy over SSH from a trusted workstation.
# Does not embed credentials; uses your local SSH agent / key configuration.
#
# Usage:
#   export SELLORA_SSH_HOST=your.vps.hostname
#   ./scripts/deploy/manual-deploy.sh --dry-run
#   ./scripts/deploy/manual-deploy.sh
#   ./scripts/deploy/manual-deploy.sh --ref abcdef123
#
# Optional env:
#   SELLORA_SSH_USER=sellora
#   SELLORA_SSH_PORT=22
#   SELLORA_APP_PATH=/home/sellora/app
#   SELLORA_SSH_IDENTITY=~/.ssh/sellora_deploy
#   SELLORA_SSH_KNOWN_HOSTS_FILE=~/.ssh/known_hosts

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"

SSH_HOST="${SELLORA_SSH_HOST:-}"
SSH_USER="${SELLORA_SSH_USER:-sellora}"
SSH_PORT="${SELLORA_SSH_PORT:-22}"
APP_PATH="${SELLORA_APP_PATH:-/home/sellora/app}"
IDENTITY="${SELLORA_SSH_IDENTITY:-}"
BUILD_ASSETS=1
REMOTE_ARGS=()

usage() {
  cat <<'EOF'
manual-deploy.sh — SSH wrapper for Sellora VPS deploy

Required env:
  SELLORA_SSH_HOST

Options are forwarded to remote deploy.sh, plus:
  --no-build     Do not build/upload Vite assets from this machine
  -h, --help
EOF
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --no-build) BUILD_ASSETS=0; shift ;;
    -h|--help) usage; exit 0 ;;
    *) REMOTE_ARGS+=("$1"); shift ;;
  esac
done

if [[ -z "${SSH_HOST}" ]]; then
  echo "Set SELLORA_SSH_HOST to the VPS hostname/IP." >&2
  exit 1
fi

# Fail closed on host keys: require a pinned known_hosts entry (OpenSSH default
# file or SELLORA_SSH_KNOWN_HOSTS_FILE). Do not auto-add unknown hosts.
KNOWN_HOSTS_FILE="${SELLORA_SSH_KNOWN_HOSTS_FILE:-${HOME}/.ssh/known_hosts}"
ssh_base=(
  ssh
  -p "${SSH_PORT}"
  -o BatchMode=yes
  -o IdentitiesOnly=yes
  -o StrictHostKeyChecking=yes
  -o UserKnownHostsFile="${KNOWN_HOSTS_FILE}"
  -o GlobalKnownHostsFile=/dev/null
)
if [[ -n "${IDENTITY}" ]]; then
  ssh_base+=(-i "${IDENTITY}")
fi
scp_base=(
  scp
  -P "${SSH_PORT}"
  -o BatchMode=yes
  -o IdentitiesOnly=yes
  -o StrictHostKeyChecking=yes
  -o UserKnownHostsFile="${KNOWN_HOSTS_FILE}"
  -o GlobalKnownHostsFile=/dev/null
)
if [[ -n "${IDENTITY}" ]]; then
  scp_base+=(-i "${IDENTITY}")
fi

remote="${SSH_USER}@${SSH_HOST}"

echo "[manual-deploy] Preflight on ${remote}"
"${ssh_base[@]}" "${remote}" "cd '${APP_PATH}' && bash scripts/deploy/preflight.sh"

ASSETS_ARG=()
if [[ "${BUILD_ASSETS}" -eq 1 ]]; then
  if ! command -v npm >/dev/null 2>&1; then
    echo "npm is required to build assets, or pass --no-build." >&2
    exit 1
  fi
  echo "[manual-deploy] Building Vite assets locally"
  (
    cd "${REPO_ROOT}"
    npm ci
    npm run build
    tar -C public -czf /tmp/sellora-build-manual.tgz build
  )
  remote_archive="/tmp/sellora-build-manual-$$.tgz"
  echo "[manual-deploy] Uploading assets archive"
  "${scp_base[@]}" /tmp/sellora-build-manual.tgz "${remote}:${remote_archive}"
  rm -f /tmp/sellora-build-manual.tgz
  ASSETS_ARG=(--assets-archive "${remote_archive}")
fi

echo "[manual-deploy] Running remote deploy"
# shellcheck disable=SC2029
"${ssh_base[@]}" "${remote}" \
  "cd '${APP_PATH}' && bash scripts/deploy/deploy.sh $(printf '%q ' "${ASSETS_ARG[@]}" "${REMOTE_ARGS[@]}")"

echo "[manual-deploy] Done"
