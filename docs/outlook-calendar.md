# Outlook calendars in SIG Workforce

## Read-only availability

[Entra-linked staff](outlook-by-access-group.md) qualify automatically when calendars are enabled. The employee-number list has been retired. See the [UAT instructions](../deploy/uat/SIG-TRUST-UAT.md#outlook-calendars) for the administrator switch, categories and connected acceptance checks.

Local Docker runs the reader every 15 minutes through the reporting scheduler. The API and scheduler share the dedicated Outlook cache volume. UAT runs the same reader through its existing sign-ins job. Both respect the configured refresh interval and the global switch.

The reader uses [Graph calendarView](https://learn.microsoft.com/en-us/graph/api/user-list-calendarview?view=graph-rest-1.0)
and the existing Graph application identity. A signed-in user's delegated permission alone
does not enable scheduled reads. Verify effective mailbox access with a test account.

Only active officers with a unique Entra link qualify. The scheduled
read retrieves metadata only. A normal-sensitivity event with the officer's sharing category
can reveal its title to a scoped approver on demand. The response is marked no-store.
SIG Time does not save titles in its event cache, logs, reports or exported attendance.
The dashboard hides titles on refresh, tab change or after 30 seconds.

Availability uses the API cache, with a 24-hour entry lifetime and a shorter freshness check.
A dismissed suggestion is keyed by a digest of the event and dates for up to 91 days.
These are temporary entries and may disappear on container replacement.
A failed scan cannot replace the last successful snapshot with partial data. Stale entries
are withheld. A complete subsequent scan handles moved dates and cancellations. Private
entries only report Busy. The existing outbound writer is separate. Keep it off for the
pilot to avoid a second event when approving leave originally suggested from Outlook.

## Daily report history (1.1.16)

The [daily reports guide](../deploy/uat/SIG-TRUST-UAT.md#outlook-in-daily-reports-1116)
covers filters and confirmation. The SQL table `outlook_report_days` retains one record
per covered officer and day, including days with no activity. A successful read replaces
the last seven days and today. Older records remain until removed by a separate retention
process. There is no automatic purge. Disabling reads hides the history and keeps the data.

Records include a mailbox digest, sync time, activity classifications, local dates or
times, occurrence digests and any reviewer ID and confirmation time. They exclude titles,
notes, attendees and raw Graph identifiers. Treat the table and backups as staff records.
The current employee link must match the stored mailbox digest before history is shown.

## Scheduled automatic replies (1.1.17)

The same enrolled mailboxes now use a read-only request to
`/users/{id}/mailboxSettings/automaticRepliesSetting` with a selection of status and
scheduled start and end. The reader discards all other fields, including any reply text.
Only finite scheduled intervals overlapping the read window are used. Times are in
Solomon Islands time with an exclusive end. Personal leave suggestions remain unchanged.

The source is recorded as `automatic_reply` in the existing daily history. A changed
interval resets review on affected days. Graph provides only the current setting.
History can retain completed days previously observed, but cannot reconstruct a
schedule that disappeared before a successful read. A failed mailbox settings request
preserves saved reviews and hides unverified current and future replies. Ordinary
calendar events still refresh and the administrator sees a separate warning.

Return estimates look for the next shift start within 30 days of the scheduled end,
including unit schedules, individual assignments and public holidays. They are
estimates only. A same-day reply or no suitable workday yields no estimate.
See the [UAT checks](../deploy/uat/SIG-TRUST-UAT.md#scheduled-outlook-automatic-replies-1117).

## Leave reconciliation (1.1.18)

After each complete read, scheduled automatic replies and eligible all-day events become *notices* in
`outlook_notices`. A notice stores the employee, SHA-256 digests of the mailbox, the series (event id, or the
reply schedule) and the occurrence (kind and times), and local start and end times. It also stores the officer's
answer and a reviewer's clarification request and change review. `outlook_notice_links` links a notice to one or more
leave requests. Raw Graph identifiers, subjects and reply text are never stored.

- A changed event keeps its notice and links. If the notice had a decision (a link, an answer or a clarification
  request), it is flagged *source changed* until a reviewer marks it reviewed. An undecided notice is refreshed.
- An event missing from a complete read is *removed*. If the notice had a decision it is flagged, otherwise
  hidden. A failed read changes nothing. A finished reply schedule stays as it was. Graph only shows the current
  reply, so a new schedule overlapping the previous one counts as the same absence.
- Status is never stored. It is worked out per working day from approved records and pending requests, so it
  follows each decision and cancellation at once. Reasons are never inferred: an automatic reply or Out of office
  is compatible with any request type, a holiday or leave notice with leave, and a duty, training, travel or remote
  notice with duty.
- Endpoints: `POST /me/outlook-notices/{id}/link|classify|dismiss` (the officer's own notices) and
  `POST /people/{employee}/outlook-notices/{id}/clarify|reviewed` (scoped reviewers, never their own).
  `POST /me/leave-requests` accepts `notice_id`. The request dates must touch the notice. Submissions lock the
  employee row, so repeated clicks cannot create two requests.
- The writer below runs once per leave record at a time (a cache lock), and deletes only the event it created
  and recorded. Keep it off during the pilot.

## Approved leave in Outlook calendars (Microsoft 365)

When leave is approved (a request approved by HR, or leave HR records directly), SIG Workforce
adds an all-day event to the person's own Outlook calendar:

- subject "Annual leave (SIG Workforce)" (the leave type name), category "SIG Workforce";
- shown as **Out of office**, marked **private**, no reminder, no meeting request;
- covering the leave days in Solomon Islands time (Central Pacific Standard Time).

Colleagues who share or view that calendar see "Out of office", and Teams and Outlook show
the person as away. The reason for the leave is not copied into the event. When HR cancels
the leave, the event is deleted.

The event is added after the page has answered, so nobody waits for Microsoft 365. Each
event has a fixed transaction id (`sigtime-leave-<record id>`), so a retry never makes a
second copy.

This is **off** until the settings below are in `.env`.

## Set up (Microsoft 365 / Entra ID administrator)

It uses the same app identity as email notifications (`docs/email-notifications.md`): the
`ATTENDANCE_MAIL_TENANT_ID/CLIENT_ID/CLIENT_SECRET` settings, or the Entra sign-in app
(`ENTRA_*`) when those are not set.

1. **App registration** (Entra admin centre → App registrations): the mail app, or a new one.
   - API permissions → Microsoft Graph → **Application** permission **Calendars.ReadWrite** →
     Grant admin consent.
   - Certificates & secrets → client secret (if this is a new app).
2. **Limit the app to staff mailboxes.** Without this, Calendars.ReadWrite lets the app change
   every calendar in the tenant, including the Minister's. In Exchange Online PowerShell
   (RBAC for Applications):

   ```powershell
   Connect-ExchangeOnline
   # once per app (skip if done for email):
   New-ServicePrincipal -AppId <client-id> -ObjectId <enterprise-app-object-id> -DisplayName "SIG Workforce"
   # the mailboxes SIG Workforce may write to, e.g. a mail-enabled security group of pilot staff:
   New-ManagementScope -Name "SIG TAMS calendars" -RecipientRestrictionFilter "MemberOfGroup -eq '<group distinguished name>'"
   New-ManagementRoleAssignment -App <client-id> -Role "Application Calendars.ReadWrite" -CustomResourceScope "SIG TAMS calendars"
   ```

   Then remove the tenant-wide Calendars.ReadWrite consent from the app registration, so only
   the scoped Exchange role applies. Check with
   `Test-ServicePrincipalAuthorization -Identity <client-id> -Resource <a staff address>`.
   For a first trial, the scope can be a single mailbox:
   `-RecipientRestrictionFilter "PrimarySmtpAddress -eq '<your address>'"`.

## Switch it on

Add to `sig-digital-trust/.env` (never commit this file), next to the mail settings:

```
ATTENDANCE_CALENDAR_DRIVER=graph
ATTENDANCE_CALENDAR_DOMAINS=<ministry domain>,<another domain>
```

`ATTENDANCE_CALENDAR_DOMAINS` lists the Microsoft 365 email domains. Set it: addresses on
other domains (a personal Gmail on a staff record) are skipped instead of being sent to
Microsoft. Then recreate the API and reload the gateway:

```
docker compose --env-file .env -f deploy/compose/compose.yaml up -d attendance-api
docker exec sig-digital-trust-gateway-1 nginx -s reload
```

## Whose calendar

The person's Microsoft account if they have signed in with Microsoft (Entra object id), else
the first address on an allowed domain from: their account email, their staff record email,
their username. People with none of these are **skipped** (the leave is still approved; only
the calendar entry is missing).

Each leave record keeps `outlook_mailbox`, `outlook_event_id`, `outlook_status`
(created, removed, skipped, failed), `outlook_error` and `outlook_synced_at`.

## Leave approved before this was switched on, and retries

```
docker exec -e HOME=/tmp sig-digital-trust-attendance-api-1 php artisan attendance:outlook-sync --dry-run
docker exec -e HOME=/tmp sig-digital-trust-attendance-api-1 php artisan attendance:outlook-sync [--employee=<employee id>]
```

It adds events for approved leave ending in the last 30 days or later that has none yet
(never tried, failed, or skipped because there was no address then), and deletes events of
cancelled leave. Run it after fixing someone's email, or after Microsoft 365 was unavailable.

Test: `scripts/test-outlook.py` (uses a fake Microsoft endpoint; nothing is sent).
