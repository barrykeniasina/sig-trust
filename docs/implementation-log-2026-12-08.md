# SIG Digital Trust — implementation log

**Date:** 8 December 2026 (Pacific/Guadalcanal)  
**Workspace:** `/home/admbkeni/sig-digital-trust`  
**Scope:** Phase 0 technical preparation and Phase 1A local Docker baseline  
**Outcome:** Five local services healthy; credential issuance, wallet interoperability and public access remain pending.

## 1. Planning and environment

Copied `SIG_Digital_Trust_Implementation_Plan.md` from the Windows Downloads
folder into the workspace and reviewed the complete plan.

Retained the original Phases 0–5 and divided the proof of concept into:

- **1A:** Docker infrastructure and phone-access preparation.
- **1B:** Employee credential issuance.
- **1C:** Presentation, revocation and credential lifecycle testing.

Confirmed Docker Desktop access from WSL. The initial sandbox could not access
the Docker socket or resolve GitHub; permitted elevated tool execution allowed
Docker inspection and repository downloads.

| Item | Observed value |
| --- | --- |
| Architecture | Linux/amd64 under Windows/WSL |
| Docker Desktop | 4.92.0 |
| Docker Engine | 29.8.0 |
| Docker Compose | 5.5.1 |
| Docker capacity | 16 CPUs; approximately 16 GB RAM |
| Workspace disk space | Approximately 700 GB available at inspection |

Inspected existing containers and published ports. Created a separate Compose
project named `sig-digital-trust`, with its own network and volumes. Existing
application containers were not changed.

## 2. Repositories and packages

Downloaded these upstream source releases into `upstream/`:

| Repository | Tag | Commit |
| --- | --- | --- |
| `inji/inji-certify` | `v0.14.0` | `e54539a89616f64dc90e8f6797db9e66d826d97d` |
| `inji/inji-verify` | `v0.18.2` | `f3f7c757b41bc5d35e2914f57e33f3b47cb18364` |
| `inji/inji-wallet` | `v0.22.1` | `2b37c058a9ae10216e099dce78fbda57069d41ef` |

Recorded these in [sources.lock.json](../sources.lock.json). The fetch script
checks immutable commits and refuses to reset a checkout at an unexpected commit.
Upstream source was not modified. These releases form a candidate combination;
end-to-end compatibility has not yet been established.

The checked-out root licence files identify Certify and Verify as MPL-2.0 and
Wallet as MIT. Bundled dependency and distribution review remains outstanding.

Used distributed container images rather than installing Java/Maven or Node
packages on the WSL host. Certify's image includes the mock CSV data-provider
plugin. The wallet repository was downloaded but its mobile app was not built.

## 3. Docker services

| Service | Image tag | Role |
| --- | --- | --- |
| `database` | `postgres:15-bookworm` | Separate `inji_certify` and `inji_verify` databases |
| `certify` | `injistack/inji-certify-with-plugins:0.14.0` | Credential issuer |
| `verify-service` | `injistack/inji-verify-service:0.18.2` | Presentation verification backend |
| `verify-ui` | `injistack/inji-verify-ui:0.18.2` | Upstream verifier interface |
| `gateway` | `nginx:stable-alpine` | Local HTTPS routing |

All five images were pulled and pinned to registry digests in
[images.lock.yaml](../deploy/compose/images.lock.yaml). The Compose wrapper loads
these digest overrides automatically.

The gateway publishes only **127.0.0.1:9443**, accessible locally at
**https://localhost:9443**. Databases and raw application ports are not published.
Configured health checks and bounded Docker log rotation.

PostgreSQL 15 follows Certify's upstream example. Verify's example uses version
13; the shared PostgreSQL 15 baseline successfully initialised its schema and
accepted both application connections. Full functional compatibility still needs
the later presentation tests.

## 4. Configuration and generated development material

- Created a repeatable bootstrap script that generates passwords, a local HTTPS
  certificate and an Ed25519 verifier signing key. Existing material is preserved
  on subsequent runs.
- Excluded `.env`, `.local/` and downloaded `upstream/` checkouts from Git tracking.
  Secret values and private keys are not recorded in this log.
- Persisted PostgreSQL data and issuer keys in project-scoped named volumes.
  The verifier key is mounted from `.local/keys/verify.p12`.
