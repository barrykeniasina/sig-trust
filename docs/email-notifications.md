# Email notifications (Microsoft 365)

Every bell notification can also be sent as an email: "waiting for your decision" to
approvers, and decisions to the person who asked. Emails go out after the page has answered,
so nobody waits for Microsoft 365. If a notice is folded into an unread one ("Photo checks to
do ×5"), only the first is emailed.

Email is **off** until the settings below are in `.env`.

## Why Microsoft Graph, not SMTP

Exchange Online no longer accepts SMTP sign-in with a username and password (basic
authentication). The app therefore sends with Microsoft Graph (`POST /users/{sender}/sendMail`)
using its own app identity (client credentials). No user password is stored.

## Set up (Microsoft 365 / Entra ID administrator)

1. **Sender mailbox.** Create a shared mailbox, for example `attendance-noreply@<ministry domain>`.
   A shared mailbox needs no licence.
2. **App registration** (Entra admin centre → App registrations). Use a separate app for mail
   (recommended), or the existing attendance sign-in app.
   - API permissions → Microsoft Graph → **Application** permission **Mail.Send** → Grant admin
     consent.
   - Certificates & secrets → new client secret. Note the tenant ID, client ID and secret.
3. **Limit the app to the sender mailbox.** Without this, Mail.Send lets the app send as any
   mailbox in the tenant. In Exchange Online PowerShell (RBAC for Applications):

   ```powershell
   Connect-ExchangeOnline
   New-ServicePrincipal -AppId <client-id> -ObjectId <enterprise-app-object-id> -DisplayName "SIG Attendance mail"
   New-ManagementScope -Name "SIG Attendance sender" -RecipientRestrictionFilter "PrimarySmtpAddress -eq 'attendance-noreply@<domain>'"
   New-ManagementRoleAssignment -App <client-id> -Role "Application Mail.Send" -CustomResourceScope "SIG Attendance sender"
   ```

   Then remove the tenant-wide Mail.Send consent from the app registration (step 2), so only
   the scoped Exchange role applies. Check with
   `Test-ServicePrincipalAuthorization -Identity <client-id> -Resource attendance-noreply@<domain>`.

## Switch it on

Add to `sig-digital-trust/.env` (never commit this file):

```
ATTENDANCE_MAIL_DRIVER=graph
ATTENDANCE_MAIL_SENDER=attendance-noreply@<domain>
ATTENDANCE_MAIL_TENANT_ID=<tenant-id>
ATTENDANCE_MAIL_CLIENT_ID=<client-id>
ATTENDANCE_MAIL_CLIENT_SECRET=<secret>
ATTENDANCE_PORTAL_URL=https://trust-attendance.support-si.quest/attendance
```

Leave the three `ATTENDANCE_MAIL_TENANT_ID/CLIENT_ID/CLIENT_SECRET` values out to use the Entra
sign-in app (`ENTRA_*`). Then recreate the API:
`docker compose --env-file .env -f deploy/compose/compose.yaml up -d attendance-api` and reload the
gateway (`docker exec sig-digital-trust-gateway-1 nginx -s reload`).

`ATTENDANCE_MAIL_DRIVER=log` writes each email to the API log instead of sending it (for a
dry run). `off` (default) sends nothing.

## Who gets email, at which address

The recipient's account email, else the email on their staff record, else their username if
it is an email address (Microsoft sign-in accounts). People with none of these get the bell
only. During the pilot, check staff records: an address entered by hand may be a personal one.

`notifications.emailed_at` records when each email was accepted by Microsoft 365. Failures are
logged ("email not sent", with the Graph error code) and do not affect the bell.

Test: `scripts/test-notifications.py` (uses a fake Microsoft endpoint; nothing is sent).
