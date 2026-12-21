# SIG Time attendance improvements and UAT release plan

**Status — A1 deployed to UAT in 1.1.14.** A2.1 is implemented for local verification. Live mailbox validation is pending. Start with staff holidays entered in Microsoft 365, then extend official duty and fieldwork.

Use [RELEASE-STEPS.md](../deploy/uat/RELEASE-STEPS.md) for commands and [SIG-TRUST-UAT.md](../deploy/uat/SIG-TRUST-UAT.md) for operations. The repository's [VERSION](../deploy/uat/VERSION) reads `1.1.15` for the A2.1 candidate. Confirm the installed version before assigning any new number. The IDs below describe work, not package versions.

## What to build on

- [Reports](../apps/attendance-web/src/pages/Reports.tsx) and the [daily](../apps/attendance-api/app/Services/Attendance/DailySummaryService.php) and [period](../apps/attendance-api/app/Services/Attendance/PeriodSummaryService.php) summaries already handle attendance evidence and exceptions. Reuse their calendar, permissions and calculations.
- [LeaveService](../apps/attendance-api/app/Services/Leave/LeaveService.php) handles requests, balances and carry-over. The [leave migration](../apps/attendance-api/database/migrations/2026_12_11_000003_leave_balances_and_requests.php) includes official duty and remote work. Extend those records without introducing a second approval system.
- [Email notifications](email-notifications.md) already complement the bell. [The tablet app](qr-card-face-check-and-offline-kiosk.md) already queues offline QR events. Test tablet behaviour separately from the browser kiosk and the offline server upgrade.

## Phase 1 — Daily attendance and follow-up

### A1 — Today dashboard

**First UAT package.** Add a Today view to attendance reporting. Use existing team and organisation access. Keep individual access on My Attendance. No new permissions, database tables or changes to historical scoring are planned for this release.

1. In `apps/attendance-api`, reuse the scoped daily report query for the local work date. Return totals and filtered rows for the same population. Apply department and site restrictions on the server before counting. Add a separate summary endpoint only if the existing response cannot support the view efficiently.
2. In `apps/attendance-web`, add clickable counts, division breakdown, site filter, last successful refresh time and a link to each permitted officer's day. Start with manual refresh and a proposed 60-second refresh while visible. Show stale data clearly if a refresh fails.
3. Separate scheduled officers into approved leave, approved duty, attended, shift not yet due and no record after the grace period. Count each person once. Show lateness, pending photo checks and incomplete records as overlapping flags. Surface conflicting evidence for review. List unscheduled activity separately.
4. Use the shift's starting date for overnight work. Do not flag a missing clock-out while a shift is still in progress. Keep computer evidence and automatic closing times visible. A missing record alone does not establish absence.
5. Show counts first. For any attendance rate, display its denominator, exclude approved leave and duty, and exclude shifts not yet due from the live rate. Show an unavailable rate when nobody is due. Label the live rate separately from completed-period statistics.

**Acceptance exercise** — Seed ten scheduled officers with one on leave, one on duty, five attended including one late, two due without records and one future shift. Expect ten distinct officers, one late flag and five of seven due officers attended. Drill into every count. Refresh after a kiosk event and confirm the officer moves once. Check that a supervisor cannot obtain another team's totals or names by changing a filter or URL.

Add `scripts/attendance/today-selftest.php` covering the above plus holidays, overnight shifts, rejected photos and an empty team. Compare completed days against Reports. Check desktop and phone layouts, failed refresh and response time with a representative ministry.

### A2 — Outlook calendar availability, staff holidays and official duty

**Goal.** An officer enters a personal holiday once in their own Microsoft 365 calendar. SIG Time picks it up for review. Officers who start in SIG Time can still select dates there and see approved leave in Outlook. Public holiday administration stays in Work schedules.

#### A2.1 — Read-only Outlook pilot (1.1.15 candidate)

**Today dashboard.** Add a Calendar column next to attendance. Show current status, local start and end, source and last successful sync. An officer may be both clocked in and busy. A meeting never creates a punch, excuses a missing record or proves participation. Show the inclusive date range for an all-day holiday and the time range for a meeting. Clear expired labels. Show unavailable or stale data when sync fails.