- Replaced the farmer registry with two clearly synthetic employee records:
  one active and one inactive.
- Removed the upstream farmer credential seed. No SIG employee credential
  configuration or issuance was created during this work.
- Replaced the verifier's demo presentation configuration with empty claims and
  web-wallet lists pending the employee credential decision.
- Pointed development issuer/authorization metadata locally. This is a placeholder
  for the chosen issuance flow, not completed employee authentication.
- Restricted issuer actuator exposure to health and information, with environment
  values hidden.
- Added Docker DNS resolution to Nginx so routing can follow replacement containers.

This local baseline still exposes development management APIs through its
loopback gateway and uses a database administrative account. Public phone access
requires restricted routes; UAT requires separate service database roles and the
other controls in the implementation plan.

## 5. Issues found and resolved

| Issue | Resolution |
| --- | --- |
| Bundled mock plugin required configuration beyond the CSV settings | Added its verification-method and unused identity-source placeholders so the plugin could initialise. |
| Issuer health endpoint returned an authentication error in an HTTP 200 response | Added explicit health paths to the permitted routes and checked the JSON `status`, rather than relying on HTTP status alone. |
| Issuer metadata used the base issuer URL | Corrected the smoke check to match the actual `credential_issuer` contract. |
| Verifier DID endpoint differed from the initial assumption | Used the release's `/v1/verify/did.json` endpoint, confirmed from its controller. |
| Issuer signing keys did not survive the initial container replacement | The image runs from `/home/inji`, while the example assumes `/home/mosip`. Set an absolute keystore path inside the mounted persistent volume. |

For the key-path repair, confirmed that no credential configuration or ledger
entries existed, stopped Certify, and cleared only the newly generated development
`key_alias` and `key_store` rows. Certify then regenerated keys in the correct
volume. No issued employee credentials existed or were affected.

## 6. Verification performed

The final service status reported all five containers **healthy**.

The HTTPS smoke checks used the generated certificate explicitly as a trust
anchor and passed for:

| Endpoint | Verified result |
| --- | --- |
| `/healthz` | Gateway HTTP 200 |
| `/v1/certify/actuator/health` | HTTP 200 and `status: UP` |
| `/v1/verify/actuator/health` | HTTP 200 and `status: UP` |
| `/.well-known/openid-credential-issuer` | Expected local issuer metadata |
| `/v1/verify/did.json` | Expected verifier DID |
| `/` | Verifier UI HTML returned successfully |

Also completed:

- Compose configuration validation.
- Python compilation and shell syntax checks.
- Repeat bootstrap execution without replacing secrets or keys.
- Nginx configuration validation and reload.
- Issuer, verifier and gateway container recreation followed by successful checks.
- Confirmation that the issuer keystore checksum and nine key-alias records
  remained unchanged after the corrected recreation.

The UI check confirms delivery of HTML, not a completed browser or mobile user
journey. These results establish local infrastructure readiness, not credential
interoperability, security acceptance, backup recovery or production readiness.

## 7. Cloudflare findings and proposed access

The user identified `support-si.quest` as an available domain and
`si-civilreg.support-si.quest` as an existing application.

Inspected the existing WSL Cloudflare configuration. It already contains routes
for the civil-registration application and its `certify.support-si.quest` and
`verify.support-si.quest` services. Cloudflared 2026.11.2 is installed. No WSL
cloudflared process was found at inspection; this does not establish whether a
connector runs elsewhere.

Proposed separate SIG hostnames:

- `trust-issuer.support-si.quest`
- `trust-verify.support-si.quest`

No DNS records, existing tunnel routes, Windows firewall settings or certificate
trust stores were changed. See [the Cloudflare plan](cloudflare-plan.md) for the
remaining routing, identifier, HTTPS and public endpoint checks.

## 8. Files and operating commands

