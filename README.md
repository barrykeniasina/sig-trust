# SIG Digital Trust development environment

Windows/WSL2 + Docker Desktop development setup for the employee identity pilot.
The architecture and business requirements are in
[the implementation plan](SIG_Digital_Trust_Implementation_Plan.md).

## First setup

Run in WSL from this directory. Required host tools: Docker with Compose, Git,
Python 3, and OpenSSL. Java and Node are supplied by the service images; native
wallet builds are a separate milestone.

```bash
python3 scripts/fetch-upstream.py
python3 scripts/bootstrap.py
scripts/compose.sh config --quiet
scripts/compose.sh up -d
scripts/compose.sh ps
python3 scripts/check-stack.py --wait 45
```

Allow the Java services time to start before running the checks.
Open **https://localhost:9443** for the upstream Verify UI. It uses a generated
local certificate. The smoke check trusts that certificate explicitly; browsers
need local certificate trust configured. No employee presentation types are
enabled yet.

| Endpoint | Purpose |
| --- | --- |
| `/v1/certify/actuator/health` | Issuer health |
| `/v1/verify/actuator/health` | Verifier health |
| `/.well-known/openid-credential-issuer` | Issuer metadata |
| `/v1/verify/did.json` | Verifier public key |

## Issuer web app (operators)

Open **https://localhost:9443/issuer/** on this PC (never public). Sign in as `operator`
with `ISSUER_PORTAL_PASSWORD` from `.env`. The portal lists the registry, refuses
inactive employees, creates single-use offers (5–15 minutes) and shows the QR code
with a hidden transaction code and a countdown. Activity is written to an audit log
(`scripts/compose.sh exec issuer-portal cat /data/audit.jsonl`); no claims are logged.
One shared operator login is a development measure: UAT needs SSO, issuance approval
and separated duties.

## SIG Workforce attendance web app (Phase 2)

See the [officer guide](docs/officer-guide/README.md) and [ICTS pilot implementation notes](docs/workforce-pilot.md).

Laravel 12 API (`apps/attendance-api`, PHP 8.4 FPM), SQL Server 2022 (Developer edition,
development only) and a React web app (`apps/attendance-web`). Loopback gateway only;
both public listeners and the tunnel return 404 for `/attendance`.

| URL | Who |
| --- | --- |
| https://localhost:9443/attendance/ | Officers, supervisors, HR, administrators, auditors |
| https://localhost:9443/attendance/kiosk | Office kiosk (tablet browser) |

Development accounts (passwords in `.env`): `admin` (`ATTENDANCE_ADMIN_PASSWORD`);
`officer1` (linked to SIG-TEST-001), `supervisor1` (TEST Registry Office), `hr1` (TEST
Ministry of Demonstration), `auditor1` (all `ATTENDANCE_DEMO_PASSWORD`). Synthetic data stays
in the two TEST ministries: "TEST Ministry of Demonstration" (the registry file's test
officers and the development accounts) and "TEST Ministry of Testing" (the automated tests),
so the real ministries hold only real staff. The kiosk asks once for a terminal token:
use `ATTENDANCE_DEV_TERMINAL_TOKEN`, or register a terminal under Administration.

Clock-in: the officer taps IN or OUT, scans the 60-second QR (`openid4vp://`, signed
request from Inji Verify) with SIG Identity and consents. The API retrieves the
result from Inji Verify on the internal network, then **re-verifies the presentation
itself**: issuer key pinned to the issuer DID, holder key binding, session nonce,
audience, expiry, disclosures, then current employment in the registry. It consumes
the session and inserts the event in one transaction. Inji Verify v0.18.2 accepts
replayed SD-JWT presentations, a wrong audience and credentials signed by any embedded
certificate; `scripts/test-attendance.py` shows that the attendance API refuses them.

```bash
python3 scripts/test-attendance.py   # software wallet end to end, plus refusal cases
python3 scripts/test-identity.py     # self-registration to clock-in, Entra ID self-test
python3 scripts/test-org-schedules.py  # organisation tree, schedules, holidays, supervisor scope
python3 scripts/test-leave.py          # leave balances, requests, supervisor and HR approvals
python3 scripts/test-permissions-payroll.py  # roles, module permissions, payroll headcount check
```

