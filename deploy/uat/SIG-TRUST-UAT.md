# SIG Digital Trust on the UAT server: install guide and deployment record

This document has two parts:

- **Part 1, Install guide (sections 1 to 11):** how to install and run the offline package.
- **Part 2, Deployment record (sections 12 to 20):** the decisions, the problems, the status and the history of
  the UAT deployment on `sig-icttimeapp1`.

The package installs SIG TAMS (attendance and leave), the wallet credential issuer (Inji Certify), the
verifier (Inji Verify) and the face check service on one Ubuntu server. The server is the issuer: it makes its
own passwords and keys, and no key comes from another computer.

**Use made-up data only**, until the use of real staff data (names, photos, leave documents) is approved
(see section 11).

Last update: 21 December 2026. Current package: **1.1.2** (update for 1.1.1).

## Contents

**Part 1: Install guide**

1. [What you need](#1-what-you-need)
2. [DNS](#2-dns)
3. [Certificate](#3-certificate)
4. [Copy the package](#4-copy-the-package)
5. [Prepare the server](#5-prepare-the-server)
6. [Install](#6-install)
7. [Check the installation](#7-check-the-installation)
8. [Firewall and the issuer portal](#8-firewall-and-the-issuer-portal)
9. [Daily work](#9-daily-work)
10. [If something goes wrong](#10-if-something-goes-wrong)
11. [Limits of this version](#11-limits-of-this-version)

**Part 2: Deployment record**

12. [Status](#12-status)
13. [The UAT server](#13-the-uat-server)
14. [Decisions](#14-decisions)
15. [Container addresses](#15-container-addresses)
16. [Problems and solutions](#16-problems-and-solutions)
17. [Next steps](#17-next-steps)
18. [Requests to other teams](#18-requests-to-other-teams)
19. [Package versions and tests](#19-package-versions-and-tests)
20. [Record of events](#20-record-of-events)

---

# Part 1: Install guide

## 1. What you need

| Item | Value |
|---|---|
| Server | Ubuntu 24.04, x86-64, 4 CPU cores or more. Not the OpenCRVS UAT server: both use ports 80 and 443 |
| Memory | 8 GB. 16 GB when many people use it (then set `MSSQL_MEMORY_MB=4096` in `uat.env`) |
| Disk | 25 GB free. The package and the images use about 10 GB |
| Ports in | 443 and 80, from the internal network only. 22 (SSH) for administrators |
| Internet access | **Not necessary.** The package has all images and the Docker installation files. Only Microsoft sign-in, email and calendar (all optional, off by default) need `login.microsoftonline.com` and `graph.microsoft.com` |
| Clock | Correct time (NTP). Sign-in codes and credentials fail when the clock is wrong |
| Domain | One internal domain, for example `uat.sig.gov.sb` |

Choose the domain before you start. The names of the issuer and the verifier go into each credential and into
the wallet app. If the domain changes later, all credentials stop working, everybody needs a new wallet app, and
you must install again.

## 2. DNS

Ask the DNS administrator for these 3 names. All of them point to the internal IP address of the server.

| Name | Use | Who opens it |
|---|---|---|
| `workforce-<domain>` | SIG Workforce (from 1.1.28; `ATTENDANCE_NAME` in uat.env) | Staff computers, kiosk tablets |
| `sigtams-<domain>`, `sigtime-<domain>` | Old names (only for a server installed before 1.1.28): the API still answers, pages move to `workforce-<domain>` | Old bookmarks and emails, kiosk tablets set up before 1.1.28 |
| `issuer-<domain>` | Credential issuer, `did:web:issuer-<domain>` | Staff phones (wallet) |
| `verify-<domain>` | Verifier, `did:web:verify-<domain>:v1:verify` | Staff phones (wallet) |

A record for only `<domain>` is not enough. The names have a dash, not a dot, before the domain, so that a
certificate for `*.sig.gov.sb` is valid for them. Check it from a staff computer:

```bash
nslookup workforce-uat.sig.gov.sb
```

Phones and tablets must use the government DNS (the office Wi-Fi). On mobile data these names do not work.

**Moving from `sigtams-` to `workforce-` (1.1.28).** In this order:

1. DNS: an A record `workforce-uat.sig.gov.sb` to `192.168.4.87` on all DNS servers. Keep `sigtams-uat` and `sigtime-uat`.
2. Entra app registration, **Authentication**, **Web**: add the redirect URI
   `https://workforce-uat.sig.gov.sb/attendance/api/v1/auth/entra/callback` and keep the `sigtams-` one. Without it
   Microsoft sign-in stops with error AADSTS50011.
3. Certificate: `*.sig.gov.sb` covers the new name. Nothing to do.
4. On the server, `grep ATTENDANCE_NAME uat.env`. If the line is there, change it to `ATTENDANCE_NAME=workforce`; if it is
   not, the new name is used by itself. Then install 1.1.28. Do not change it on 1.1.27: that version does not keep
   `sigtams-` working.
5. `./uat.sh status` must show the new address, and that both old names answer kiosks and move browsers on.

Old bookmarks and links in emails open the new address, and everyone signs in once more. To stay on the old address, set
`ATTENDANCE_NAME=sigtams` and run `./uat.sh start`. The issuer and verifier names do not change, so wallets and credentials
keep working. Tell staff the new address before the change.

**Moving from `sigtime-` to `sigtams-` (1.1.20, done).** Before installing 1.1.20: (1) DNS record `sigtams-uat.sig.gov.sb`
to the server's address on all DNS servers, and `nslookup` above answers; (2) in the Entra app registration,
Authentication, add the redirect URI `https://sigtams-uat.sig.gov.sb/attendance/api/v1/auth/entra/callback`
(keep the `sigtime-` one). The `*.sig.gov.sb` certificate already covers the new name. After the update, old
bookmarks and links open the new address, and everyone signs in once more. Kiosk tablets keep working on the old
name; set them up with the new name when convenient. If the DNS record or redirect URI is not ready, add
`ATTENDANCE_NAME=sigtime` to `uat.env` before `./uat.sh start` (the address stays as it was), and remove it later.

## 3. Certificate

One certificate must be valid for all 3 names. For the domain `uat.sig.gov.sb`, the wildcard certificate
for `*.sig.gov.sb` is correct. Get the approval of its owner first: its private key protects all `sig.gov.sb`
sites. Copy the key directly between the servers, never through e-mail or chat.

| Choice | Result |
|---|---|
| **A. Public certificate, for example the `*.sig.gov.sb` wildcard (recommended)** | Computers, tablets and phones trust it. The server stays closed to the internet |
| B. Certificate from the internal CA of the government | Computers that have the CA trust it. The wallet and the kiosk app do not |
| C. `./uat.sh make-test-ca` | For a first test only. You must install `certs/ca.crt` on each test computer. The wallet and the kiosk app do not trust it |

**Apps:** Android apps do not trust a CA that a user installs. So use choice A if you want to test with phones
and tablets.

Put these files in `certs/` (section 6):

| File | Content |
|---|---|
| `certs/server.crt` | The certificate, **then the intermediate certificates** (PEM) |
| `certs/server.key` | The private key (PEM, without a password) |
| `certs/ca.crt` | Only for an internal CA: the certificate of the CA |

## 4. Copy the package

The package is one large file (about 2.5 GB). From your computer, on the office network (use your own user name
and the address of the server):

```bash
scp sig-trust-uat-1.1.1-offline.tar sig-trust-uat-1.1.1-offline.tar.sha256 <user>@<server>:/var/tmp/
```

If the copy stops, use `rsync -P` with the same names: it continues where it stopped. You can also use a USB
disk.

On the server, check the copy and extract it:

```bash
cd /var/tmp && sha256sum -c sig-trust-uat-1.1.1-offline.tar.sha256     # must show: OK
sudo mkdir -p /opt/sigtrust
sudo tar -xf sig-trust-uat-1.1.1-offline.tar -C /opt/sigtrust
```

## 5. Prepare the server

```bash
sudo /opt/sigtrust/sig-trust-uat/install-server.sh
```

**Container addresses:** the standard addresses of Docker (`172.17.x.x` and more) are in use on the MoF
network. A server that uses them stops answering those computers, also through SSH. So the script sets
`10.250.220.0/24` and `10.250.224.0/20` (up to `10.250.239.255`) in `/etc/docker/daemon.json` **before** it
starts Docker. These are the same addresses as on the CRVS UAT server (section 15). To use other addresses,
change `BRIDGE` and `POOL` in `install-server.sh` first. SIG Digital Trust uses `10.250.225.0/24` and
`10.250.226.0/24` (`DOCKER_NET` and `DOCKER_NET_FACE` in `uat.env`), with a fixed address for each part (section 15). `./uat.sh status` shows the
addresses in use.

The script installs Docker 29.10.2 from the package and makes the user `sigtrust`. It also shows a note if the
server has too little memory or disk. Do not install `docker.io` from Ubuntu.

Members of the `docker` group have full control of the server, so add only administrators.

Do all the next steps as the user `sigtrust`, in this folder:

```bash
sudo -iu sigtrust
cd /opt/sigtrust/sig-trust-uat
```

## 6. Install

1. Make the settings file, and set the domain in it:

   ```bash
   ./uat.sh init
   nano uat.env          # DOMAIN=uat.sig.gov.sb
   ```

   If the server has more than one network address, set `BIND_ADDRESS` to the internal one.
   `TEST_ACCOUNTS=yes` makes the test accounts and two made-up employees.

2. Make the passwords and the keys:

   ```bash
   ./uat.sh init
   ```

3. Add the certificate (section 3). For a first test without a certificate, run `./uat.sh make-test-ca`.

4. Start the system:

   ```bash
   ./uat.sh start
   ```

   The first start loads the images (5 to 10 minutes), makes the databases, registers the credential type, and
   makes the first accounts. If a step fails, correct the cause and run `./uat.sh start` again. It continues
   safely.

5. When `./uat.sh status` is OK, you can delete two large files to get about 5 GB of disk back:
   `/var/tmp/sig-trust-uat-1.1.1-offline.tar` and `images/images.tar.gz`. Keep a copy of the package on another
   computer, because you need it to install again.

## 7. Check the installation

```bash
./uat.sh status          # all lines must show OK
./uat.sh users           # the first accounts and their passwords
```

Then, from a staff computer:

| Step | Expected result |
|---|---|
| Open `https://workforce-<domain>` | The sign-in page, with no certificate warning |
| Sign in as `officer1` and request leave | The request waits for the supervisor |
| Sign in as `supervisor1`, then `hr1`, and approve it | The leave is approved, and the balance of `officer1` is lower |
| As `admin`: Administration, Kiosk terminals, register a terminal | A QR code to set up the tablet |
| As `hr1`: People & credentials, Issue credential for Example Officer One | A QR code and a transaction code for the wallet |
| Open `https://issuer-<domain>/.well-known/did.json` | The `id` is `did:web:issuer-<domain>` |
| Open `https://verify-<domain>` | The verifier page |
| Restart the server (`sudo reboot`), wait 5 minutes, then run `./uat.sh status` | All lines show OK |

Test accounts (with `TEST_ACCOUNTS=yes`; the passwords are in `./uat.sh users`):

| Account | Role |
|---|---|
| `officer1` | Employee |
| `supervisor1` | Supervisor: approves the leave and the corrections of the team |
| `hr1` | HR: leave, people, credentials, reports |
| `auditor1` | Reads the audit log, changes nothing |
| `admin` | Administrator. It has its own password |

**Tablet:** install `SIG-Kiosk-<version>.apk` and scan the QR code of the terminal.

**Phones:** install the **UAT** wallet, `SIG-Identity-<version>-uat.apk`. One wallet app works with one
server only, because the issuer name is built into the app. Build it for this server on the build computer:

```bash
WALLET_ENV=uat SIG_ISSUER_URL=https://issuer-<domain> SIG_VERIFY_DID=did:web:verify-<domain>:v1:verify scripts/build-wallet-apk.sh
```

The wallet is **SIG Identity** (from 0.22.1-sig.6; it was SIG Trust Wallet). It is for SIG staff only:

- It accepts credentials only from this server's issuer, and shares only with this server's verifier.
  To allow another SIG verifier, add its client ID to the build in `SIG_EXTRA_VERIFIERS` (comma-separated).
- Bluetooth sharing, QR login, cloud backup and editable servers are removed.

A phone that had SIG Trust Wallet installs SIG Identity as a new app and gets its credential issued again.
The plan is in `docs/sig-identity-implementation.md`.

**Get SIG Identity (from 1.1.23):** staff install the wallet themselves from `https://workforce-<domain>/get`,
without the Play Store. My attendance shows its QR code; Kiosks & accounts has a printable poster and the
setting **Offer SIG Identity download** (turn it off once Intune installs the app). The APK comes with a SIG
TAMS update that was built with `--wallet` and stays in `app/wallet/` until the next such update; a new APK
needs no restart. It is built for 64-bit Android phones only. iPhones see how to clock in without the app.
`./uat.sh status` checks the download.

## 8. Firewall and the issuer portal

Docker opens its ports before the `ufw` rules, so `ufw` does not protect ports 80 and 443. Limit them in the
network firewall: permit 443 and 80 from the internal network only, and refuse all access from the internet.
No other part of the system has a port on the network.

HR officers issue credentials in SIG TAMS with their own accounts (People & credentials), so the audit log
shows who did it. The separate issuer portal and the management addresses of the issuer are only on the server.
To see the portal, use an SSH tunnel from your own computer, then open `https://localhost:9443/issuer/` (the
browser warns about the name: this is normal):

```bash
ssh -L 9443:127.0.0.1:9443 <user>@<server>
```

## 9. Daily work

| Task | Command |
|---|---|
| Check the system | `./uat.sh status` |
| See the log of one part | `./uat.sh logs attendance-api` |
| Stop, and start again | `./uat.sh stop`, then `./uat.sh start` |
| Change a setting | Change `uat.env`, then `./uat.sh start` |
| New certificate | Replace `server.crt` and `server.key` in `certs/`. With a public certificate, delete `certs/ca.crt` and `certs/ca.key`. Then `./uat.sh start` |
| Change the employee file | Change `runtime/registry/employees.csv`, then `./uat.sh sync`. An optional `email` column holds the work email |
| Link Microsoft accounts without an employee number | Give each staff record its work email (People page, "Add email", or the `email` column). The next sync or Microsoft sign-in links the account with the same email. Self-registered records are never linked by email |
| Change HR officers | Organisation page, the unit, "HR officers" (Administrator only, 1.1.10): **Edit** (name, position, unit, username), **Disable**/**Enable**, **Remove from HR** (the account stays, as an officer) and **Delete** (signed out and disabled; kept under Deleted items, where it can be restored, disabled). The last Administrator account cannot be deleted |
| Add one employee | People page, "Add employee". The work email is required (1.1.9): Microsoft sign-in and Windows sign-ins are matched to it |
| Add the SIG ICT Services staff list | `./uat.sh seed SigIctsStaffSeeder` (1.1.9). 34 people into "SIG ICT Services Division (SIG-ICTS)", numbered `ICTS-` and their email name (for example `ICTS-FKABOLO`). Anyone whose email is already on a staff record is left as it is. Safe to run again |
| Set up the ICTS pilot (from 1.1.26) | `./uat.sh seed IctsWorkforceSeeder preview` shows what would change and saves nothing. Without `preview` it applies: ICTS teams, placements and supervisors, the Directory and Workflow modules, the groups `MoFT-AllStaff` and `ICTSU-GrpIT`, `GrpSIGWorkforce` in Application access (monitor only), the Advisor role for attendance-only staff, and the Annual Leave workflow as a **draft**. It adds no staff and no logins, and leaves anything already set differently. Safe to run again. Get MoFT HR's agreement first: it approves reading MoFT staff names, emails and job titles |
| Give MoFT Corporate Services staff view-only access (from 1.1.27) | `./uat.sh seed CorporateServicesSeeder preview`, then without `preview`. Adds a staff record in Corporate Services Support Division (placeholder number `MOFT-<email name>` until HR gives the real one) and a Microsoft login with the **Corporate Services officer** role for the whole ministry. The role sees reports, performance, leave records, staff, teams and schedules, and changes nothing. It does not see absence documents or the payroll check |
| Find or add an approval workflow (from 1.1.27) | Approval workflows page, under **Leave** or **Manager change**: filter by ministry, division, unit or status. A unit without its own workflow shows whose it uses. **Add workflow** asks for the unit and makes a draft. The Workflow module must be on for that unit |
| Add an office or team to a workflow (from 1.1.28) | Approval workflows page, **Offices and teams**, **Add office or team**: choose the ministry, division or unit, the type and the name. It can be added before the Workflow module is on there, but a unit needs the module on to use its own workflow |
| Send an announcement or circular (from 1.1.28) | **Manage Notices** (Administrator by default). Email copies need `./uat.sh reminders-schedule`, set once: check with `crontab -l` |
| See what HR or Corporate Services of a ministry, division or unit sees (from 1.1.27) | As the Administrator, open the menu under your name, **View as…**, and choose the role and the unit. Nothing can be changed during a view. **Exit view** returns you to your own access |
| Find staff by ministry, division or unit (from 1.1.27) | People page, **Employees**: choose a ministry, division or unit. Each choice includes everything below it, and works together with the search. The page lists staff records only: a member of an Entra group appears after they are added as staff |
| Choose how annual leave is approved (from 1.1.26) | `ATTENDANCE_LEAVE_WORKFLOW` in `uat.env`, then `./uat.sh start`. `off` (default): the supervisor and HR, as before. `check`: the same, and Workforce records who the published workflow would have asked. `on`: the workflow decides new requests. See **Annual leave workflow** below |
| Attendance summary for any dates | **Summary report** in the menu (its own page from 1.1.18; before, a panel on the Reports page). Choose **From** and **To**, up to 366 days (**This year so far** fills in the year). It shows **Unaccounted hours**, with the same in working days in brackets: the scheduled hours of unexplained absent days, plus time short of the schedule on days with a known leaving time. Download it as a PDF or for Excel (CSV) |
| Officer's own QR and photo | My attendance, **My Identity**, **Clock in with QR** (under **My days** before 1.1.26). An officer with a card sees **Show my QR** (print, save image). With no photo on record they take one with the camera; they cannot change it afterwards. Without a card they can **Create my QR** (one only: a lost card is replaced by HR on the People page, which stops the old QR). People shows **Taken by officer**: open **Review** and **Confirm: this is them** with the officer in front of you, or **Reject** (they can then take a new one). Until confirmed, their kiosk clock-ins appear under Corrections and photo checks |
| One officer in the Summary report | **Summary report**, choose the **Unit** (optional) and then the **Officer** (1.1.19; needs Attendance performance). The page shows that officer's summary and day-by-day letters for the same From and To dates, with **Download PDF**. Choose **All officers** to go back |
| A whole year of daily attendance | Reports page, From and To up to 366 days (was 62). The page shows the first 1,000 officer-days. **Export CSV** has every row. A PDF holds at most 3,000 rows: choose a unit or officer for larger reports |
| Backup | `./uat.sh backup` |
| Restore | `./uat.sh restore backups/<name>` |
| Delete everything | `./uat.sh reset` (it asks for the domain first) |

**Backup:** the system stops for a short time, so do it outside working hours. The backup has all records
**and all keys**. Copy it to a safe place that is not this server. Without the keys, the stored photos cannot be
read, and issued credentials stop working.

**Scheduled jobs.** The server clock is UTC, 11 hours behind Honiara, and cron uses it. A backup at 01:00 Honiara
time is therefore `0 14` in cron; `0 1` would be noon, while people are working. A backup stops the system for a short
time. As `sigtrust`, add the lines one at a time:

```
(crontab -l 2>/dev/null | grep -v 'uat.sh backup'; echo '0 14 * * * cd /opt/sigtrust/sig-trust-uat && ./uat.sh backup >> backups/backup.log 2>&1') | crontab -
(crontab -l 2>/dev/null | grep -v 'uat.sh sync'; echo '30 * * * * cd /opt/sigtrust/sig-trust-uat && ./uat.sh sync >> backups/sync.log 2>&1') | crontab -
(crontab -l 2>/dev/null | grep -v 'uat.sh signins'; echo '*/15 * * * * cd /opt/sigtrust/sig-trust-uat && ./uat.sh signins >> backups/signins.log 2>&1') | crontab -
```

The backup runs nightly, the sync (employee file and Entra groups) hourly, and the Windows sign-in read every
15 minutes. Check them with `crontab -l` and `tail backups/signins.log`. From 1.1.7, each run writes a line with its
date and time, including "skipped" and the reason. A sync or sign-in read does not run during a backup: it waits up
to 10 minutes, then skips. `./uat.sh backup` alone does not delete old backups, so check the free disk space.

**Backups to the Windows file share (from 1.1.21).** Each night the server backs up and copies the backup to
`\\192.168.5.229\sql-backup\sig-tams` as one file, `sig-tams-<date>-<time>.tar`. It keeps the newest 30 there and
the newest 7 in `backups/` on the server (only names of that form; other files are left alone). The backups are
**not encrypted**: they hold all records and keys, so only the people who look after backups may read that folder.
As `sigtrust`, once:

```
./uat.sh backup-share      # asks for the share, the Windows domain, user name and password; tests them
./uat.sh backup-upload     # a first backup and copy now (SIG TAMS stops for about a minute)
./uat.sh backup-schedule   # every day at 02:00 Honiara time; replaces the 01:00 backup line above
```

Use a Windows account that can only write to that folder. The password is typed on the server and kept in
`backup-share.cred`, which only `sigtrust` can read; it is never in a backup. Do not send it in e-mail or chat.
After a new password: `./uat.sh backup-share` again. `./uat.sh status` says when the last copy was made, and warns
when it is more than 2 days old; the details are in `backups/backup.log`. A copy is written under a temporary name and
checked for size, so a backup on the share is always complete. If the copy fails, the backup stays in `backups/`.

To restore from the share: copy the file to `backups/` on the server, then
`tar -xf backups/sig-tams-<date>-<time>.tar -C backups` and `./uat.sh restore backups/<date>-<time>`. On a new server,
run `./uat.sh backup-share` again afterwards.

### Outlook leave reconciliation (1.1.18)

Each successful Outlook read now keeps a short record of every scheduled automatic reply and eligible all-day
event (holiday, leave, out of office, duty, training, travel, remote work). It keeps dates, the kind and digests
only: no reply text, subjects or Graph identifiers. A failed or partial read changes nothing. The status is
worked out for each working day from approved leave records and pending requests. An Outlook notice never
approves leave, never sets a leave type and never changes a balance. Adds `outlook_notices` and
`outlook_notice_links` (migration 000027).

| Status | Meaning |
|---|---|
| Needs clarification | No request or approved record covers the day |
| Clarification requested | A reviewer asked the officer to explain (one bell notification) |
| Pending supervisor / Pending HR | A pending request covers the day |
| Approved leave / Approved duty | An approved record covers the day |
| Partly covered | Some working days are covered and some are not (My leave lists the open dates) |
| Conflicting types | A holiday or leave notice covered by duty, or a duty notice covered by leave |
| Clock-in during approved leave or duty | Both the punch and the approval are kept for review |
| Officer: not leave or duty | The officer said they were working, with a short explanation |
| … · source changed / removed in Outlook | The notice changed after a decision. Decisions stay until someone changes them |

1. **Officer, My leave → Absences in Outlook.** Choose the reason (Leave, Official duty or Neither). For leave or
   duty, **Use dates** fills the form. A notice crossing 31 December gives one button for each year, because a request
   stays within one year. The request sent is linked to the notice. **Link existing request** links a pending or
   approved request on the same dates. **Neither** asks for a short explanation. **Hide** affects only this list.
   The manual form still works when Outlook is unavailable.
2. **Supervisor or HR, Reports → Reconciliation:** Unresolved, Request pending, Approved leave or duty, Explained by
   officer, Conflicts and changes. **Ask officer** sends one notification without the note. The officer's answer
   is recorded and the reviewer is told. **Mark change reviewed** clears a source-changed flag. Reviewers cannot act
   on their own absences. The CSV gains `outlook_reconciliation`, and the PDF a Reconciliation line, with status and
   dates only. Notes stay on screen for the officer and scoped reviewers.
3. **Today → Leave follow-up** lists officers with an open or conflicting status today.
4. Test with a synthetic mailbox: a reply from 21 December 07:00 to 19 January 16:00. Request 21–31 December, then
   1–19 January. Check both links, the partial status between the two, one balance reservation when a SIG Holiday
   event covers the same dates, and no charge on 20 January.

### Scheduled Outlook automatic replies (1.1.17)

The existing Outlook reader also checks automatic replies for each enrolled officer.
Grant the Graph application `MailboxSettings.Read` with administrator consent and
check mailbox access. This uses the existing pilot switch, staff list and sync interval.
No new scheduled task or database migration is needed.

1. Set a time range in **Outlook → Automatic Replies** for a test account.
   No calendar category is required. Run **Sync now** under Outlook calendars.
2. During the time range, select **Today → Outlook now → Out of office**.
   Look for **Outlook automatic replies**, start and end times and the estimated return.
   The estimate uses the next scheduled shift starting at or after the end, skipping
   applicable holidays and non-working days. A same-day reply has no return estimate.
3. Open **Reports → Outlook activity → Out of office** to include both calendar and
   automatic reply entries. **Automatic replies only** narrows this to mailbox schedules.
   Check a covered working day, both exports, **Confirm day** and **Reopen day**.
   The schedule gives no reason for the absence. The Holiday filter, leave approval,
   balances and official attendance stay independent.
4. Disable replies and sync. The live notice should clear. Completed days remain in Reports.
   Replies without a scheduled time range do not create an absence.
5. Check **Kiosks & accounts → Outlook calendars** for mailbox warnings.
   The calendar-read command reports unavailable reply schedules separately. If access
   fails, check consent and mailbox scope. Calendar events remain available.

### Outlook in daily reports (1.1.16)

After the first successful calendar sync, open **Reports → Outlook activity → Holiday**.
Use the date range and officer filters to find a specific report. The officer must have
an eligible all-day Outlook event in the **SIG Holiday** category. Use **Leave** for
**SIG Leave** and **Out of office** for generic availability. The daily table, PDF and
CSV include the activity and its dates in Solomon Islands time. The existing holiday
field in the CSV is for public holidays. Staff activity appears in the final Outlook column.

Access requires report viewing and leave approval update permissions within the officer's
scope. Choose **Awaiting confirmation** and **Confirm day** to acknowledge a reported
holiday or leave day. To reverse this, select **Confirmed by reviewer** and **Reopen day**.
The system audits both actions. Officers cannot review themselves or future dates.
Approval, leave balances, attendance status and the summary report are unchanged.

The first sync covers today and the previous seven days. Successful reads refresh those
dates and preserve older history. A changed or cancelled event within that window loses
its old confirmation. Future dates use fresh calendar data up to 90 days ahead.
**No activity** means a covered day had no eligible event. **No calendar history** means
coverage is unavailable, including unlinked accounts and stale current data. Daily reports
retain their existing working-day rules. Check a synthetic holiday across two workdays
and compare both exports, then cancel it in Outlook and sync again.

### Workforce portal in 1.1.31

- **My Team → Team Overview & Calendar** shows supervisors their assigned unit and its child units plus direct and indirect reports. Check Day and Month, expected return dates and the Outlook availability indicators. Calendar eligibility and access rules still apply.
- **Administration → Manage SIG Applications** is for the Administrator. Add an owner-approved HTTPS URL, category, owner and optional logo. Select **All selected groups** for SIG AMIS and choose both `GrpSIGWorkforce-MOFT` and `GrpSIGAmis-MOFT`. Verify the group IDs before publishing. **Any one selected group** qualifies members of either group independently.
- Local application entries, logos, accounts and data do not travel with an update. The catalogue starts empty. To publish, edit the draft, set Status to Published and save. Each destination must still enforce its own access.
- Sign out and sign in again with Microsoft after the upgrade. Check **My Workspace → SIG Applications** with a direct member of both groups and a member of only one. Membership checks use Graph and cache results for 15 minutes. Local password accounts cannot open the launcher on UAT. Confirm an existing custom supervisor role still has the intended photo review permissions.

### Outlook calendars

**Off by default on a new installation. Existing installations retain their switch.** This release expands eligibility to all active staff with a unique Microsoft link. The former employee list no longer restricts reads. Application access membership does not determine calendar eligibility.

1. Before upgrading from the pilot, select **Disable calendar reads** in the existing administrator screen to review the expanded roster before the first scheduled run. Keep the old deployment settings available for rollback. Remove the obsolete employee list from the active configuration.
2. After upgrading, open **Kiosks & Accounts → Outlook calendars** as Administrator. Review eligible and excluded staff. Confirm the Graph application can read the intended mailboxes and check Exchange scope. Keep the separate approved-leave writer off for read-only use.
3. Choose 15, 30 or 60 minutes and select **Enable calendar reads** when ready for the full eligible roster. **Sync now** checks one officer. The existing `./uat.sh signins` job checks due calendars every 15 minutes. For a full check inside the application folder run `docker exec sig-trust-uat-attendance-api-1 php artisan attendance:calendar-read`. Review elapsed time, last success and warnings.
4. To stop further reads, select **Disable calendar reads**. Existing views clear on refresh. Keep reads off during rollback until the previous restricted roster has been restored.

**Test with a synthetic calendar.** Use the officer's primary Outlook calendar and normal
sensitivity. Create an all-day event marked Out of office and assign the category `SIG Holiday`
or `SIG Leave`. Use exact category names. An untagged Out of office entry stays generic.
`SIG Official Duty`, `SIG Training`, `SIG Travel` and `SIG Remote Work` describe the officer's
own work events. Free, tentative, declined and cancelled events are ignored. Private, personal
and confidential activity appears only as Busy. For a meeting whose name may be shared,
add `SIG Share Activity`. The title is checked live when a permitted reviewer selects **View activity**.
Remove that category, then request the title again to check it is hidden.

- **Today** shows active Outlook flags alongside the existing daily report for pilot officers in
  scope. Reviewers need report access and leave approval update permission. Verify another team
  cannot see the activity. A missing record still needs review. Outlook alone never excuses an
  absence, deducts leave or changes hours. Check time ranges in Solomon Islands time.
- **My leave** offers the officer upcoming all-day dates without overlapping pending or approved
  leave. Pick a suggestion or select two dates on the calendar. Check the working-day preview,
  adjust the form dates and confirm the calendar highlights move. Use separate requests for
  different years. Hide only dismisses the suggestion locally. The normal Send request button
  still submits for approval. Linking an officer-created event to later outbound writes is deferred.
- The reader checks 7 days back through 90 days ahead. On failure or when data is over five
  minutes past its interval, it hides old activity and shows the last successful read if known.
  Check the account link, app consent, Exchange scope, connectivity and scheduled job before
  retrying. Check that disabling reads leaves kiosk records and existing attendance totals intact.

**Today (from 1.1.14).** Open Overview → Today with Reports read access and a team, organisation,
acting or wider assignment. Choose a ministry or division, select a count or division name, then expand
an officer's name for events. The page refreshes every minute while visible. Check the last update time if
a refresh fails. Use Reports for earlier shifts, including overnight shifts that started yesterday.

Scheduled counts active staff on working days including leave and duty. Present includes qualifying
computer records. The live rate counts clock-ins among officers due after grace, excluding leave and duty.
Early arrivals count as present but enter the rate only when due. Late and review counts can overlap.
No clock-in alone does not prove absence. Event site selects people with an effective event there and
shows their full day. Staff have no assigned event site, so no site rate is calculated.

**Summary report (from 1.1.12).** On the Reports page, **Summary report** shows the attendance of everyone the
user may see, for a month, a quarter, a year or chosen days, and one unit or all. Each measure is compared with
the period before (the month, quarter or year before, or as many days just before):

- attendance rate: days with a clock-in, out of the working days less leave and duty days;
- unexplained absent days: no clock-in, no leave and no accepted reason (it includes forgotten clock-ins);
- late without a reason, and the average minutes late;
- hours worked of the hours expected, and days without a clock-out;
- usual first IN and last OUT;
- how the attended days were recorded: kiosk card, wallet, computer sign-in, web, manual entry or correction;
- a table of units.

Each measure has a band: **Good**, **Watch** or **Concern**. A band is a prompt for a conversation, not a
decision. A measure needs at least 10 days to get a band (5 days in 1.1.12). The bands are set under `performance` in
`config/attendance.php`:

| Measure | Good | Watch | Concern |
|---|---|---|---|
| Attendance rate | 95% or more | 90% to 95% | below 90% |
| Unexplained absent days | none | up to 2 a quarter | more than 2 a quarter |
| Late without a reason | 5% of days or less | up to 15% | over 15% |
| Hours worked of expected | 95% or more | 85% to 95% | below 85% |
| Days without a clock-out | 5% or less | over 5% | never (from 1.1.13) |

The unexplained-day limits scale with the length of the period.

From 1.1.13, a day without a known leaving time does not count against anyone's hours: a "Missing OUT", or a
computer sign-in without an official clock-out. The report shows how many days were left out. Computer sign-in days
are also left out of "days without a clock-out", because Windows records no sign-out.

The number of staff in each band and the **watch list** (everyone with a Concern, and why) are shown only to
roles with the new permission **Attendance performance**. 1.1.12 gives it to supervisors (their team), HR
officers and ministry administrators (their organisation), and the Administrator. Custom roles get it on the
Roles page. **Show days** on the watch list opens the person's days in the report below.

A day whose only clock-in was rejected at the photo check counts as unexplained from 1.1.13, until it is corrected
or has an accepted reason.

**One person's attendance (from 1.1.13).** Click a name on the watch list, or **Attendance** next to a person on the
People page. It shows the bands and reasons, a calendar with a letter for each day, the last 12 months, usual times,
leave and reasons by category, and a PDF. It needs the "Attendance performance" permission, and only people in the
user's scope open. Each view and download is in the audit log. Every officer sees the same page about themselves
under My attendance, **My summary**, and can explain a day or request a correction there.

**From 1.1.19:** My attendance opens on My summary with Period **Year** and the current year. The calendar letters
are **P** (kiosk or in person), **C** (lighter green: computer sign-in only; a kiosk or in-person record on the same
day always counts first), **R** (leave asked for, waiting for a decision) and **V** (approved leave or duty, also on
days still to come). The Summary report has an **Officer** filter that opens the same page for one officer.

**Official clock-out (from 1.1.6).** HR officers and administrators set this for each work schedule on the
Schedules page with the box **Official clock-out**. When someone clocks in and does not clock out, the end of the
schedule (for example 16:30) is recorded as their clock-out once the official hours are over. The day then counts as
present, flagged "Official clock-out", instead of "Missing OUT". If the person clocks out themselves, that time is
used. If they come back after the official end, clock in again and clock out, the first session ends at the
official end and their later clock-out ends the day. For Windows sign-ins, which have no sign-out, the official end
is the clock-out unless they signed in again after it. The box is off by default, so nothing changes until a
schedule turns it on.

**Disable or delete a staff record (from 1.1.5).** On the People page, HR officers, ministry administrators
and the Administrator can use **Disable** next to a person's status. A reason is optional. A disabled person
cannot clock in or sign in, and their linked accounts are turned off. **Enable** turns the record and those
accounts back on. **Delete** works only on a disabled record. It removes the person from staff lists and reports,
but keeps their attendance history. Deleted records can be restored under **Deleted items**, and come back
disabled. The registry file, the Entra ID sync and group syncs never undo a disable or delete, and a group never
re-adds a deleted person. Nobody can disable their own record.

**Entra ID groups for each unit (from 1.1.4).** On the Organisation page, choose a ministry, division or unit,
then **Attach an Entra ID group** with the group's Object ID. Find it in the Entra admin centre under Groups,
then the group, then Overview. For example, attach MoFT-AllStaff `2d1d2a8e-34fb-4ec0-810a-d2bf2b0302a6` to the
Ministry of Finance and Treasury. Once a group is attached, the sync reads only the attached groups, not the whole
tenant. `ENTRA_SYNC_GROUP_ID` is then not used. Each group has these settings:

- **Add members who have no staff record:** off means only existing staff are linked, by employee number or work
  email. On means every member becomes staff of the unit. A member without an employee number in Entra ID gets a
  number like `E-3F2A9C1B7D`. Such a member can also sign in with Microsoft before the next sync.
- **Placement:** place members who are in no unit yet, keep members in this unit or a unit below it, or do not
  place members.
- **Supervisors from Entra managers:** a supervisor chosen by HR is always kept.
- **Pause** and **Detach**. Detaching removes and moves nobody.

HR officers and ministry administrators attach, change and sync only the groups of their own units. The
Administrator can do this for every unit. If a person is in groups of a unit and of a unit above it, the lower unit
is used. A member who leaves the group is marked removed. HR-entered staff only lose the link. The hourly
`./uat.sh sync` reads all attached groups. This needs the Microsoft Graph application permission
`GroupMember.Read.All` with admin consent, as well as `User.Read.All`.

**Windows sign-ins as a secondary clock-in (from 1.1.3).** On a working day with no kiosk record and no
leave, the first Windows sign-in on the MoF network counts as the clock-in and the last one as the
clock-out. The day shows as present with the flag "From computer sign-in". Late arrivals are still
flagged. A kiosk record always wins, and the sign-ins are then shown as evidence only. Entra ID records
sign-ins but not sign-outs, so the clock-out is the last time the person signed in. Early departure is
not flagged from sign-ins. Only sign-ins from the office network, by linked employees, are stored, and
the IP address is not kept.

To turn it on:

1. The tenant needs an Entra ID P1 licence; the sign-in log needs it.
2. In the app registration, a Global Administrator adds the Microsoft Graph Application permission
   `AuditLog.Read.All` and grants admin consent.
3. The MoF network team gives the public addresses that office computers reach Microsoft from. Put them
   in `uat.env` as `ENTRA_SIGNIN_NETWORKS=` in CIDR form, separated by commas. Then run `./uat.sh start`.
4. Run `./uat.sh signins` and check the counts. Add this line to the crontab:
   `*/15 * * * * cd /opt/sigtrust/sig-trust-uat && ./uat.sh signins >> backups/signins.log 2>&1`

Tell staff before turning it on: their Windows sign-in times are then part of their attendance record.

**Annual leave workflow (from 1.1.26).** Installing the update does not change who approves leave. To move to the
workflow published under **Workflows**:

1. Set up the ICTS pilot (table above), check the draft, and have a second person publish it. Publishing alone does
   not use it while the setting is `off`.
2. Set `ATTENDANCE_LEAVE_WORKFLOW=check` and run `./uat.sh start`. The supervisor and HR still approve each request.
   **Workflows** shows, for each new Annual Leave request, who was asked and who the workflow would have asked.
   Nobody is notified by the check. Steps nobody could take are marked.
3. HR and the Director review the differences. Correct supervisors, teams or logins.
4. When they agree, set it to `on` and run `./uat.sh start`. Requests sent before that keep the approval they started
   with. To go back, set `off`: requests already on the workflow finish on it.

**Background work.** `./uat.sh reminders`, every 5 minutes, now also reminds about late approval steps, reads the
Application access groups, and refreshes the directory when each is due (the directory only with
`WORKFORCE_REPORTING_ENABLED=true`). It needs the cron line of 1.1.25: `crontab -l` must show `uat.sh reminders`;
if not, run `./uat.sh reminders-schedule`. Failures are in `backups/reminders.log`.

**Web clock-in with photos (from 1.1.25).** Officers clock in and out on **My attendance** with two photos
from the computer's camera: one facing the camera, matched to their HR-confirmed photo, and one with the head
turned to the side the page asks (left or right, at random). From 1.1.32 the officer chooses **Take photo** once
and the page takes the second photo by itself after 4 seconds. Plan: `docs/web-clock-and-location.md`.

- **Where it came from:** each web clock-in is recorded as **on site**, **remote** (the VPN: allowed, shown as
  "Remote") or **network not known**, from the address SIG TAMS sees. Put the internal ranges in `uat.env`
  (CIDR, comma separated), then `./uat.sh start`:
  `ATTENDANCE_WEB_CLOCK_ONSITE_NETWORKS=` (office and provincial networks) and
  `ATTENDANCE_WEB_CLOCK_REMOTE_NETWORKS=` (the VPN address pool). Until then every web clock-in shows
  "network not known"; nothing is refused.
- **Photo check:** a clear match with the head turn seen counts at once. Anything else (no match, no face,
  head not turned, no HR-confirmed photo, face service down) still counts and waits in **Card reviews**
  (Corrections page) with both photos, like a kiosk card clock-in.
- **Photos are deleted after 90 days** (`ATTENDANCE_WEB_CLOCK_PHOTO_DAYS`), unless the clock-in still waits
  for review. The face result and the review decision stay.
- **Reminder to clock out:** from 15 minutes before the schedule ends (`ATTENDANCE_CLOCKOUT_REMINDER_MINUTES`,
  0 turns it off), the bell and email. `./uat.sh reminders` also deletes the old photos. Run it every 5 minutes,
  once, as `sigtrust`: `./uat.sh reminders-schedule`. Check it with `tail backups/reminders.log`.
- **Turn it off:** `ATTENDANCE_WEB_CLOCK=false` in `uat.env`, then `./uat.sh start`. Without the head-turn
  prompt: `ATTENDANCE_WEB_CLOCK_PROMPT=false`.

Tell staff before using it: a photo is taken at each web clock-in and clock-out, and the network type is recorded.

**People linked later (1.1.8).** Sign-ins are kept only for people already linked to their Microsoft
account. When someone is linked later, by the Entra ID sync or when they first sign in to SIG TAMS, the
next run reads their sign-ins of the last 7 days (`ENTRA_SIGNIN_LOOKBACK_DAYS`) as well, so their earlier
days fill in. The same happens when a record is linked to another account. To read everyone's sign-ins
again, for example after changing `ENTRA_SIGNIN_NETWORKS`:

```bash
./uat.sh signins --days 14
```

`N` is 1 to 30; Entra ID keeps sign-ins for 30 days. Sign-ins already stored are not stored twice.

**Update to a new package:** check the file with `sha256sum -c` first. Then, as the user `sigtrust`:

```bash
cd /opt/sigtrust/sig-trust-uat
./uat.sh backup
```

When the backup says `OK`, then:

```bash
tar -xf /var/tmp/sig-trust-uat-<new version>-update.tar -C /opt/sigtrust
./uat.sh start
```

Run the backup on its own line: the `uat.sh` of 1.1.1 and older reads the next pasted lines during the backup.

A package with `-update` in its name has only the application images that changed. The server re-uses the
images it has already (`images/IMAGES` lists them). Use it only on a server that has the version before. If
images are missing, `start` says so and changes nothing. A package with `-offline` has everything, for a new
server.

`uat.env`, `certs/`, `runtime/` and `backups/` stay as they are.

## 10. If something goes wrong

| Problem | Solution |
|---|---|
| SSH stops when Docker starts | Docker uses addresses of the office network. On the console of the server: `sudo systemctl stop docker.socket docker`, then `sudo ip link delete docker0`. SSH works again. Set `/etc/docker/daemon.json` (section 5), then start Docker |
| `Docker does not answer` | Log out and log in again after `usermod`, or run `sudo systemctl start docker` |
| `The certificate is not valid for ...` | The certificate does not have all 3 names. Use the `*.sig.gov.sb` certificate, or ask for one with the 3 names |
| `The certificate chain is not complete` | Add the intermediate certificates to `certs/server.crt`, after the server certificate |
| `ports are not available`, or port 80 or 443 is in use | Another web server runs. Find it with `sudo ss -ltnp`, then stop it |
| The status is OK on the server, but a staff computer cannot open the page | Check DNS (section 2) and the network firewall (section 8) |
| The browser shows a certificate warning | The computer does not trust the CA (section 3) |
| The wallet cannot add the credential | Is the phone on the office Wi-Fi? Is it the UAT wallet for this domain? An offer works once, for 15 minutes: make a new one |
| `The package is damaged` | The copy is not complete. Copy the file again and check it with `sha256sum -c` |
| `The images were not loaded` | The disk is full, or Docker stopped. Check `df -h`, then run `./uat.sh start` again |
| `The issuer or verifier name changed` | The keys have the old names. Use the old domain, or `./uat.sh reset` and install again |
| A part does not start | `./uat.sh logs <part>`. The parts are in `compose.yaml` |

## 11. Limits of this version

| Limit | Meaning |
|---|---|
| **Made-up data only** | The use of real staff data (names, photos, leave documents) needs approval first |
| No email | `ATTENDANCE_MAIL_DRIVER=off`: people see their notifications in SIG TAMS only. Email through Microsoft 365 needs internet access to Microsoft |
| Wallet credentials cannot be revoked | SIG TAMS checks at each clock-in that the person is still employed. Another verifier does not know |
| No second factor for local accounts | Use Microsoft sign-in for that (needs internet access to Microsoft) |
| SQL Server Developer edition | Free for tests only. Production needs a licence or another edition |
| No internet | Ubuntu and Docker get no security updates. Ask the server team for an internal update server |
| Keys are files on the server | There is no hardware key store (HSM) |
| Wallet and kiosk app | One app works with one server only. The UAT wallet and the development wallet are separate apps (`sb.gov.sig.trustwallet.uat`), so a phone can have both |

---

# Part 2: Deployment record

## 12. Status

| Item | Status |
|---|---|
| Offline package | 1.1.1 is made and tested without internet (section 19) |
| Package 1.1.1 on the server | To do: the copy stopped, because the build computer lost its connection to the server |
| Docker on the server | To do: needs `sudo` on the server (section 17) |
| SIG Digital Trust on the server | To do |
| DNS | Done: `sigtime-uat`, `issuer-uat` and `verify-uat.sig.gov.sb` point to `192.168.4.87` on all 3 DNS servers. **`sigtams-uat` (1.1.20) and `workforce-uat.sig.gov.sb` (1.1.28) also point there** |
| Certificate | To do: the `*.sig.gov.sb` certificate, with the approval of its owner |
| Wallet app | SIG Identity UAT wallet (`SIG-Identity-0.22.1-sig.6-uat.apk`, 64-bit Android phones), from `https://workforce-<domain>/get`: to be tested on a phone |

## 13. The UAT server

| Server item | Value |
|---|---|
| Name | `sig-icttimeapp1` (`sig-icttimeapp1.mof.gov.sb`) |
| Address | `192.168.4.87/23` |
| System | Ubuntu 24.04.5, 4 CPU cores, 8 GB memory, 39 GB free disk |
| Internet | None, except `login.microsoftonline.com` and `graph.microsoft.com` (HTTPS works, checked 20 December 2026). The clock is correct (NTP) |
| Administrator | `timetrack` (sudo with password) |
| Domain | `uat.sig.gov.sb` |
| Issuer | `did:web:issuer-uat.sig.gov.sb` |
| Folder | `/opt/sigtrust/sig-trust-uat`, owner `sigtrust` |

## 14. Decisions

| Decision | Reason |
|---|---|
| Use our own Docker Compose package and script (`uat.sh`), like the CRVS UAT server | One server, and one set of commands to install, check, back up and restore |
| The server is the issuer | Credentials do not depend on another computer |
| Install completely offline | The server has no internet access |
| Use `10.250.220.0` to `10.250.239.255` for containers, the same as CRVS | The standard Docker addresses are in use on the office network. The range is reserved already for the CRVS server |
| Use names with a dash (`workforce-uat...`), not a dot | A certificate for `*.sig.gov.sb` covers one level of names only |
| SQL Server memory 2 GB | The server has 8 GB |
| HR officers issue credentials in SIG TAMS; the issuer portal is only on the server | Each issue has a named person in the audit log |
| Separate database logins for each part, never `sa` or `postgres` | A fault in one part cannot change the data of another |

## 15. Container addresses

| Use | Range |
|---|---|
| Docker's own network (`docker0`) | `10.250.220.0/24` |
| Other container networks | `10.250.224.0/20`, in parts of 256 addresses. SIG Digital Trust uses `10.250.225.0/24` and `10.250.226.0/24` |

Each part has a fixed address (from package 1.1.1), so the addresses stay the same after a restart:

| Part | Address |
|---|---|
| Gateway (ports 80 and 443 of the server) | `10.250.225.10` |
| SIG TAMS web app (`attendance-web`) | `10.250.225.20` |
| SIG TAMS API (`attendance-api`) | `10.250.225.21`, and `10.250.226.21` on the face network |
| SIG TAMS database, SQL Server (`attendance-db`) | `10.250.225.22` |
| Face check (`face-service`) | `10.250.226.23`. Its network has no way out of the server |
| Issuer database, Postgres (`database`) | `10.250.225.30` |
| Cache, Redis (`redis`) | `10.250.225.31` |
| Issuer (`certify`) | `10.250.225.32` |
| Verifier (`verify-service`) | `10.250.225.33` |
| Verifier page (`verify-ui`) | `10.250.225.34` |
| Issuer portal (`issuer-portal`) | `10.250.225.35` |

These addresses stay inside the server, so CRVS and SIG Digital Trust can use the same range on their own
servers. The network team must still reserve the range, so that nobody gives these addresses to office
computers.

## 16. Problems and solutions

| Problem | Cause | Solution |
|---|---|---|
| SSH stopped on the CRVS server when Docker started | Docker took `172.17.0.0/16`, and the office Wi-Fi uses `172.17.200.0/24` | This package sets the container addresses before Docker starts (section 5) |
| The first install files (1.0.0) did not set the container addresses | Made before the lessons of the CRVS server were applied | Replaced by 1.1.0 before Docker was installed |
| `*.gov.sb` names | The wildcard certificate is for `*.sig.gov.sb` | One `DOMAIN` setting, names with a dash |
| DNS records made for the first names (`trust-issuer-uat`, `trust-verify-uat`) | The names changed during the planning | Domain `uat.sig.gov.sb`, without "trust": `sigtime-uat` already fits, 2 new records needed |

## 17. Next steps

1. Copy package 1.1.1 to `/var/tmp` on the server and check it.
2. As `timetrack`, with the password: extract it to `/opt/sigtrust` and run `install-server.sh` (sections 4
   and 5).
3. As `sigtrust`: `./uat.sh init`, set `DOMAIN`, `./uat.sh init`.
4. Add the certificate, or `./uat.sh make-test-ca` for a first test.
5. `./uat.sh start` and `./uat.sh status`.
6. Build the UAT wallet app for the domain. Test the full path with a phone: issue, add to the wallet, show to
   the verifier.
7. Restart the server, wait 5 minutes, and run `./uat.sh status`.
8. Run `./uat.sh backup`, and copy the result to a different, safe computer.

## 18. Requests to other teams

| Team | Request |
|---|---|
| Network | Finished: the DNS records of the 3 names. `trust-issuer-uat` and `trust-verify-uat` are not used: they can be deleted |
| Network | Reserve `10.250.220.0` to `10.250.239.255` (the same request as for the CRVS server) |
| Network | Permit ports 80 and 443 to the server from the office network only |
| Server | Supply Ubuntu and Docker security updates, for example from an internal update server |
| Certificate owner | Approve the use of the `*.sig.gov.sb` certificate on this server |

## 19. Package versions and tests

| Version | Change | Use |
|---|---|---|
| 1.0.0 | Two files (package and images). Docker separately, without the container addresses | Copied to `~/sig-trust-upload` on the server, never installed. Replaced |
| 1.1.0 | One offline file with Docker, `install-server.sh`, the container addresses, one `DOMAIN` | Tested, never installed. Replaced by 1.1.1 |
| **1.1.1** | A fixed address for each container | **Use this one for each new installation** |
| **1.1.2-update** | Microsoft accounts without an employee number are linked by email to staff that HR entered (section 9). HR can change a staff email. Optional `email` column in the employee file. The verifier starts again after a backup or restart when `certs/ca.crt` exists. `backup` and `sync` no longer read pasted lines | **Update for 1.1.1** (0.22 GB) |
| **1.1.32-update** | **Web clock-in with one click:** the officer chooses Take photo once; the page then shows which way to turn the head, counts down 4 seconds and takes the second photo by itself. The face circle is in the middle of the picture on all camera screens. Attendance Corrections names the two web photos. No database change. | Update for 1.1.31 |
| **1.1.31-update** | Application logos up to 512 KB are accepted by the gateway. Includes the 1.1.29 Outlook changes, My Team day and month availability, SIG Applications, and browser tab titles. Migrations 000200 and 000201 create the empty application catalogue. Follow the [Outlook rollout](#outlook-calendars) before installation. | **Direct update for 1.1.28.** 1.1.29 and 1.1.30 were never installed: skip them |
| **1.1.29-update** | Outlook availability for active staff with unique Entra links, independent of application access groups. Review [calendar rollout](#outlook-calendars) before upgrading. The existing enable switch carries over. No new database migrations. | **Update for 1.1.28** |
| **1.1.28-update** | **New address `https://workforce-<domain>`** (was `sigtams-`): read "Moving from sigtams- to workforce-" in section 2 first. The old addresses keep working. **Portal:** menus in groups; **Home**; **Announcements & Circulars** with Manage Notices (email copies go out through `./uat.sh reminders`, up to 25 every 5 minutes); **My Requests**, **My Approvals** with a count, **My Team** with a calendar, and **My Documents**. Web clock-in shows on My Attendance only, not on My Identity. **Offices and teams:** **Add office or team** offers every ministry, division and unit. Migrations 000190 to 000192 | **Update for 1.1.27** |
| **1.1.27-update** | **People page:** the Employees list filters by ministry, division and unit or team. **Attendance today, Reports and Summary report:** the unit list is a tree (ministry, division, unit), and the officer list follows the unit chosen. **Corporate Services officer:** a new role that sees reports, staff, teams, schedules and leave records of its ministry or division and changes nothing, with `./uat.sh seed CorporateServicesSeeder`. **Approval workflows:** each kind of workflow filters by ministry, division, unit and status, and **Add workflow** opens a window to choose the unit. **Accounts:** the same filters on the Administration page; an account is found by its own unit or the unit of its staff record. **Modules:** the same filters, and for the unit chosen, whether each module is on there and which setting it follows. **Change setting** opens a window for the unit, the setting and the approval reference. **View as:** the Administrator can look at Workforce as an HR officer or Corporate Services officer of any ministry, division or unit, without changing anything. People with view-only access no longer see buttons they cannot use. Migration 000180 | **Update for 1.1.26** |
| **1.1.26-update** | **SIG Workforce**: new name, logo and colours. **Organisation, directory and workflow** (section 9), all off until switched on: reporting lines and staff directory read from Entra groups, Modules, Workflows, Application access (monitor only, nobody is blocked), and the ICTS setup (`./uat.sh seed IctsWorkforceSeeder`). **Leave approval stays with the supervisor and HR**: `ATTENDANCE_LEAVE_WORKFLOW` is `off`; `check` compares without changing anything. Changed for everyone at once: the Annual Leave form and its PDF, the **My Identity** tab, and the names of the pages. Also the Advisor role (attendance only), account search, and site delete and restore. `./uat.sh reminders` does the new background work. Migrations 000030 to 000170 | **Update for 1.1.25** |
| **1.1.25-update** | **Web clock-in with photos** on My attendance (section 9): a photo facing the camera matched to the HR photo, and a second with the head turned left or right as asked; recorded as on site, remote (VPN, allowed) or network not known; doubtful ones wait in Card reviews; photos deleted after 90 days; reminder to clock out (`./uat.sh reminders-schedule` once). The face service also returns the face landmarks. Migration 000029. **After installing:** `./uat.sh reminders-schedule` | **Update for 1.1.24** |
| **1.1.24-update** | Sign-in page: with Microsoft sign-in on, the username and password fields are behind the link **Sign in with a username and password** (without Microsoft sign-in they show as before). No wallet in the package: the server keeps the SIG Identity APK from 1.1.23. No database change | **Update for 1.1.23** |
| **1.1.23-update** | **Get SIG Identity:** staff download the SIG Identity wallet from `https://sigtams-<domain>/get` (no sign-in; Android phones; iPhones see how to clock in without it). QR code in My attendance; printable poster and the setting **Offer SIG Identity download** in Kiosks & accounts. The package carries the 64-bit APK (`app/wallet/`). `./uat.sh status` checks the download. No database change | **Update for 1.1.22** |
| **1.1.22-update** | The wallet is **SIG Identity** (plan: `docs/sig-identity-implementation.md`): the issuer is shown as "SIG Identity Issuer" and the card as "SIG Employee Credential" (no "(UAT)"), and the card carries the officer's HR-confirmed photo, cropped to the face. Officers issue their card again to get the new names and the photo. The gateway and the issuer accept the larger requests a photo makes (64 KB headers). "SIG Identity" in the SIG TAMS screens. Install the wallet `SIG-Identity-0.22.1-sig.6-uat.apk` on test phones (remove SIG Trust Wallet first). No database change | **Update for 1.1.21** |
| **1.1.21-update** | Nightly backup to the Windows file share `\\192.168.5.229\sql-backup\sig-tams` (section 9): `./uat.sh backup-share`, `backup-upload`, `backup-schedule`; 02:00 Honiara time, 30 kept on the share and 7 on the server, not encrypted. New small image `sig-backup-upload` (smbclient; the server has no SMB tools). `status` shows the last copy. No database change | **Update for 1.1.20** |
| **1.1.20-update** | SIG TAMS moves to `https://sigtams-<domain>` (was `sigtime-<domain>`). The old name keeps the API for kiosk tablets and sends browsers to the new name; `./uat.sh status` checks both. **Before installing:** DNS record `sigtams-uat.sig.gov.sb` → `192.168.4.87`, and redirect URI `https://sigtams-uat.sig.gov.sb/attendance/api/v1/auth/entra/callback` added to the Entra app registration (keep the old one). Not ready yet: add `ATTENDANCE_NAME=sigtime` to uat.env. Everyone signs in once again. No database change | **Update for 1.1.19** |
| **1.1.19-update** | My attendance opens on **My summary** for the current year. Day by day: **P** present at the kiosk or in person, **C** (lighter green) present by computer sign-in only (a kiosk record always wins), **R** leave asked for and waiting, **V** also on approved leave still to come; the same letters in the PDF. Summary report: **Officer** filter (with Attendance performance) shows one officer's summary and PDF for the same dates. **Clock in with QR** in My attendance (My days): officers show, print or save their card's QR; with no photo on record they take one with the camera (once), then create their QR. Kiosk clock-ins against a photo the officer took go to review until HR confirms it on the People page (section 9). Adds the photo source `self_service` | **Update for 1.1.18** |
| **1.1.18-update** | Outlook leave reconciliation: officers apply, link a request or explain from My leave; Reconciliation filter, clarification requests and change review in Reports; status in Today, PDF and CSV (section 9). Duplicate submissions are blocked per officer; the Outlook writer runs once per record. Adds `outlook_notices` and `outlook_notice_links`. Renamed **SIG TAMS** with the new logo (the address `sigtime-<DOMAIN>` stays). Summary report on its own page with From and To dates, and unaccounted hours (days). Daily reports up to 366 days | **Update for 1.1.17** |
| **1.1.17-update** | Scheduled Outlook automatic replies in Today and Reports, estimated returns, daily review and exports (section 9). Uses `MailboxSettings.Read`. | **Update for 1.1.16** |
| **1.1.16-update** | Outlook history, date and activity filters, daily PDF and CSV, audited confirmation by day (section 9). Adds `outlook_report_days`. | **Update for 1.1.15** |
| **1.1.15-update** | Optional read-only Outlook pilot, scoped Today activities, My leave calendar and administrator sync controls (section 9). Disabled by default. No database migration. | **Update for 1.1.14** |
| **1.1.14-update** | Today dashboard with scoped counts, division rates and event site activity (section 9). No database change. | **Update for 1.1.13** |
| **1.1.13-update** | One person's attendance page and PDF, and "My summary" for each officer (section 9). Summary report: computer sign-ins and missing clock-outs no longer lower the hours or put staff in Concern; a day with only a rejected photo check counts as unexplained; bands need at least 10 days (was 5). `./uat.sh start` waits until SQL Server has opened its databases (before: "The attendance database was not made") | **Update for 1.1.12** |
| **1.1.12-update** | Summary report (was "Summary for Director / PS"): month, quarter, year or chosen days, compared with the period before. Good / Watch / Concern bands, how days were recorded, units, staff by band and a watch list (new permission "Attendance performance"). PDF and CSV for Excel (section 9) | **Update for 1.1.11** |
| **1.1.11-update** | Fixes "Request failed (NOT_FOUND)": Disable and Enable on the People page (since 1.1.5; only Delete had a route), and restoring a deleted account under Deleted items (1.1.10). New route self-test | **Update for 1.1.10** |
| **1.1.10-update** | Organisation page: the Administrator edits, disables, removes from HR and deletes HR officers; deleted accounts are restored under Deleted items (section 9) | **Update for 1.1.9** |
| **1.1.9-update** | Add employee needs the work email. New `./uat.sh seed SigIctsStaffSeeder`: the 34 SIG ICT Services staff into SIG-ICTS (section 9) | **Update for 1.1.8** |
| **1.1.8-update** | Computer sign-ins: people linked to their Microsoft account later get their sign-ins of the last 7 days read, so earlier days are not missing (section 9). New `./uat.sh signins --days N` | **Update for 1.1.7** (0.22 GB) |
| **1.1.7-update** | Scheduled jobs write the time of each run (and "skipped" with the reason) to their logs, and do not run during a backup. Guide: the backup is `0 14` in cron (01:00 Honiara, server clock is UTC). No new images | **Update for 1.1.6** |
| **1.1.6-update** | Official clock-out per work schedule: the schedule's end time is the clock-out when nobody clocked out (section 9) | **Update for 1.1.5** (0.22 GB) |
| **1.1.5-update** | HR can disable, enable and delete staff records on the People page, and restore them under Deleted items. Syncs never undo it (section 9) | **Update for 1.1.4**: install 1.1.4 first (0.22 GB) |
| **1.1.4-update** | Entra ID groups attached to units on the Organisation page. The sync reads only those groups. HR officers manage the groups of their own units. Members can be added as staff, placed, and given supervisors from Entra managers (section 9) | **Update for 1.1.3**: install 1.1.3 first (0.22 GB) |
| **1.1.3-update** | Windows sign-ins on the MoF network as a secondary clock-in and clock-out, flagged "From computer sign-in" (section 9, off until `ENTRA_SIGNIN_NETWORKS` is set). New `./uat.sh signins`. Fix: the Entra ID sync read only the first 999 users; it now reads them all | **Update for 1.1.2**: install 1.1.2 first (0.22 GB) |

The package files are too large for git. They are in `deploy/uat/dist/` on the build computer. Each one has a
`.sha256` file to check the copy. To make a package, run `python3 deploy/uat/build-package.py --folder`, test
the folder, then run the same command with `--pack`.

| File | SHA-256 |
|---|---|
| `sig-trust-uat-1.1.0-offline.tar` (2.45 GB) | `0ac3b31556829036240b1b2470423cfdda46f3d497e9533a5133f815c3b899b2` |
| `sig-trust-uat-1.1.1-offline.tar` (2.45 GB) | `579e506d565f14d3612ad138cb11a261f6374824bcf30f10d1b2f4d0ad3b8bad` |

**Tests of 1.1.0 on the build computer, 18 December 2026, in a clean Ubuntu 24.04 container without any network
access** (it had only the tools of a standard Ubuntu server):

| Test | Result |
|---|---|
| Check and extract the offline file, sections 4 and 5 | Passed |
| `install-server.sh`: Docker 29.10.2 from the package, `docker0` on `10.250.220.1/24`. A second run is safe | Passed |
| `./uat.sh init`, `make-test-ca`, `start`: 11 images loaded, 11 of 11 parts run, all status checks | Passed |
| Container addresses `10.250.225.0/24` and `10.250.226.0/24` | Passed |
| Issue a wallet credential (`test-issuance.py`): 32 checks, with signature, changed copy refused, single-use codes | Passed |
| No part tried to reach the internet (logs) | Passed |
| Restart of Docker (like a server restart): all parts start again, all status checks | Passed |

Package 1.0.0, with the same application images, also passed the attendance, leave, kiosk, absence,
permissions, identity, backup and restore tests on 17 December 2026.

**1.1.1, same day, same clean container without network, with `DOMAIN=uat.sig.gov.sb`:** install, start, all status
checks passed, and each of the 11 parts had its fixed address (section 15).

**1.1.2-update, 20 December 2026, clean container without network:** 1.1.1 installed, backup, update, start: all
status checks passed. Stop and start of the same containers: passed (before the fix the verifier restarted without
end). Entra self-test 53 of 53, employee file email tests 5 of 5. Backup pasted with a next line: the line ran.

**Not tested yet:** the real server, phones with the UAT wallet, and the guide steps that need `sudo` with a
password.

## 20. Record of events

| Date | Event |
|---|---|
| 17 December 2026 | Package 1.0.0 made and tested on the build computer: all status checks, the attendance, leave, kiosk, permissions and identity tests, backup and restore |
| 17 December 2026 | Server checked: Ubuntu 24.04.5, 8 GB memory, no internet, no Docker. Package 1.0.0 copied to `~/sig-trust-upload` |
| 18 December 2026 | The names changed to `.sig.gov.sb`. Package 1.1.0 made like the CRVS package: one offline file, Docker addresses set before Docker starts |
| 18 December 2026 | 1.1.0 tested in a clean Ubuntu 24.04 container without network: install, start, credential issue, restart. All passed |
| 18 December 2026 | DNS checked: `sigtime-uat`, `trust-issuer-uat` and `trust-verify-uat` point to `192.168.4.87` on 3 DNS servers. Domain set to `uat.sig.gov.sb` (without "trust"): `issuer-uat` and `verify-uat` requested |
| 20 December 2026 | The server reaches `login.microsoftonline.com` and `graph.microsoft.com`: Microsoft sign-in is possible (tenant `dc3ff152-48e0-4809-a720-95d93ed9fb60`, app `10b3ef92-a3c8-4dea-9972-455c73d1c8ac`) |
| 18 December 2026 | Package 1.1.1: a fixed address for each container. Tested without network: all checks passed |
| 18 December 2026 | DNS records `issuer-uat` and `verify-uat` added. All 3 names correct on all 3 DNS servers |
| 18 December 2026 | Copy to the server stopped: no connection from the build computer to `192.168.4.87` |
