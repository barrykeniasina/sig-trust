#!/usr/bin/env bash
set -euo pipefail
project_root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
# Opt-in local reporting credentials. Never load these as operational Entra
# settings or execute the contents of the private file as shell commands.
if grep -qx 'WORKFORCE_REPORTING_LOCAL_FILE=true' "$project_root/.env"; then
  while IFS= read -r setting || [[ -n "$setting" ]]; do
    setting=${setting%$'\r'}
    case "$setting" in
      ENTRA_TENANT_ID=*|ENTRA_CLIENT_ID=*|ENTRA_CLIENT_SECRET=*) export "WORKFORCE_$setting" ;;
      WORKFORCE_ICTS_GROUP_IDS=*) export "$setting" ;;
    esac
  done < "$project_root/.local/workforce-entra.env"
fi
args=(--env-file "$project_root/.env" -f "$project_root/deploy/compose/compose.yaml")
if [[ -f "$project_root/deploy/compose/images.lock.yaml" ]]; then
  args+=(-f "$project_root/deploy/compose/images.lock.yaml")
fi
exec docker compose "${args[@]}" "$@"