Roles and permissions (Administration → Roles; C = create, R = read, U = update, D = delete).
The **Administrator** (the `admin` account; role code `super_admin`) has full access: everything
HR does, in every ministry, plus the system-wide settings. The Administrator creates the HR
officers of each ministry, division and unit (Organisation → choose the unit → **Add HR
officer**). HR officers and ministry administrators work within the ministry, division or
unit assigned to their account (and everything below it). New
staff with no unit appear under Organisation → "New staff, not placed"; HR places them in a
unit of their organisation, and from then on only that organisation sees them.

Nothing is deleted for good except purged photos: removed holidays, payroll lists and roles
go to Administration → **Deleted items** and can be restored; people, accounts, cards, leave
and units are marked removed, disabled, cancelled or inactive.

| Module | Officer (own) | Supervisor (team) | HR officer (organisation) | Ministry administrator (organisation) | Administrator (all) | Auditor (all) |
| --- | --- | --- | --- | --- | --- | --- |
| My attendance and leave | CR | CR | CR | CR | CR | CR |
| Reports | | R | R | R | R | R |
| Attendance review (corrections, manual entries) | | CRU | CRU | | CRU | |
| Leave approval (supervisor step) | | RU | RU | R | RU | |
| Leave administration (HR step, balances) | | | CRUD | R | CRUD | R |
| People | | | CRUD | CRUD | CRUD | |
| Registrations | | | RU | RU | RU | |
| Organisation (ministries: Administrator only) | | | CRU | CRU | CRU | |
| Schedules, holidays and leave types | | | R | R | CRUD | |
| Payroll headcount check | | | CRUD | R | CRUD | R |
| Kiosks and sites | | | | | CRU | |
| Accounts (ministry administrators: officer and supervisor accounts only) | | | | CRU | CRU | |
| Roles | | | | | CRUD | |
| Audit log | | | | | R | R |

Two-person rules stay in place whatever the permissions: nobody approves their own
correction, leave or payroll line, and the same person cannot give both leave decisions.

Officers get into the system in three ways (details in
[docs/identity-and-onboarding.md](docs/identity-and-onboarding.md)):

| Source | How | Account | Wallet credential |
| --- | --- | --- | --- |
| HR registry | `deploy/config/employees.csv`, synced at API start | Created by an administrator | HR issues it (People & credentials) or self-service |
| Entra ID | Graph sync (button or `php artisan sig:entra-sync`) and on first Microsoft sign-in | Created on first "Sign in with Microsoft" | Self-service on My attendance, or HR |
| Self-registration | "Request an account" on the sign-in page | Created when HR or an administrator approves | Self-service, or HR |

Precedence: registry over Entra ID over self-registration. Entra ID is off until
`ENTRA_TENANT_ID`, `ENTRA_CLIENT_ID` and `ENTRA_CLIENT_SECRET` are set in `.env`.

Implemented: kiosk sessions, duplicate-punch guard, daily summaries (pairing, lateness
against each person's work schedule, overnight shifts, public holidays, missing punches;
"no record" never means absent), organisation structure (units, positions, supervisors), leave balances and approvals,
officer view, corrections (supervisor/HR approval; originals never changed), manual
entries, leave and duty, reports with CSV export, terminals, sites, accounts, audit
trail, self-registration, Entra ID sign-in and directory sync, credential issuance from
the attendance app. Not yet: timesheet approval, acting supervisors, MFA for local accounts, managed-device kiosk identity, least-privilege SQL login.
The registry is synchronised from `deploy/config/employees.csv` when the API starts.
Optional registry column `positionTitle` fills the position; Entra ID fills it from
`jobTitle`. A person's unit is changed in the registry or Entra ID when it comes from there.

## Development issuance (Phase 1B)

```bash
python3 scripts/configure-issuer.py          # register/update the employee credential
python3 scripts/test-issuance.py             # end-to-end issuance checks (software holder)
python3 scripts/issue-offer.py SIG-TEST-001  # operator: offer URI + transaction code
```

`configure-issuer.py` is idempotent; run it after changing
`deploy/config/credentials/`. Offers are single use and short-lived and are
lost when Certify restarts. Treat an offer URI and its transaction code as bearer
secrets: deliver them through separate channels and never paste them into online
tools. Only synthetic registry records may be used until the governance approvals
in the plan are complete.

