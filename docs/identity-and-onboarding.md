# Identity and onboarding: who can clock in

Officers clock in with a SIG Employee Credential in SIG Identity. The kiosk accepts
the credential only if the employee number in it belongs to an **active** employee in
the attendance database. Employees come from three sources; each also gives the officer
a portal account (to see their attendance and get their credential).

## Sources and precedence

| Source | `employees.source` | Created by | Removed when |
| --- | --- | --- | --- |
| HR registry file | `registry` | `sig:registry-sync` at API start | Missing from the file |
| Microsoft Entra ID | `entra` | Graph sync, or first Microsoft sign-in | Missing from Entra (or the sync group) at the next full sync |
| Self-registration | `self` | HR or an administrator approving a request | Never automatically: disable the account |

The registry wins: if the same employee number is in the file, the registry's name,
department and status apply, and Entra ID only links its account (`entra_object_id`).
An Entra match takes over a self-registered record. Records are never deleted (attendance
history refers to them); they are marked `removed` or `inactive`, which stops clock-in,
sign-in and credential issuance.

## Self-registration

1. The officer opens the sign-in page, chooses **Request an account**, and enters employee
   number, name, email, department, username and password, takes a photo of themselves
   and agrees to its use (see Employee photos).
2. HR or an administrator opens **People & credentials → Account requests**. The page
   shows whether the number is already known (and under which name) or unknown.
   **Check the person against HR records before approving**: approval lets them obtain
   a credential that records attendance under that employee number.
3. Approval creates the employee (if unknown, source `self`) and an officer account with
   the password the officer chose. Rejection keeps the request for the audit trail.

Limits: 5 requests per hour per network address. Disable with
`ATTENDANCE_SELF_REGISTRATION=false`.

## Employee photos

Needed for the face check when an officer clocks in with a printed QR card (design:
`docs/qr-card-face-check-and-offline-kiosk.md`).

- A photo sent with an account request is shown in **Account requests**. After approval
  it is **To confirm**: HR opens **Photo → Review** in the employee list, compares it with
  the officer in person, and confirms or rejects it.
- HR can also **Take photo** (or **Retake**) for any active employee, for example staff
  from the HR registry or Entra ID. A photo HR takes is approved at once and replaces the
  earlier one.
- Nobody can take or confirm their own photo. Officers cannot see photos.
- Photos are re-encoded (metadata removed) and encrypted with `APP_KEY`: rotating the key
  makes them unreadable. Rejected and replaced photos are deleted; the record of who did
  what stays in the audit trail.
- The browser needs camera permission. Without a camera, a photo file can be chosen.
- When a photo is approved, a **face template** is made from it for the face check at the
  kiosk. If the photo has no usable face, the employee list shows **No face found**:
  retake it with the person facing the camera, close up, in good light. Until then their
  card clock-ins always go to a reviewer.

## Printed QR cards

For officers who clock in without the wallet (design and token format:
`docs/qr-card-face-check-and-offline-kiosk.md`). In **People & credentials → QR card**:

- **Print card** needs an active employee with an approved photo. Nobody prints their own.
- **Print** reprints the current card (same QR). **New** replaces it: the old card stops
  working. **Cancel** a lost card with a reason. Kiosks refuse replaced and cancelled
  cards, and cards of employees who are no longer active.
- Print on card stock at 100 % scale (no "fit to page") and cut along the dashed border.
- If the card key may have leaked: `php artisan sig:card-key-rotate` in the API container,
  then cancel and reprint the affected cards.

## Microsoft Entra ID

### App registration (Entra admin centre)

1. **App registrations → New registration**: single tenant. Redirect URI, platform
   **Web**: `https://trust-attendance.support-si.quest/attendance/api/v1/auth/entra/callback`
   (add `https://localhost:9443/attendance/api/v1/auth/entra/callback` for loopback use,
   and set `ENTRA_REDIRECT_URI` to the one in use).
2. **Certificates & secrets**: new client secret (note its expiry).
3. **API permissions → Microsoft Graph**: delegated `openid`, `profile`, `email`;
   application `User.Read.All`, plus `GroupMember.Read.All` if you set a sync group.
   **Grant admin consent**.
4. Recommended: create a security group of staff who use attendance and set
   `ENTRA_SYNC_GROUP_ID` to its object ID. Without it the whole tenant is read.
5. Make sure the employee number is in Entra: by default the user property
   `employeeId`. If it is elsewhere (e.g. an on-premises extension attribute), set
   `ENTRA_EMPLOYEE_ID_ATTRIBUTE=onPremisesExtensionAttributes.extensionAttribute1`.
   Users without an employee number are skipped and cannot sign in as officers.

### Configuration (`.env`, then `scripts/compose.sh up -d attendance-api`)

```
ENTRA_TENANT_ID=<directory (tenant) ID>
ENTRA_CLIENT_ID=<application (client) ID>
ENTRA_CLIENT_SECRET=<secret value>
ENTRA_REDIRECT_URI=https://trust-attendance.support-si.quest/attendance/api/v1/auth/entra/callback
ENTRA_SYNC_GROUP_ID=<group object ID>        # optional, recommended
ENTRA_EMPLOYEE_ID_ATTRIBUTE=employeeId
ENTRA_AUTO_PROVISION=true
ENTRA_MANAGERS_SUPERVISE=true
```

