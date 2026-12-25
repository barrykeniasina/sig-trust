#!/usr/bin/env bash
# Rebuild the SIG Workforce images (attendance web, Director / PS PDF, kiosk tablet app) from
# branding/workforce/sigworkforce.png. Then rebuild attendance-web and attendance-api.
set -euo pipefail
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
docker run --rm -v "$root:/repo" python:3.12-slim \
  sh -c "pip install -q --root-user-action=ignore pillow==11.0.0 && python -I /repo/scripts/build-sigtime-branding.py && \
         chown $(id -u):$(id -g) /repo/apps/attendance-web/public/sig-time-logo.png /repo/apps/attendance-web/public/favicon.ico \
           /repo/apps/kiosk-app/assets/icon.png /repo/apps/kiosk-app/assets/splash-icon.png /repo/apps/kiosk-app/assets/sig-time-logo.png && \
         chown -R $(id -u):$(id -g) /repo/apps/attendance-api/resources/branding"
