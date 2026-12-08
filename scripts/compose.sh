#!/usr/bin/env bash
set -euo pipefail
project_root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
args=(--env-file "$project_root/.env" -f "$project_root/deploy/compose/compose.yaml")
if [[ -f "$project_root/deploy/compose/images.lock.yaml" ]]; then
  args+=(-f "$project_root/deploy/compose/images.lock.yaml")
fi
exec docker compose "${args[@]}" "$@"