| Outlook evidence | Display to an authorised supervisor |
|---|---|
| Explicit holiday category | Holiday reported · dates · awaiting confirmation |
| Explicit leave category | Leave reported · dates · awaiting confirmation |
| Approved SIG Time leave covering the same dates | On leave · approved · dates, once |
| Out of office without a category | Out of office · dates or hours, with no inferred reason |
| Busy meeting | Busy · hours, with an optional shared activity name |
| Working elsewhere | Working elsewhere · hours |
| Private, personal, confidential or unknown sensitivity | Availability and time only, no classification from the subject |
| Free, cancelled or declined | No active flag |

**Activity names.** Default to generic labels. Allow an officer to opt in per event using a category such as `SIG Share Activity`. Only show a subject for a normal-sensitivity work event in scope, for example “Budget workshop”. Fetch the subject only after eligibility checks, recheck category and sensitivity with the response, and never persist it in history, logs or exports. Hide titles on stale data and after permission changes. For overlapping events show one officer with the relevant time ranges. Keep approved leave authoritative and flag conflicting activity for review.

1. **Recognise intent.** Agree a category such as `SIG Holiday` with pilot staff. An officer creates an all-day event, selects that category and sets Show as to Out of office. Ignore invitations organised by others and cancelled events. For untagged all-day Out of office, prompt only the officer to confirm holiday, duty or neither. Do not infer annual leave from a title, ordinary meeting or automatic email reply. Leave partial days for a later release.
2. **Show the dates.** Display tagged entries in My Leave with source Outlook and status Awaiting confirmation. On Today, show authorised supervisors a separate “Reported holiday · unconfirmed” indicator for dates covering today. Share only generic availability for untagged entries. Keep existing attendance evidence, totals, absence rules and balances unchanged until approval. Never count a second person for an overlapping indicator.
3. **Pick dates both ways.** Selecting a calendar range fills the form. Changing the form highlights the same dates. Show the inclusive dates, scheduled days and excluded days using the existing WorkCalendar. For a Monday–Friday holiday with Wednesday off, show five calendar days and four working days. An officer can dismiss a mistaken suggestion.