| File or directory | Purpose |
| --- | --- |
| [README.md](../README.md) | Setup and daily operations |
| [sources.lock.json](../sources.lock.json) | Immutable upstream source references |
| [deploy/compose/compose.yaml](../deploy/compose/compose.yaml) | Five-service Docker definition |
| [deploy/compose/images.lock.yaml](../deploy/compose/images.lock.yaml) | Image digest pins |
| `deploy/config/` | Database bootstrap, issuer configuration and synthetic registry |
| [deploy/nginx/default.conf](../deploy/nginx/default.conf) | HTTPS proxy configuration |
| [scripts/bootstrap.py](../scripts/bootstrap.py) | Local secret and key generation |
| [scripts/fetch-upstream.py](../scripts/fetch-upstream.py) | Fetch and verify source commits |
| [scripts/compose.sh](../scripts/compose.sh) | Consistent Compose invocation |
| [scripts/check-stack.py](../scripts/check-stack.py) | HTTPS readiness checks |
| [docs/dependencies.md](dependencies.md) | Dependency choices and limitations |
| [docs/implementation-status.md](implementation-status.md) | Phase checklist |

Run from the workspace:

```bash
scripts/compose.sh up -d
scripts/compose.sh ps
python3 scripts/check-stack.py --wait 45
scripts/compose.sh logs --tail 100 certify verify-service
```

To stop services while preserving data:

```bash
scripts/compose.sh stop
```

`scripts/compose.sh down` also preserves named volumes. Removing volumes loses
database and issuer-key state. Keep `.env`, verifier keys and issuer-key storage
consistent with the database. The browser needs trust configured for the local
certificate; no system-wide trust installation was performed.

## 9. Next milestones

1. Complete Phase 1A phone access through dedicated Cloudflare routes, with public
   management endpoints blocked and issuer/verifier URLs and DIDs aligned.
2. Select and configure the approved identity provider or controlled test issuance
   flow; resolve required wallet backend dependencies such as Mimoto.
3. In Phase 1B, define and issue a minimal holder-bound employee credential using
   synthetic data. Choose the format based on release-specific evidence.
4. In Phase 1C, test Android/iOS presentation, expiry, revocation, status outages,
   incorrect holder/nonce/audience, and phone replacement.
5. Begin Phase 2 Laravel, SQL Server and React attendance implementation after
   the credential compatibility gate passes.

Mimoto, Inji Web, SQL Server and the attendance application were not deployed in
this batch. Governance and HR approvals from the original plan remain required.

## 10. Phase 1B — development employee issuance (later on 8 December 2026)

Selected the OpenID4VCI pre-authorized code flow as the controlled test issuance
flow, confirmed against the Certify v0.14.0 source, not only its README.

Changes:

- `deploy/config/certify-sig-dev.properties`: switched the data provider to
  `PreAuthDataProviderPlugin`; JWKS read from the container's own port; corrected
  pre-auth expiry property names (default 300 s, maximum 900 s); added the missing
  `credentialOfferCache`; one-year development validity.
- `deploy/config/credentials/`: `SIGEmployeeCredential_sd_jwt_dev` (`vc+sd-jwt`,
  ES256) and its Velocity template with five selectively disclosable claims.
- `deploy/config/employees.csv`: added organisation and division columns; still
  two synthetic records (one active, one inactive).
- `deploy/nginx/default.conf`: root route for authorization-server metadata.
- `scripts/siglib.py` (shared helpers and registry adapter),
  `scripts/configure-issuer.py`, `scripts/issue-offer.py`, `scripts/test-issuance.py`.

Certify and the gateway were recreated; named volumes, keys and database were
preserved. The credential configuration was registered through the loopback API.

Issues found and resolved:

| Issue | Resolution |
| --- | --- |
| Offer creation failed: `credentialOfferCache not available` | Added the cache to `mosip.certify.cache.names`. |
| SD-JWT configuration rejected with a crypto suite set | Removed `signatureCryptoSuite`; the validator requires it to be absent for SD-JWT. |
| `$_esc.json` not rendered | The bundled EscapeTool has no `json`; used `$_esc.java`, and added a test for quotes, backslashes and non-ASCII names. |
| Upstream pre-auth expiry properties ignored | Used the `pre-auth.*` names that `PreAuthorizedCodeService` reads. |

Verification: `scripts/check-stack.py` passed after recreation, and
`scripts/test-issuance.py` passed all checks (see
[implementation status](implementation-status.md)). Each test run issues two credentials
to synthetic software holders; the ledger contains opaque IDs only.

Not done: phone/Inji Wallet issuance, protected management APIs, OIDC sign-in,
revocation. SD-JWT revocation is not supported by this Certify release; the format
decision is recorded under Phase 1C.

