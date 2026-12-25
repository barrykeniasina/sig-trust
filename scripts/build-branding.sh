#!/usr/bin/env bash
# Rebuild SIG Trust branding and apply it.
#   scripts/build-branding.sh        regenerate images from branding/st-logo.png, then --css steps
#   scripts/build-branding.sh --css  only re-stamp the stylesheet version and reload the gateway
set -euo pipefail
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"
if [[ "${1:-}" != "--css" ]]; then
  docker run --rm -v "$root/branding:/branding:ro" -v "$root/deploy/branding:/out" \
    -v "$root/scripts/build-branding.py:/build.py:ro" python:3.12-slim \
    sh -c "pip install -q --root-user-action=ignore pillow==11.0.0 && python -I /build.py && chown -R $(id -u):$(id -g) /out"
  # The attendance application (SIG Workforce) has its own branding: scripts/build-sigtime-branding.sh.
fi
version="$(sha256sum deploy/branding/web/sig-theme.css | cut -c1-10)"
sed -i -E "s#/branding/sig-theme\.css(\?v=[0-9a-f]+)?\"#/branding/sig-theme.css?v=${version}\"#g" deploy/nginx/default.conf deploy/uat/templates/gateway/verify-ui.inc
scripts/compose.sh exec -T gateway nginx -t
scripts/compose.sh exec -T gateway nginx -s reload
echo "stylesheet version ${version}; gateway reloaded"
