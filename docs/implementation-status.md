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
- [x] Organisation structure and work schedules (11 December 2026,
  `scripts/test-org-schedules.py`, 46 checks): units in a tree (ministry > division >
  unit) with a province and a default schedule; each person's unit, position, supervisor
  and own schedule (from a date); supervisors see the units below theirs and everyone who
  reports to them; schedules with working days, unpaid break, grace and overnight hours;
  national and provincial public holidays; reports expect people only on their working
  days, show scheduled time, and flag work on days off without making it an exception.
- [x] Leave balances and approvals (11 December 2026, `scripts/test-leave.py`, 52
  checks): leave types (balance, days a year, carry-over limit, HR approval); yearly
  entitlements per person with adjustments; requests counted in working days of the
  person's own schedule; supervisor then HR approval (straight to HR when no supervisor
  account covers the person; HR may stand in, a second HR officer then decides);
  approval writes the leave record the reports use; cancellation gives days back;
  year-end carry-over. No entitlements are assumed: HR enters them from the General Orders.
- [x] Roles and module permissions (11 December 2026, `scripts/test-permissions-payroll.py`):
  each account has one role; each role has a scope (own records, team, everyone) and
  create/read/update/delete on each of 14 modules, edited under Administration → Roles.
  Built-in roles: officer, supervisor, HR, administrator, auditor (matrix in the README).
  Custom roles can be added. The administrator role cannot lose user and role management;
  nobody changes their own role; a role change signs the person out. Every route checks
  the module permission; the web app hides what the role cannot use.
- [x] Organisation scope (11 December 2026, all test scripts): HR and administrators work
  within the ministry, division or unit assigned to their account and everything below it
  (people, placements, registrations, leave, payroll runs, accounts). New staff with no unit
  are listed as "not placed" for HR to add to a unit of their organisation. The super
  administrator (the `admin` account) sees everything, keeps schedules, holidays, leave
  types, kiosks, roles and the audit trail, and alone gives HR and administrator roles.
  Payroll lines for staff of another organisation are flagged without their details.
- [x] Payroll headcount check (11 December 2026, same script): HR uploads the pay
  period's CSV (employee number, name, unit; pay columns are ignored and never stored)
  and the check lists duplicates, people not in the registry or no longer employed,
  name mismatches, people without attendance enrolment, no or low attendance on
  scheduled days (leave counted), and active staff missing from the payroll. HR records
  "explained" or "needs investigation" per line; findings export to CSV. The audit log
  holds counts only. Nobody reviews their own line.
- [x] Government organisation tree (11 December 2026): 24 ministries, 150 divisions and
  76 units from `Ministry.md` (copy in `apps/attendance-api/database/data/sig-organisation.md`),
  loaded once by the seeder; `php artisan org:import [file] [--dry-run]` re-applies an edited
  file (matches by name, never removes). Repeated names carry the ministry code, e.g.
  "Corporate Services (MAL)". The outline's [V]/[F]/[A] tags are not stored.
- [ ] Half days; leave crossing a year end (one request per year for now); email
  notifications; supporting documents (medical certificates).
- [x] Large ministries: lists of more than 500 employee numbers (reports, leave balances, the
  work calendar, unit staff lists) go to SQL Server as one JSON parameter unpacked with
  OPENJSON (`whereInList`), so the 2100-parameter limit no longer applies. Checked with 3,076
  numbers.
- [x] Supervisor from Entra ID (`manager`): set by the sync and on first sign-in, unless HR
  chose one in the app; officer accounts of managers become supervisor accounts
  (`ENTRA_MANAGERS_SUPERVISE`). Tested against a fake Graph (entra-selftest.php); not yet
  against a real tenant.
- [x] Soft delete: removing a public holiday, payroll staff list, custom role or planned
  schedule change only marks it deleted (`deleted_at`, `deleted_by`); Administration →
  **Deleted items** restores it (whoever may delete an item may restore it, within their
  scope). Everything else was already kept (people removed, accounts disabled, cards and
  leave cancelled, units inactive). Photos are purged for good on purpose. Role codes stay
  unique for good; names and holiday dates can be reused. Test: `scripts/test-soft-delete.py`.
- [x] Acting supervisors (Workflows → **Stand-ins**): a supervisor names a stand-in for the
  days they are away; HR and administrators can do it for supervisors in their organisation.
  The stand-in must work in the same ministry; at most 180 days; no overlapping periods. While
  in force, the stand-in sees the supervisor's team (not the supervisor) and has the
  supervisor's reports, corrections and photo checks, and leave approvals; decisions are
  audited with `acting_for`. Not passed on (a stand-in's stand-in does not inherit it).
  Cancelling ends it at once. Test: `scripts/test-acting.py`.
- [x] Solomon Islands public holidays seeded (`database/seeders/SolomonIslandsCalendar.php`):
  2026 as gazetted (Notice No. 805 of 2025, amended by Gazette No. 114 of 2026: Malaita
  18 November); 2027 marked "(provisional)" until the 2027 notice is gazetted (replace the
  names and add any days observed in lieu then). Optional schedule "Four-day week (Mon-Thu
  07:30-17:30)", assigned to nobody: there is no SIG-wide four-day week.
