#!/usr/bin/env bash
# Checks the shared face pipeline against OpenCV (needs scripts/fetch-face-models.sh first and
# the face-service image: docker compose ... build face-service).
set -euo pipefail
cd "$(dirname "$0")/.."
cp .local/face-models/out/reference.json .local/face-models/out/*.canvas.bgr .local/face-test/
docker run --rm --network none -e ORT_DISABLE_TELEMETRY=1 \
  -v "$PWD/scripts/test-face.ts:/app/test-face.ts:ro" -v "$PWD/.local/face-test:/test:ro" \
  sig-face-service:dev node --experimental-strip-types --no-warnings /app/test-face.ts