## 11. Phase 1A phone access through Cloudflare (later on 8 December 2026)

The OpenCRVS tunnel configuration had changed since the morning inspection: it now
also routes `certify.` and `verify.support-si.quest` for that demo, and its connector
was stopped. To avoid bringing that demo online or editing its configuration,
SIG uses a **separate tunnel** (`sig-digital-trust`).

- `.env`: issuer/verifier URLs and new DID variables set to the public hostnames
  (previous values saved in `.local/env.backup-before-public`). Compose, Certify
  properties and the credential definition now read these instead of hard-coded
  localhost values.
- Gateway: loopback HTTP listeners 9080 (issuer allowlist) and 9081 (verifier,
  docs/actuator blocked). Tunnel ingress repeats the same path policy.
- `deploy/cloudflared/config.yml`, `scripts/tunnel.sh`; `check-stack.py --public`.
- DNS: two CNAMEs added under an existing proxied wildcard (wildcard unchanged).

| Issue | Resolution |
| --- | --- |
| nginx rejected an unquoted `{36}` regex quantifier | Quoted the location regex; validated with `nginx -t` before recreation. |
| `tunnel route dns` pointed both new records at the OpenCRVS tunnel (ID taken from `~/.cloudflared/config.yml`) | Re-pointed only those two records with `--overwrite-dns` and the SIG tunnel ID. The OpenCRVS tunnel was not running and has no rules for these names, so nothing was served through it. |
| Cloudflare error 1010 for the Python user agent | Scripts send a neutral user agent; okhttp/CFNetwork/browser user agents were confirmed allowed. |

Verification: local and `--public` smoke checks passed, including refusal of
management, actuator and API-doc paths on both hostnames. `test-issuance.py` passed
with every wallet call going through the public issuer hostname. Real-device Inji
Wallet testing has not been done.

## 12. SIG Trust branding (later on 8 December 2026)

Copied `sig-trust-1.png` from the Windows Downloads folder to `branding/`.
`scripts/build-branding.py` (run in a throwaway Python container) generated the web
logo, favicons, issuer logo and a credential-card background in flag colours.

- Verifier UI: `DEFAULT_THEME=car_theme`, title "SIG Trust Verify (Development)", and a
  gateway-injected stylesheet that recolours gradients, icons and the scan line, and
  replaces the logo. Checked with headless Chrome screenshots (desktop and mobile).
- Inji Wallet card: logo, background image, white background and navy text in the
  credential configuration. Issuer display name: "SIG Trust Issuer (Development)".
- Public issuer allowlist extended to exactly the two card images (nginx and tunnel).

| Issue | Resolution |
| --- | --- |
| Nested logo in `issuer.display` stopped Certify starting | Reverted to flat name/locale; logo is on the card display. |
| Logo selector also matched the "Home" menu link | Scoped to the link containing the logo SVG (`:has(> svg)`). |
| Cloudflare served a cached stylesheet for 4 hours | Injected link carries a content hash (`?v=`); branding TTLs shortened. |

`check-stack.py --public` and `test-issuance.py` passed afterwards. The phone card
appearance has not been seen in Inji Wallet yet; some upstream text (e.g. "with Inji
Verify", the MOSIP copyright notice) remains and the licence attribution should stay.

## 13. Issuer web app (later on 8 December 2026)

Added `issuer-portal` (Flask + gunicorn, `deploy/issuer-portal/`), served at
`https://localhost:9443/issuer/` only; both public listeners return 404 for
`/issuer/`, checked by `check-stack.py --public`.

- Operator sign-in (`ISSUER_PORTAL_PASSWORD`, generated by `bootstrap.py`), secure
  same-site session cookie, CSRF tokens on all forms, login throttling, strict CSP.
- Reads the registry; refuses inactive or incomplete records server-side; claims are
  never taken from the browser.
- Creates offers through Certify's internal API with a random 6-digit code; shows the
  QR code (segno), a hidden-by-default transaction code and an expiry countdown.
- JSON-lines audit log in a named volume: login/logout, offers created/refused/failed,
  without employee attributes.

Verified: wrong password and missing CSRF token rejected; inactive employee refused;
offer created and audited; the QR code in a headless-Chrome screenshot decoded to the
public offer URL; that offer was redeemed for a credential over the public hostname.