## Phone testing (public hostnames)

```bash
scripts/tunnel.sh start                       # dedicated SIG tunnel; not a system service
python3 scripts/check-stack.py --public       # allowed and refused public paths
python3 scripts/issue-offer.py SIG-TEST-001 --qr
```

Scan the QR code with Inji Wallet and enter the transaction code when prompted.
Only wallet- and verifier-facing paths are public; issuance management stays on
`https://localhost:9443`. See [the Cloudflare notes](docs/cloudflare-plan.md).
`scripts/tunnel.sh stop` takes the hostnames offline (Cloudflare then returns an error).

## SIG Trust branding

Source logo: `branding/st-logo.png`. Generated assets are in `deploy/branding/`; the build also copies the logo and favicon
to `apps/attendance-web/public/` for every attendance screen, including the kiosk.
Rebuild `attendance-web` and the wallet APK after regenerating images.

- **Verifier web app:** the upstream UI runs with `DEFAULT_THEME=car_theme`. The gateway
  injects `deploy/branding/web/sig-theme.css`, which recolours that theme in Solomon
  Islands colours and replaces the logo and favicons. No upstream fork.
- **Phone:** Inji Wallet draws the credential card from the issuer metadata: the SIG
  Trust logo, `card-background.png`, white background and navy text
  (`deploy/config/credentials/sig-employee-sd-jwt.json`). The wallet app's own
  colours, icon and splash screen come from the SIG wallet build (`scripts/build-wallet-apk.sh`).

```bash
scripts/build-branding.sh         # regenerate images from the logo, then apply
scripts/build-branding.sh --css   # after editing sig-theme.css only
python3 scripts/configure-issuer.py   # after changing the card display
```

The CSS targets the pinned UI build; recheck after upgrading the Verify UI image.
The card design uses flag colours only, not the national flag or coat of arms.

## Routine operations

```bash
scripts/compose.sh logs --tail 100 certify verify-service
scripts/compose.sh stop
scripts/compose.sh start
scripts/compose.sh down
```

`down` preserves named database and issuer-key volumes. Removing volumes loses
credentials, signing keys and database state. Keep `.env`, `.local/keys`, and the
issuer-key volume together with database backups; bootstrap never rotates them.
Do not delete `.env` while keeping an existing database: its password must match.

## Scope and boundaries

This is a **local infrastructure baseline**, not an interoperable employee wallet
deployment or production configuration. Ports 9443 (local HTTPS, including management APIs), 9080 and 9081 (public-path
HTTP origins for the tunnel) are published on loopback only.
Upstream issuer management APIs remain available locally for development.
The local database uses its administrative account for bootstrap and services;
separate service roles and protected management routes are required before UAT.

Certify acts as its own authorization server for the pre-authorized code flow.
There is no employee sign-in yet, and no shared MOSIP demo identity provider is
used. The registry contains two clearly synthetic records (one active, one
inactive). The offer and credential-configuration APIs are unauthenticated
upstream and must stay on loopback.

SIG Identity (Inji Wallet v0.22.1, React Native, SIG branding) is built by
`scripts/build-wallet-apk.sh` into `dist/` (Android, development-signed). It does not use
MOSIP's servers: its settings server (`MIMOTO_HOST`) is `https://trust-issuer.support-si.quest`,
where the gateway serves the three settings files the wallet needs from
[deploy/wallet-config/](deploy/wallet-config/README.md). "+" (add card) opens "Scan QR code"
for credential offers; there is no issuer list (no authorization-code flow). Telemetry is
disabled upstream in v0.22.1. The Phase 2
attendance MVP (SQL Server, Laravel, React) is described above.

Issuer and verifier identifiers and DIDs are set in `.env` and must match the public
hostnames. Changing only a URL is insufficient: recreate the services and rerun
`scripts/configure-issuer.py`. No LAN firewall or Windows network changes were made.

See [phase status and next steps](docs/implementation-status.md) and
[dependency decisions](docs/dependencies.md).
The proposed domain setup is in [the Cloudflare plan](docs/cloudflare-plan.md).
Work completed on 8 December 2026 is recorded in the
[implementation log](docs/implementation-log-2026-12-08.md); Phase 2 and the wallet
build on 9 December are in [the next log](docs/implementation-log-2026-12-09.md).
