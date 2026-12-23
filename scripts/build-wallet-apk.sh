#!/usr/bin/env bash
# Build the SIG Identity wallet APK (Inji Wallet v0.22.1 + SIG branding and lock-down) in Docker.
# Output: dist/SIG-Identity-<version>[-<env>].apk, signed with a local development key in
# .local/wallet-signing/ (keep it: Android only installs updates signed by the same key).
#
# For another environment (a separate app, next to the development one):
#   WALLET_ENV=uat SIG_ISSUER_URL=https://<issuer host> \
#     SIG_VERIFY_DID=did:web:<verify host>:v1:verify scripts/build-wallet-apk.sh
set -euo pipefail
if [[ -n "${WALLET_ENV:-}" ]]; then
  : "${SIG_ISSUER_URL:?set it for WALLET_ENV=$WALLET_ENV}" "${SIG_VERIFY_DID:?set it for WALLET_ENV=$WALLET_ENV}"
  export WALLET_ENV SIG_ISSUER_URL SIG_VERIFY_DID
fi
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"
image=sig-wallet-builder:0.22.1
work="$root/.build/inji-wallet"
sign="$root/.local/wallet-signing"
# 64-bit phones only (plan: Android download page): about 100 MB, the universal APK is about 190 MB.
# Older 32-bit phones use the kiosk or the printed QR card. WALLET_ARCHS=arm64-v8a,armeabi-v7a for both.
archs="${WALLET_ARCHS:-arm64-v8a}"
# Container memory cap; lower it when other projects' containers are running (Docker has ~16 GB).
memory="${WALLET_BUILD_MEMORY:-10g}"
# Fewer Gradle workers lower the peak: the JS bundling step (Node, up to 4 GB) overlaps
# with Kotlin compilation. Six workers were OOM-killed under an 8 GB cap.
workers="${WALLET_BUILD_WORKERS:-2}"

# Cached layers make this fast when the Dockerfile is unchanged.
docker build -q -t "$image" deploy/wallet-builder >/dev/null

echo "== preparing build copy"
rm -rf "$work" && mkdir -p "$work" "$root/dist"
git -C upstream/inji-wallet archive HEAD | tar -x -C "$work"
python3 scripts/wallet/apply-sig-branding.py "$work" deploy/branding/wallet

mkdir -p "$sign" && chmod 700 "$sign"
if [[ ! -f "$sign/release.keystore" ]]; then
  echo "== generating development signing key"
  python3 -c 'import secrets; print(secrets.token_urlsafe(24))' > "$sign/password"
  chmod 600 "$sign/password"
  docker run --rm -u "$(id -u):$(id -g)" -v "$sign:/sign" "$image" keytool -genkeypair -v \
    -storetype PKCS12 -keyalg RSA -keysize 3072 -validity 3650 -alias sigtrustwallet \
    -dname "CN=SIG Trust Wallet Development, O=SIG ICT Services" \
    -keystore /sign/release.keystore -storepass:file /sign/password >/dev/null
fi
cp "$sign/release.keystore" "$work/android/app/release.keystore"

echo "== building (this takes a while on first run)"
# Named cache volumes are created root-owned; hand them to the build user.
docker run --rm -v sig-wallet-gradle:/cache/gradle -v sig-wallet-npm:/cache/npm "$image" \
  chown -R "$(id -u):$(id -g)" /cache/gradle /cache/npm
# Resource caps: an uncapped build exhausted the Docker Desktop VM and hung the engine.
docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp \
  --memory="$memory" --memory-swap="$memory" --cpus=8 -e NODE_OPTIONS=--max-old-space-size=4096 \
  -v "$work:/build" -v sig-wallet-gradle:/cache/gradle -v sig-wallet-npm:/cache/npm \
  -v "$sign/password:/run/sign-password:ro" "$image" bash -ec "
    npm ci --ignore-scripts --no-audit --no-fund
    npx patch-package
    npm run jetify
    export RELEASE_KEYSTORE_ALIAS=sigtrustwallet RELEASE_KEYSTORE_PASSWORD=\$(cat /run/sign-password)
    cd android && ./gradlew --no-daemon --max-workers=$workers -Dorg.gradle.jvmargs=-Xmx4g -Pkotlin.compiler.execution.strategy=in-process :app:assembleSigRelease -PreactNativeArchitectures=$archs"

# One architecture: its own APK (the universal one carries every architecture's prebuilt libraries).
pick=universal; [[ $archs == *,* ]] || pick=$archs
apk="$(find "$work/android/app/build/outputs/apk/sig/release" -name "SIG-Identity_$pick.apk" | head -1)"
[[ -n "$apk" ]] || { echo "SIG-Identity_$pick.apk not found" >&2; exit 1; }
version="$(python3 -c "import re;print(re.search(r'VERSION = .(.+?).$', open('scripts/wallet/apply-sig-branding.py').read(), re.M).group(1))")"
out="SIG-Identity-$version${WALLET_ENV:+-$WALLET_ENV}.apk"
cp "$apk" "dist/$out"
sha256sum "dist/$out" | tee "dist/$out.sha256"
