# Implementation log — 9 December 2026

**Workspace:** `/home/admbkeni/Projects/opencrvs-core-develop/sig-digital-trust`
(moved from `~/sig-digital-trust`; containers recreated from the new path; named volumes kept.)

## 1. Phase 2 attendance MVP

Added `attendance-db` (SQL Server 2022 Developer), `attendance-api` (Laravel 12 on
PHP 8.4 FPM with `pdo_sqlsrv`, `apps/attendance-api`) and `attendance-web` (React +
Vite, `apps/attendance-web`). The gateway serves `/attendance/` and `/attendance/api/`
on the loopback listener only. Both tunnel origins and the tunnel ingress refuse
`/attendance`. `bootstrap.py` appends five new secrets to `.env`; the previous `.env`
was saved to `.local/env.backup-before-attendance`.

Flow: the kiosk creates a session (`POST /attendance/api/v1/verification-sessions`, device
token). The API creates an OpenID4VP request in Inji Verify with a random nonce (only
its hash is stored), returns `openid4vp://authorize?client_id=<verifier DID>&request_uri=…`,
and on each kiosk poll reads `/vp-result/{transaction}` on the internal network. A
submitted presentation must pass Inji Verify *and* the attendance policy
(`SdJwtPresentationVerifier`): ES256 issuer JWT whose x5c key is an assertion key of the
issuer DID, `iss`/`vct`/`exp`, disclosure digests, KB-JWT signed by the `cnf` key with
the session nonce, the verifier DID as audience, a fresh `iat` and a matching `sd_hash`.
Employment is then checked in the registry copy. The session row is locked, re-checked,
consumed and the event inserted in one transaction. A per-officer application lock and
a 120 s window make repeated punches idempotent.

Schema follows plan section 8 (UTC `datetime2`, check constraints, filtered unique index
on `attendance_events.verification_id`, `READ_COMMITTED_SNAPSHOT`). Corrections never
modify events: approval adds a `correction` event and/or an `attendance_event_voids` row.

| Issue | Resolution |
| --- | --- |
| **Inji Verify accepted a replayed presentation, a wrong audience and a credential signed by a self-made certificate** (SD-JWT: no nonce/aud binding, any x5c trusted) | Attendance API re-verifies every presentation; all three cases refused in `test-attendance.py`. |
| `vp_submission` lacked the v0.18 columns (`response_code…`); every `direct_post` returned 500 (latent since Phase 1A; presentations had not been exercised) | `20-verify.sql` aligned with upstream v0.18 DDL (edited in place, inode kept); live DB upgraded with `deploy/config/verify-upgrade-0.18.sql`. |
| `/vp-result/{transaction}` was public on the verifier hostname | Refused by nginx (9081) and tunnel ingress; the public UI uses `/vp-session-results`. |
| Laravel 12 wraps `routes/web.php` in the `web` group, so kiosk calls hit CSRF (419) | Kiosk routes moved to `routes/api.php` (stateless, `apiPrefix`). |
| `preg_quote` produced `\:` in the presentation-definition pattern (invalid in JavaScript `u` regex) | Escape only regex metacharacters. |
| Verifier 5xx failed the officer's session | 5xx now leaves the session pending until expiry. |
| Docker Desktop restarted (auto-update 29.8 → 29.10) during the wallet build; Certify then could not read its bind-mounted config; the SQL Server image pull was corrupted (`input/output error`) | Containers force-recreated; image removed and pulled again. |

Verification: `check-stack.py` (now also attendance health and public-origin refusals)
and `test-attendance.py` (39 checks) pass. Not yet tested with SIG Trust Wallet on a phone.

## 2. SIG Trust Wallet APK

Maven Central's `soloader` metadata now lists only 0.13.0, so Inji Wallet's dynamic
versions `0.9.0+`/`0.10.1+` no longer resolve. `apply-sig-branding.py` pins 0.10.5 (the
version React Native 0.74.5 declares) in the build copy. `WALLET_BUILD_MEMORY` (default
10g) sets the build container's memory cap.

Build attempts:

| Attempt | Result |
| --- | --- |
| 1 | `soloader:0.9.0+` not resolvable; fixed by the pin above. |
| 2 (10 GB cap, 6 workers) | Docker Desktop restarted mid-build (auto-update); CLI bus error. |
| 3 (8 GB cap, 6 workers) | Gradle daemon OOM-killed in `createSigReleaseUpdatesResources` (JS bundling overlapping Kotlin compilation). |
| 4 (10 GB cap, 2 workers, in-process Kotlin, Gradle 4 GB) | **BUILD SUCCESSFUL** in 8 m 44 s. |

`WALLET_BUILD_WORKERS` (default now 2) and the in-process Kotlin compiler are in
`build-wallet-apk.sh`. Output: `dist/SIG-Trust-Wallet-0.22.1-sig.1.apk` (183 MB, universal)
— package `sb.gov.sig.trustwallet.dev`, label "SIG Trust Wallet", version 0.22.1-sig.1,
target SDK 35, ABIs arm64-v8a/armeabi-v7a/x86/x86_64. SHA-256
`2dcb014875514d4c478d7f2285a5b9f6e4c39326e028c8d3fc3c26204aa15521`. Signed with the local
development key (`CN=SIG Trust Wallet Development`, certificate SHA-256
`84c9c182…60e5e0`; keep `.local/wallet-signing/`). `apksigner verify` passes.

Not yet installed on a phone. Afterwards `check-stack.py` and `test-attendance.py` passed again.