After a restart the sign-in page shows **Sign in with Microsoft**.

### Behaviour

- **Sign-in**: authorization code flow with PKCE; the ID token is checked for signature
  (tenant keys), issuer (this tenant), audience, expiry and nonce. The account is found
  by Entra object ID; otherwise an account whose username equals the Microsoft username
  is linked (administrators can pre-create HR, supervisor or admin accounts this way:
  Administration → Add account → Sign-in: Microsoft); otherwise, for an employee, an
  officer account is created (`ENTRA_AUTO_PROVISION`), or a supervisor account when
  people already report to them in Entra ID. Someone who left or is disabled in Entra ID
  cannot sign in with Microsoft, whatever their role. MFA and conditional access are
  enforced by Entra ID.
- **Directory sync**: People & credentials → **Sync employees from Entra ID**, or
  `docker exec sig-digital-trust-attendance-api-1 php artisan sig:entra-sync` (schedule it,
  e.g. hourly). The directory is read fully before anything changes, so a Graph failure
  part-way removes nobody. Disabled accounts become `inactive`.
- **Supervisors from Entra ID**: the sync reads each person's `manager` (Graph batch
  requests, 20 people each; the same `User.Read.All` permission) and makes that manager
  their supervisor. Rules:
  - A supervisor HR chose in the app (Organisation → person) is kept; the sync leaves it
    alone. HR hands it back with **Supervisor is their manager in Microsoft Entra ID**.
    Supervisors chosen before this feature count as chosen by HR.
  - A manager who is not an employee here (outside the sync group, or without an
    employee number) leaves the person without a supervisor.
  - A manager chain that would come back round is refused and written to the audit
    trail (`entra.conflict`).
  - With `ENTRA_MANAGERS_SUPERVISE=true` (default), active officer accounts of people
    who now have reports become supervisor accounts, so they can approve leave. Other
    roles are never changed. A supervisor account may have no unit: it then sees only
    the people who report to it.
  - Supervisors are also taken on a person's first Microsoft sign-in.
- Sessions use `SameSite=Lax` so the session survives the redirect back from Microsoft;
  writes still need the `X-XSRF-TOKEN` header.

## Wallet credentials

The attendance app creates the credential offer in Inji Certify itself (internal
network, pre-authorized code flow, 6-digit one-time code, 5 minutes, single use), with
claims from the employee record: employee number, full name, organisation (default
"Solomon Islands Government"), division (default: department) and department. An
employee with no department cannot get a credential.

- **Officer self-service** (My attendance → My Identity → Get my wallet credential): open the page on a
  computer and scan with the phone. Off with `ATTENDANCE_CREDENTIAL_SELF_SERVICE=false`.
- **HR or administrator** (People & credentials → Issue credential): with the officer
  present.

The one-time code is shown, never stored or logged; a wrong code uses up the offer.

## Clocking in: one-tap sharing

The officer taps IN or OUT on the kiosk and scans its code with SIG Identity
(0.22.1-sig.5 or later). The wallet shares straight away: no verifier-trust prompt, no
card list, no field ticks, no confirmation. The kiosk records the event as soon as the
presentation verifies.

- **What is shared** is set by an administrator: Administration → Fields shared at the
  kiosk. Employee ID is always shared; full name, organisation, division and department
  are optional (default: Employee ID and full name). Changes apply to kiosk codes created
  afterwards and are recorded in the audit trail. Only claims every SIG credential carries
  are offered, because the wallet treats every requested field as required.
- **Which card**: the wallet holds one Office Digital ID. If an older copy is still on the
  phone, the newest one is used.
- **Only the SIG kiosk**: one-tap sharing applies only when the request's `client_id` is
  the attendance verifier (`SIG_VERIFY_DID`, built into the APK by
  `scripts/wallet/apply-sig-branding.py`). Any other verifier gets the normal Inji consent
  screens, so a QR code from someone else cannot take data silently. If `SIG_VERIFY_DID`
  changes, rebuild the APK.

## Tests

`python3 scripts/test-identity.py` registers an officer, approves them, issues and
redeems their credential with a software wallet and clocks them in at the kiosk, then
checks the refusal cases. It also runs `scripts/attendance/entra-selftest.php` in the API
container: ID token validation (wrong audience, issuer, nonce, key, expiry, `alg:none`),
directory sync and first-sign-in provisioning against a faked Microsoft, rolled back
afterwards. A real tenant test is still needed once the app registration exists. It also
checks employee photos: registration without a photo or consent, invalid and tiny images,
HR viewing, confirming, rejecting and taking photos, and the refusals for officers and
inactive employees; and printed QR cards: no card without an approved photo, the token's
contents, signature check with the published key, online check, tampering, reprint,
replacement, cancellation and the kiosk refused list. It clears the API cache first to
reset the registration rate limit.