- [x] Absence reasons (Workflows → **Absence reasons**; module `absence`): why someone was
  away on working days with no clock-in (sick with or without a doctor's report, medical
  appointment, family emergency, official duty, transport or weather, other), for past days
  only (planned time away is leave), at most 31 days per reason, within the last 365 days,
  no overlaps. Officers give their own (also from "Give a reason" on My attendance);
  supervisors and HR record them for people in scope. Another supervisor or HR officer
  accepts or rejects (never their own, never one they recorded; rejecting needs a note).
  Accepted reasons show those days as "Explained absence". Documents: PNG or JPG only
  (checked from the content), up to 5 pages of 2 MB, shrunk in the browser and again on the
  server to at most 1600 pixels, saved as JPEG (camera metadata dropped), encrypted like
  staff photos; opening one is audited. Stand-ins inherit the module.
- [x] Lateness reasons (same page and module, type "Arrived late"): for one day flagged Late
  (first clock-in after start time plus grace); reasons: transport or weather, medical
  appointment, family emergency, official duty or a meeting elsewhere first, unwell, other.
  "Give a reason for being late" on late days in My attendance and Reports. An accepted reason
  turns the flag into "Late (reason accepted)", so the day no longer needs review; reports and
  the Director / PS summary count late arrivals and how many have an accepted reason.
- [x] Hours on screen and in the summary PDF are hours and minutes (7h 30m); percentages have
  2 decimal places. The CSV has decimal hours for spreadsheets (`worked_hours`,
  `scheduled_hours`, 2 decimal places), the same as hours and minutes (`worked`, `scheduled`),
  and an `absence_reason` column.
- [x] Summary for the Director / Permanent Secretary (Reports → **Summary for Director / PS**):
  one calendar year (to yesterday) for the user's scope or one unit: attendance rate,
  unexplained and explained absent days (by reason), leave and duty days, hours worked of
  expected, late arrivals, missing clock-outs, the rate by month, the units and staff with the
  most unexplained absent days; downloads as a one-page A4 PDF (dompdf). People count from the
  day they were added to the system (`employees.created_at`, backfilled from the audit trail
  and first clock-ins). Test: `scripts/test-absence.py`.
- [x] Bell notifications (header): whoever may decide is told when something is submitted
  (permission plus the person in their scope, stand-ins included; never the sender, never the
  person it is about), and the person it is about (and whoever sent it) is told the decision.
  Covers absence and lateness reasons, correction requests, leave (supervisor step, then HR;
  final decision; cancelled by HR), kiosk photo checks (one entry per reviewer with a count),
  self-registrations (approvers of that unit) and stand-ins (named or cancelled). Checked every
  minute and on each page change; opening one marks it read and goes to the page; read ones
  are removed after 90 days. Test: `scripts/test-notifications.py`.
- [x] Email copies of notifications through Microsoft 365 (Microsoft Graph sendMail, app-only,
  limited to one sender mailbox); off until configured, see `docs/email-notifications.md`.
- [x] Ministry administrators see and decide absence and lateness reasons (Read + Update).
- [x] Approved leave in the person's own Outlook calendar (all-day, Out of office, private;
  deleted when cancelled; Microsoft Graph, app-only, limited to staff mailboxes); off until
  configured, see `docs/outlook-calendar.md`. Test: `scripts/test-outlook.py`.
- [x] Rebranded as SIG TIME (logo, web app, PDF summary, emails, kiosk app; APK not rebuilt yet).
- [x] Laravel 12.77 (no open Composer security advisories).
- [ ] Timesheet approval; a stand-in named on the supervisor's own leave request.
- [ ] OIDC sign-in, managed-device kiosk identity (mTLS), least-privilege SQL login.
- [ ] Revocation/status (depends on the Phase 1C format decision).

Deviation from plan section 9: Inji Verify cannot push results, so the API pulls
`/vp-result` instead of receiving `POST /internal/v1/verification-results`.
That endpoint is now refused on the public verifier hostname.

## Phases 3–5

Pilot with parallel manual reconciliation, recovery drills and measured acceptance
targets; evaluate contactless separately; then implement approved enterprise
exports and operational handover. Keep the original plan's approval gates.