**Pilot implementation.** Keep inbound sync disabled by default. Start with named test mailboxes and confirm the permitted Microsoft 365 calendar access with ICT. Require an unambiguous Entra object ID for [the calendar reader](../apps/attendance-api/app/Services/Microsoft/CalendarPilot.php). The existing outbound email fallback does not apply. Read the primary calendar every 15 minutes for the previous 7 and next 90 days, including today. Show the last successful refresh. Use [Microsoft Graph calendarView](https://learn.microsoft.com/en-us/graph/api/user-list-calendarview?view=graph-rest-1.0) and [event fields](https://learn.microsoft.com/en-us/graph/api/resources/event?view=graph-rest-1.0). Follow all pages, handle recurring exceptions and convert the exclusive end to inclusive dates in Solomon Islands time.

For the scheduled scan request only identifiers, dates, category, sensitivity, availability, response status, all-day, organiser status and cancellation metadata. Store the recognised classification and minimum linkage fields. Exclude subjects, descriptions, locations, attendee lists and attachments from storage, logs and notifications. Use a temporary cache keyed by employee and verified mailbox, with separate event occurrences. Ignore events already created by SIG Time. Retry safely and retain the previous snapshot marked stale on an incomplete read. Never infer cancellation from a failed scan or an event leaving the date window.

#### A2.2 — Confirmation, approval and reconciliation (proposed 1.1.16)

- Let the officer confirm dates, select a leave type and submit through [LeaveService](../apps/attendance-api/app/Services/Leave/LeaveService.php). Check pending and approved overlaps, available days, schedule and scope. Link matching requests instead of submitting twice. Apply existing pending reservations and final approval rules. Only approved leave changes attendance to On leave.
- Preserve [existing outbound sync](outlook-calendar.md) for leave originating in SIG Time. For Outlook-origin requests, save the event link before approval creates the leave record. Suppress outbound creation and deletion for officer-owned events, including scheduled retries. Never overwrite a personal appointment. Record source and decisions in the audit trail.
- Before submission, update the suggestion when dates change or withdraw it on confirmed cancellation. After submission, flag changes for the officer and reviewer. Approved leave remains in force until the authorised amendment or cancellation completes. Show discrepancies separately from approved totals.
- If an employee is already on approved leave for those dates, show a single approved record. Preserve any clock-in for review. Keep manual submission available during an Outlook outage.

#### A2.3 — Official duty and fieldwork (proposed 1.1.17)

Offer a separate `SIG Official Duty` Outlook category and the same confirmation flow. For untagged events let officers choose duty instead of holiday. Defer group assignments, partial days and detailed duty exports to follow-up releases.


- Extend My Leave and the existing reviewer form with duty category, location, purpose and optional travel reference. Use existing duty types where possible. Add nullable fields only where needed so older records still open.
- Show approved duty separately from personal leave on Today, personal history and reports. Preserve the current treatment of duty in period statistics. Restrict purpose and documents to authorised reviewers.
- Test submission, approval, rejection, cancellation, overlapping dates and an existing clock-in on a duty day. Verify unchanged leave balances and no duplicate attendance. Test historical records after upgrading. Defer partial-day rules until HR defines them.

#### A2 release checks and decisions

- **HR** should confirm whether supervisors can see an explicitly tagged holiday before submission and whether annual leave is the default suggestion. Proposed default requires an officer to confirm before submission and normal approval before any balance deduction.
- **ICT** should confirm the pilot mailbox list, category names, calendar access, sync frequency and retention. Test whether staff already mark holidays Out of office before requiring a category. Verify actual calendar read access with a designated test mailbox independently of Entra sign-in access.
- **Offline tests** should use synthetic Graph responses for one-day and multi-day leave, public holidays, shift days off, recurring exceptions, partial days, unknown mailboxes, repeat sync, duplicate outbound events, conflicts, cancellations, access denial and interrupted pagination. Test a shared meeting renamed or made private, declined invitations, expiry and overlapping events. Include role checks and route tests. Verify disabling the importer leaves normal leave processing intact.
- **Connected UAT** should use two test officers in different teams and one supervisor. Check both directions, cross-team isolation, one calendar event per holiday, one approved deduction, cancellation and preservation of officer-owned events. Verify the integration can be switched off independently. Follow the release checklist below for each package.

### Remaining daily improvements

| ID | Deliverable | UAT acceptance |
|---|---|---|
| A3 | My Attendance calendar with text labels, daily evidence and links to corrections or explanations | Month totals match the existing table. Selecting an overnight shift opens the correct day. |
| A4 | My Approvals queue combining leave, duty, corrections, explanations and photo reviews | Counts match source pages. Acting access expires on time. A second reviewer cannot decide an already resolved request. |
| A5 | Shift-aware reminders through the bell and optional email | Run a scheduled command twice with test recipients. Send once per trigger, suppress resolved cases, holidays, leave and duty, and verify delivery can be disabled. Document the scheduler in UAT operations. |

## Phase 2 — HR and payroll review

| ID | Deliverable | UAT acceptance |
|---|---|---|
| B1 | Distinguish recorded, corrected, computer-derived and automatic times in daily views, PDF and CSV | Mixed evidence stays identifiable. Unknown departures do not become zero hours or lower existing performance bands. |
| B2 | Early departure and extended break review using paired events and agreed grace periods | Test split shifts, overnight work, approved departures and missing events. Flag only when evidence supports the calculation. |
| B3 | Leave balance reconciliation, pending commitments and team coverage calendar | Reconcile opening balances, carry-over, pending, approved and cancelled days across year-end. Hide private reasons from colleagues. |
| B4 | Overtime requests and time off in lieu | Require approval before credit. Test weekends, holidays, duplicate submissions and reversals. Extra time alone earns no automatic credit. |
| B5 | Fortnightly certification alongside the existing payroll headcount check | Reconcile evidence and unresolved items, certify by supervisor, verify by HR, lock and export. Test all write paths against a locked period. Record who reopened it and why. |

Run B5 in parallel with the existing manual review for one full fortnight. Reconcile discrepancies before relying on the export. Direct payroll writes and automatic deductions are outside this proposal.

## Phase 3 — Provincial operation and management reports

| ID | Deliverable | UAT acceptance |
|---|---|---|
| C1 | Kiosk health view with last contact, last sync, last reported queue size and device issues | Disconnect a tablet. Show stale status and distinguish unknown queue size from zero. Restrict device details to authorised staff. |
| C2 | Offline QR reliability pilot at one site | Disconnect, scan, restart, reconnect and retry sync. Verify each event appears once with its original time. Check rejected cards, clock drift and pending reviews. |
| C3 | Authorised cross-office attendance with home office, actual site and duty reference | A visiting officer appears once in home totals. The host office gains no wider access to personal history. |
| C4 | Ministry and division trends with staffing coverage and evidence breakdown | Reconcile filters and exports with period summaries. Verify role boundaries and separate estimated hours from recorded hours. |

For tablet changes, record the app build separately, test the existing tablet against the new API first, then pilot the new app with pending offline events preserved. The server upgrade test does not validate device upgrades.

## Decisions before enabling affected features

| Owner | Decision | Proposed starting point |
|---|---|---|
| HR and ministry leads | Who may compare ministries? | Keep current organisational scope. No new central access in A1. |
| HR | Retrospective duty, partial days, grace periods and reminder timing | Use existing approvals and schedules. Leave new automatic rules disabled until agreed. |
| HR and payroll | Fortnight dates, overtime rates, exceptions that block certification and reopening authority | Pilot review and export only. |
| ICT and HR | Permitted host sites and personal mobile clock-ins | Pilot registered kiosks only. Treat personal devices as a separate decision. |

## Release checklist for every UAT package

Follow the eight steps in [the release guide](../deploy/uat/RELEASE-STEPS.md). Use one small tested change per update where practical. Build A2 from the confirmed installed version, including any fixes. Release numbers above are provisional.

1. **Prepare on WSL.** Check the running attendance API image on `sig-icttimeapp1` as `timetrack`. Choose an unused version, update `deploy/uat/VERSION` and document features in section 9 and the release in section 19 of the UAT manual. Add a `scripts/attendance/*-selftest.php` for each new function and update `routes-selftest.php` for every changed route. Prefer additive migrations and verify older records survive.
2. **Check locally.** Run the web TypeScript check, Bash syntax check and Git review from step 2. Lint changed PHP files and exercise the changed screens with each affected role.
3. **Build online.** Run `python3 deploy/uat/build-package.py --update-from <installed-version>` from the repository root, substituting the confirmed version. Keep the update tar and checksum in `deploy/uat/dist/`. Rebuild and repeat testing after any code change.
4. **Rehearse offline on the laptop.** Retain the original 1.1.1 offline package and every update from 1.1.6 onward. Follow step 4 with the current `uat.sh`, all updates in order and the candidate last. Check every self-test, version and status. Save the log and remove the test container before another run. **Do not copy until the final line reads `RESULT: PASSED (<new-version>)` with the candidate number.**
5. **Commit and push.** Review the diff and include only the tested release files. Exclude packages, secrets, runtime data and staff information.
6. **Transfer.** Use the guide's `rsync -P` command as `timetrack` to copy both files to `/var/tmp/` on `192.168.4.87`. Run `sha256sum -c` there. Stop unless it returns `OK`.
7. **Install outside clock-in and clock-out peaks.** Switch to `sigtrust` and check `/opt/sigtrust/sig-trust-uat/VERSION` against the package base. Stop on a mismatch. Install any missing updates in order. Use the guide's chained backup, extract and start command. Confirm backup success and `All checks passed`. Keep the existing environment, certificates, runtime and backups.
8. **Verify and record.** Check `cat VERSION` and `./uat.sh status`. At [SIG Time UAT](https://sigtime-uat.sig.gov.sb), test Microsoft and local login, today's report, administrator functionality, officer isolation and a kiosk clock-in. Run the release-specific acceptance exercise above. Secure the backup off-server because it contains records and keys. Retain the last two updates in `/var/tmp/` and the full laptop archive.

### If verification fails

Pause the next release. Check gateway and attendance API logs using the guide. Record the fault without staff details or secrets. Prefer a corrected, newly numbered update through the same offline test. The guide marks restoration as untested and warns that it removes all records since backup, including clock-ins. Rehearse it in the disposable test environment first and assess how to recover intervening records before any server restore.

### UAT evidence to keep per release

| Work ID | Installed → new version | Commit and checksum | Offline log and result | Backup reference | Browser, role and kiosk results | Reviewer, date and outstanding issues |
|---|---|---|---|---|---|---|
| A1 | Pending server check | | | | | |
