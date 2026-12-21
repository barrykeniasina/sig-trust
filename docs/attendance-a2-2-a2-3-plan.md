# SIG TIME — Outlook leave reconciliation and official duty

**Implementation plan · 22 December 2026 · UAT baseline 1.1.17**

| Phase | Proposed release | Outcome |
|---|---|---|
| A2.2 | 1.1.18 | Officers and reviewers can see which reported absences have an application, which are approved and which need follow-up. |
| A2.3 | 1.1.19 | Officers can request official duty or fieldwork and reviewers can authorise it without charging personal leave. |

Deliver A2.2 first. A2.3 reuses its matching, approval and audit controls. These version numbers replace the earlier estimates in the [attendance roadmap](attendance-improvement-plan.md). Confirm the installed version before each build.

## Starting point

Version 1.1.17 displays eligible Outlook calendar entries and scheduled automatic replies in Today and Reports. Daily reports support filters, PDF and CSV exports, **Confirm day** and **Reopen day**. My Leave already offers all-day calendar suggestions and a date picker. Scheduled replies currently appear in reports only within the attendance reporting rules and do not create leave requests.

**Confirm day acknowledges a notice.** Formal approval is a separate decision. An automatic reply gives a time range without establishing why the officer is away. Keep the attendance record, Outlook notice and request status visible separately.

## A2.2 — Outlook leave approval and reconciliation

### Officer workflow

1. In **My Leave**, show eligible calendar suggestions and scheduled automatic replies with source, local dates, times and last successful sync. Offer **Use dates**, **Link existing request** and **Dismiss**. Dismissal affects only the officer's suggestions.
2. Ask the officer to choose the reason for an unclassified absence. Offer leave, official duty or neither. Never infer annual leave from a reply, event title, Busy status or meeting invitation.
3. Preview the inclusive dates, working days, excluded days and available balance. Use the officer's schedule and applicable public holidays. Let the officer correct the dates. Keep partial-day notices visible for review without automatically charging a full day.
4. Check for existing requests and approved records before submission. Recheck inside the submission transaction to prevent duplicate requests from repeated clicks or concurrent sessions.
5. Use the existing supervisor and HR decision process. Route directly to HR when no supervisor is assigned. Preserve pending reservations for balance-tracked leave. Recheck overlaps, schedule and balance before final approval.

### Matching and follow-up

Match by verified employee identity, covered dates and compatible request type. Compare coverage per working day so several requests can cover one Outlook period. A date match alone cannot establish the type of an unclassified absence.

| Situation | What the officer or reviewer sees | Action |
|---|---|---|
| No matching request | Needs clarification | Officer can apply or explain. A scoped reviewer can request clarification. |
| Matching pending request | Pending supervisor or pending HR | Open the existing request. Avoid a second submission or reservation. |
| Matching approved record | Approved leave or approved duty | Display one official record with the Outlook source attached. |
| Partial coverage or conflicting types | Review uncovered dates or conflicting records | Show the affected dates. Resolve the overlap before submitting. |
| Notice changed or cancelled | Source changed | Refresh unsubmitted suggestions. Flag submitted or approved cases for review. Preserve the official decision until an authorised change. |
| Clock-in during approved leave | Attendance conflict | Preserve the original punch and approval. Send both for review. |
| Sync failed or access lost | Source unavailable | Keep existing decisions, allow manual applications and retry the read. Never infer cancellation from a failed scan. |

Add a **Reconciliation** filter to Reports for unresolved, pending, approved and conflicting cases. Show the same status on Today when relevant. Include the status in daily PDF and CSV exports. Restrict clarification notes to the officer and authorised reviewers. Send one in-app notification per clarification request and record its resolution.

### Worked example across two years

A scheduled reply runs from **21 December 2026 at 07:00** through **19 January 2027 at 16:00** in Solomon Islands time. For a standard weekday schedule with no intervening holiday on the return date, the estimated return is **20 January 2027**.

- Initially show **Out of office**. Check for existing coverage before asking the officer to apply.
- If the officer selects annual leave, present two requests under the current one-year rule, 21–31 December and 1–19 January. Calculate each year's working days and available balance separately.
- Link both requests to the same notice. If only December is approved, keep January visible with its own status. Exclude the return date from the requested period.
- If the officer was travelling on government business, use the duty workflow instead. A supervisor's daily confirmation alone cannot resolve the leave or duty application.

### Implementation tasks

- [ ] Extend [CalendarPilot](../apps/attendance-api/app/Services/Microsoft/CalendarPilot.php) and [My Leave](../apps/attendance-web/src/pages/MyLeave.tsx) to offer scheduled reply dates for officer review. Keep the manual form available.
- [ ] Add durable links between Outlook notices and requests or approved records. Store source type, employee, mailbox and occurrence digests, dates, decision references and audit timestamps. Support one notice spanning multiple requests. Keep review state separate from approval state.
- [ ] Use [LeaveService](../apps/attendance-api/app/Services/Leave/LeaveService.php) for validation, submission, review and cancellation. Enforce scope and prevent self-approval on the server.
- [ ] Reconcile after a successful read and after each request decision. Keep prior links when a date change produces a new digest. Flag uncertain matches for human review.
- [ ] Guard the [Outlook writer](../apps/attendance-api/app/Services/Microsoft/OutlookCalendar.php) and its retries against duplicate events. Never edit or delete officer-owned events or automatic replies. Preserve the configured outbound behaviour for requests originating in SIG TIME.
- [ ] Add scoped clarification, audit history, report filters and export fields. Keep private notes, reply text, meeting subjects and raw Graph identifiers out of reports, logs and notifications.

