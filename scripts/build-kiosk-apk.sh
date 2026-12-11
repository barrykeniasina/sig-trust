#!/usr/bin/env bash
# Build the SIG Kiosk tablet app (apps/kiosk-app, Expo + React Native) as an APK in Docker.
# Output: dist/SIG-Kiosk-<version>.apk, signed with a local key in .local/kiosk-signing/
# (keep it: Android only installs updates signed by the same key).
#
#   scripts/build-kiosk-apk.sh            release build, HTTPS servers only
#   KIOSK_ALLOW_HTTP=1 scripts/build-kiosk-apk.sh
#                                         also allows plain HTTP, to test against this laptop
#                                         (emulator: http://10.0.2.2:9082). Not for real kiosks.
#
# The first build downloads about 2 GB (npm packages, Gradle, Android NDK); later builds use
# the cache volumes sig-kiosk-gradle and sig-kiosk-npm.
set -euo pipefail
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"
image=sig-kiosk-builder:58
work="$root/.build/kiosk-app"
sign="$root/.local/kiosk-signing"
# arm64-v8a: current Android tablets; x86_64: the emulator. Add armeabi-v7a for old 32-bit tablets.
archs="${KIOSK_ARCHS:-arm64-v8a,x86_64}"
# Container memory cap and Gradle workers: with 4 workers and 8 GB, parallel C++ builds for
# three ABIs killed the Gradle daemon. Lower both when other containers need the memory.
memory="${KIOSK_BUILD_MEMORY:-10g}"
workers="${KIOSK_BUILD_WORKERS:-2}"
allow_http="${KIOSK_ALLOW_HTTP:-0}"

docker build -q -t "$image" deploy/kiosk-builder >/dev/null

echo "== preparing build copy"
rm -rf "$work" && mkdir -p "$work" "$root/dist"
tar -C apps/kiosk-app --exclude=node_modules --exclude=android --exclude=.expo -cf - . | tar -x -C "$work"
# Face models (scripts/fetch-face-models.sh converts and checks them).
models="$root/.local/face-models/out"
[[ -f "$models/yunet.tflite" && -f "$models/sface.tflite" ]] || { echo "Run scripts/fetch-face-models.sh first" >&2; exit 1; }
mkdir -p "$work/assets/models" && cp "$models/yunet.tflite" "$models/sface.tflite" "$work/assets/models/"

mkdir -p "$sign" && chmod 700 "$sign"
if [[ ! -f "$sign/release.keystore" ]]; then
  echo "== generating signing key"
  python3 -c 'import secrets; print(secrets.token_urlsafe(24))' > "$sign/password"
  chmod 600 "$sign/password"
  docker run --rm -u "$(id -u):$(id -g)" -v "$sign:/sign" "$image" keytool -genkeypair -v \
    -storetype PKCS12 -keyalg RSA -keysize 3072 -validity 3650 -alias sigkiosk \
    -dname "CN=SIG Kiosk, O=SIG ICT Services" \
    -keystore /sign/release.keystore -storepass:file /sign/password >/dev/null
fi

echo "== building (the first run takes a while)"
docker run --rm -v sig-kiosk-gradle:/cache/gradle -v sig-kiosk-npm:/cache/npm "$image" \
  chown -R "$(id -u):$(id -g)" /cache/gradle /cache/npm
docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp -e KIOSK_ALLOW_HTTP="$allow_http" -e CI=1 \
  --memory="$memory" --memory-swap="$memory" --cpus=8 -e NODE_OPTIONS=--max-old-space-size=4096 \
  -v "$work:/build" -v sig-kiosk-gradle:/cache/gradle -v sig-kiosk-npm:/cache/npm \
  -v "$sign:/sign:ro" "$image" bash -ec "
    npm ci --no-audit --no-fund
    npx tsc --noEmit
    npx expo prebuild --platform android --no-install --clean
    cd android
    pass=\$(cat /sign/password)
    ./gradlew --no-daemon --max-workers=$workers -Dorg.gradle.jvmargs=-Xmx4g :app:assembleRelease \
      -PreactNativeArchitectures=$archs \
      -Pandroid.injected.signing.store.file=/sign/release.keystore \
      -Pandroid.injected.signing.store.password=\"\$pass\" \
      -Pandroid.injected.signing.key.alias=sigkiosk \
      -Pandroid.injected.signing.key.password=\"\$pass\""

version="$(node -p "require('./apps/kiosk-app/app.config.js').expo.version")"
suffix=$([[ "$allow_http" == 1 ]] && echo "-http-test" || true)
apk="$work/android/app/build/outputs/apk/release/app-release.apk"
[[ -f "$apk" ]] || { echo "APK not found" >&2; exit 1; }
cp "$apk" "dist/SIG-Kiosk-$version$suffix.apk"
sha256sum "dist/SIG-Kiosk-$version$suffix.apk" | tee "dist/SIG-Kiosk-$version$suffix.apk.sha256"
