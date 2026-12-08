# Implementation milestones

## Phase 0 — environment and repositories

- [x] Docker Desktop reachable from WSL; linux/amd64, 16 CPUs, about 16 GB RAM.
- [x] Inspect existing container ports and isolate the SIG Compose project.
- [x] Fetch issuer, verifier and wallet source at recorded release commits.
- [x] Record container dependencies and upstream deployment differences.
- [ ] Complete release-specific protocol and licence review before accepting versions.
- [ ] Confirm the authentication provider and phone-access hostname/certificate plan.
- [ ] Complete charter, HR authority, privacy, and policy work from the original plan.

## Phase 1A — local Docker baseline

Deliverables: reproducible Compose configuration, persistent databases/keys,
local TLS gateway, generated secrets, service checks and operating instructions.
Runtime verification results are recorded below after startup.

Verified on 8 December 2026:

- [x] All five containers start, with service health checks configured.
- [x] HTTPS gateway, Certify health, Verify health, issuer metadata, verifier DID,
  and verifier UI return the expected responses using explicit local certificate trust.
- [x] PostgreSQL 15 initialises both upstream schemas; both Java services connect.
- [x] Container recreation preserves the issuer keystore checksum and nine key
  aliases; services become ready again. Fixed upstream relative keystore path by
  pointing it explicitly at the persistent volume.
- [x] Source commits and running image digests are recorded.
- [x] Compose validation and script syntax checks pass; bootstrap is repeatable.
- [x] Cloudflare access (8 December 2026): dedicated tunnel, `trust-issuer.` and
  `trust-verify.support-si.quest`, path allowlists, public DIDs; `check-stack.py --public`
  and `test-issuance.py` pass over the public hostnames.
- [ ] Actual Inji Wallet issuance/presentation on Android/iOS and lifecycle tests.

Local service readiness and public phone reachability are complete. The connector
runs manually (`scripts/tunnel.sh start`) and must be restarted after WSL restarts.

## Phase 1B — employee issuance

Controlled test flow selected for development: OpenID4VCI **pre-authorized code**
with a one-time transaction code, issued by Certify acting as its own
authorization server. No identity provider is involved; an operator on the
loopback gateway checks the registry and creates the offer. An approved OIDC flow
is still required before real officers are onboarded.

Implemented and verified locally on 8 December 2026 (`scripts/test-issuance.py`,
synthetic software holder):

- [x] `SIGEmployeeCredential_sd_jwt_dev`: `vc+sd-jwt`, ES256 (P-256) issuer key,
  vct `urn:sig:vct:employee-credential:dev:1`, one-year development validity.
- [x] Claims `employee_id`, `full_name`, `organisation`, `division`, `department`,
  each selectively disclosable. Employment status is checked at issuance but not
  embedded in the credential.
- [x] Registry adapter refuses missing or inactive employees; Certify rejects
  unknown claims.
- [x] Offers are single use, expire (default 300 s, maximum 900 s), require a
  transaction code and contain no employee data.
- [x] Holder binding: `cnf.kid` is the wallet proof key (`did:jwk`); proofs with a
  wrong nonce are rejected.
- [x] Issuer signature verified against the embedded certificate; tampering detected;
  numeric `iat`/`nbf`/`exp`; disclosures match signed digests; names with quotes,
  backslashes and non-ASCII characters round-trip.
- [ ] Inji Wallet (Android/iOS) receives the offer. Phone access is now available;
  this needs a manual test on real devices (see README).
- [ ] Protected issuance management (`/pre-authorized-data` and
  `/credential-configurations` are unauthenticated upstream; loopback only).
- [ ] Approved OIDC sign-in; issuance approval and audit by a separate operator.
- [ ] Five consenting officers (after the governance approvals).

Findings that affect later gates:

- **Revocation:** Certify v0.14.0 attaches status-list entries only to `ldp_vc`
  credentials using the VCDM 2.0 context, not to SD-JWT. The ledger records an
  opaque credential ID with no employee link or status. The SD-JWT credential
  therefore cannot currently be revoked; see Phase 1C.
- A wrong transaction code consumes the offer (Certify claims the code before
  checking it), so a typo requires a new offer. This prevents guessing.
- Offers live in Certify's in-memory cache: they are lost on restart, and expired
  entries are rejected at token exchange but not evicted. Use Redis for UAT.

## Phase 1C — interoperable presentation and lifecycle

**Format decision required first.** Revocation is a plan requirement, and in the
pinned release it is available only for `ldp_vc` (VCDM 2.0 with a status list),
not SD-JWT. Options: (a) use `ldp_vc` with revocation and give up selective
disclosure; (b) keep SD-JWT, use short validity and check employment status
independently at attendance time, and track an upstream release for SD-JWT
status; (c) issue both during the pilot and compare wallet/verifier support.

Test Android/iOS presentation, wrong nonce/audience/holder, expiry, revocation,
status outage and lost-phone reissue. Record actual upstream contracts and any
gaps. This gate must pass before claiming that the credential stack is compatible.

## Phase 2 — attendance MVP

Build Laravel, SQL Server and React containers. Laravel owns the terminal-bound
attendance session and maps it to the upstream verifier request. Retrieve results
through the supported authenticated integration, recheck employee eligibility and
consume the session atomically with event insertion. Add role permissions, shifts,
leave, corrections, timesheets, reporting and manual fallback.

Development MVP built and verified on 9 December 2026 (`scripts/test-attendance.py`,
39 checks with a synthetic software wallet; see the README):

- [x] Containers: `attendance-db` (SQL Server 2022 Developer), `attendance-api`
  (Laravel 12, PHP 8.4 FPM), `attendance-web` (React); loopback gateway only.
- [x] Terminal-bound 60 s sessions; kiosk device tokens (hashed); QR carries no
  employee data; result retrieved from Inji Verify on the internal network.
- [x] Independent presentation policy: pinned issuer key (issuer DID), holder binding
  (KB-JWT), nonce, audience, expiry, disclosure digests, then active employment.
  Replay, wrong audience, forged issuer, inactive officer and wallet decline are refused.
- [x] Atomic, exactly-once session consumption; duplicate-punch window; per-officer lock.
- [x] Officer, supervisor (department), HR, admin and auditor roles; corrections with
  separate approval and void/add records; manual entries; leave and duty; reports and
  CSV export; terminals, sites and accounts; redacted audit trail.
- [ ] Real-device test with SIG Trust Wallet (Inji Wallet SD-JWT presentation).
- [ ] Timesheet approval, public holidays, overnight shifts, shift assignment UI.
- [ ] OIDC sign-in, managed-device kiosk identity (mTLS), least-privilege SQL login.
- [ ] Revocation/status (depends on the Phase 1C format decision).

Deviation from plan section 9: Inji Verify cannot push results, so the API pulls
`/vp-result` instead of receiving `POST /internal/v1/verification-results`.
That endpoint is now refused on the public verifier hostname.

## Phases 3–5

Pilot with parallel manual reconciliation, recovery drills and measured acceptance
targets; evaluate contactless separately; then implement approved enterprise
exports and operational handover. Keep the original plan's approval gates.