## A2.3 — Official duty and fieldwork

### Officer and reviewer workflow

1. In **My Leave**, offer **Request official duty** from a blank form or an Outlook suggestion. Reuse existing duty types and the `SIG Official Duty` category. Allow an officer to identify an untagged Out of Office period as duty.
2. Capture duty category, dates, destination or work location, purpose and optional travel reference. Proposed categories include provincial travel, field inspections, training, workshops, official meetings and government business. Keep remote work distinct unless HR classifies it as duty.
3. Preview scheduled working days and any overlaps with leave or existing duty. Route the request through the same scoped approval process as A2.2. Allow reviewers to request clarification, approve or reject with an audit trail.
4. Show approved duty separately from personal leave in Today, personal history and daily reports. Preserve existing period statistics and all clock-ins. Duty approval, rejection and cancellation must leave personal leave balances unchanged.

### Implementation tasks

- [ ] Extend the existing request and review forms. Add nullable duty fields through an additive migration so older records remain readable.
- [ ] Validate active duty types and exempt them from personal leave deductions. Apply the same overlap, duplicate submission and cancellation checks as A2.2.
- [ ] Restrict detailed purpose, location, travel references and supporting documents to the officer and authorised reviewers. Show only the permitted duty label, dates and status in general reports.
- [ ] Reuse the reconciliation links and audit history. Flag a clock-in on duty for contextual review without creating a second attendance day.
- [ ] Defer group assignments, partial-day accounting and detailed duty exports until HR agrees the rules.

## Decisions before rollout

| Owner | Decision | Proposed starting point |
|---|---|---|
| HR | Who can resolve a clarification or approve retrospective requests? | Keep current approval roles and require a recorded reason for exceptions. |
| HR | How should partial days, remote work and duty types be treated? | Keep whole-day accounting. Require explicit classification and preserve existing remote-work rules. |
| ICT and HR | Who can see linked evidence and how long should it be kept? | Retain existing organisational scope, minimise stored data and agree retention for links, audit records and backups. |
| ICT | How should the optional outbound writer behave for reply-based applications? | Keep the writer off during the pilot. Test duplicate prevention before enabling outbound writes. |

## Acceptance tests

Use synthetic mailboxes and two teams, with an officer, supervisor and HR reviewer. Record results separately for each release.

| Phase | Test | Pass condition |
|---|---|---|
| A2.2 | Calendar holiday and scheduled reply cover the same dates | One officer-day, one matched request and at most one balance deduction. |
| A2.2 | Cross-year example, weekends, public holidays and midnight end | Correct local dates, separate yearly requests, correct excluded days and no charge on return. |
| A2.2 | Repeat sync, simultaneous submission, approval retry and cancellation | No duplicate request, reservation, deduction or Outlook event. Cancellation releases the correct amount once. |
| A2.2 | Changed dates, expired reply, incomplete scan or Graph outage | Distinguish a source change from unavailable data. Preserve official records and manual submission. |
| A2.2 | Clarification, self-approval, acting supervisor expiry and cross-team access | Only authorised users can view or act. Audit records identify the actor and decision. |
| A2.3 | Manual and Outlook duty requests, approval, rejection and cancellation | Correct duty status and unchanged personal leave balances throughout. |
| A2.3 | Existing leave overlap, duty-day punch and pre-upgrade records | Overlaps are handled, original evidence remains visible and totals count each day once. |
| Both | Today, My Leave, Reports, PDF and CSV | Status and dates agree for the same scope. No private reply text or restricted duty details appear. |

## UAT release checklist

Repeat the [eight release steps](../deploy/uat/RELEASE-STEPS.md) for each phase. Use the [UAT manual](../deploy/uat/SIG-TRUST-UAT.md) and [Outlook integration guide](outlook-calendar.md) for operational details.

1. Confirm the installed base version. Update VERSION and sections 9 and 19 of the UAT manual. Add feature tests and update route coverage.
2. Run PHP lint, TypeScript, shell syntax, Git checks and browser tests for each affected role.
3. Build the package from the verified base and record its checksum.
4. Rehearse the complete offline upgrade. Require a passing result for the candidate and check every suite before copying it.
5. Commit and push only the tested release files.
6. Transfer the package and checksum. Verify the checksum on UAT.
7. Back up, verify the backup, install and check service health outside peak clock-in periods.
8. Verify sign-in, role boundaries, kiosk attendance, Outlook sync and the phase-specific tests. Secure the backup off-server and retain the last two server updates.

| Phase | Installed → target | Commit and checksum | Offline result | Backup reference | UAT sign-off and open issues |
|---|---|---|---|---|---|
| A2.2 | 1.1.17 → 1.1.18 proposed | Pending | Pending | Pending | Pending |
| A2.3 | 1.1.18 → 1.1.19 proposed | Pending | Pending | Pending | Pending |
