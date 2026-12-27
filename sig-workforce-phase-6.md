# SIG Workforce Phase 6 implementation plan

**6A through 6A.2, 6B.2 My Requests, 6B.3 My Approvals, 6B.4 My Team and 6B.5 My Documents deployed locally · Remaining 6B and 6C planned · 27 December 2026 · ICTS pilot, Ministry of Finance and Treasury**

[Main implementation roadmap](sig-workforce-implementation.md#delivery-roadmap) · [Officer guide](docs/officer-guide/README.md)

## Outcome

An officer can start a request, follow it through approval and retrieve the result from one place. A reviewer can find the work waiting for them, even when another ministry initiated it. A supervisor can see who is on duty without opening confidential personnel files.

**Local release.** Phase 6A reorganises existing pages into six groups. Services stays hidden until the catalogue is ready. The portal now opens Home on a normal sign-in. Direct links still open the requested page. The existing permissions, sign-in and published workflows remain in place.

**Checks on 27 December 2026.** The production web build passed. Run `node tests/navigation.mjs` from `apps/attendance-web` for ten permission profiles. All 94 API tests passed with 1,792 assertions. Local Chromium checks covered an administrator and an officer, desktop header widths from 1,200 to 1,920 pixels, mobile menus, Escape, Back, leave tab reload, identity, reporting lines, preview-only mail, and request links for an authorised and an unrelated employee.

[Desktop header](docs/workforce-navigation/sig6a-header.png) · [Mobile menu](docs/workforce-navigation/sig6a-menu.png) · [Administrator guide](docs/workforce-pilot.md#phase-6a-navigation-in-local-docker)

**Before UAT.** Complete the remaining pilot role checks and a full browser walkthrough of the published ICTS route using test records. The automated API tests cover return, resubmission and certificate access. No real leave decisions were made during the browser checks.

**My Employment is out of scope.** The existing HR and payroll portal remains the destination for employment records, salary information and payslips. Workforce can link to it. The internal Payroll Headcount Check remains available to authorised staff for attendance reconciliation.

## Target navigation

Home sits above seven collapsible groups. The menu below shows the full range of destinations across roles. A person sees only the entries they can use. The phase column identifies when to expose each entry.

| Group | 6A · Existing destinations | 6B and later · New destinations |
|---|---|---|
| **Home** | 6A.1 personalised Home | Add shortcuts as new services become available |
| **My Workspace** | Announcements & Circulars, My Attendance, My Leave, My Identity | 6B.2 My Requests (built), 6B.5 My Documents (built) |
| **Tasks & Approvals** | Leave Approvals, Attendance Corrections, Absence & Lateness, Supervisor Confirmations, Stand-ins | 6B.3 My Approvals with a count of actionable items (built) |
| **Services** | Hide until a catalogue is available | 6C Service Catalogue with enabled service categories |
| **My Team** | Today’s Attendance, Reporting Lines | 6B.4 Team Overview & Calendar (built) |
| **Workforce Management** | People & Credentials, Employee Directory, Organisation, Leave Management, Work Schedules, Payroll Headcount Check | Add management tools only as operational needs arise |
| **Reports & Insights** | Attendance Reports, Summary Reports, existing individual performance drill-down | Phase 7 Workforce Dashboard, Leave Reports and Performance Reports |
| **Administration** | Manage Notices, Kiosks & Accounts, Roles & Permissions, Approval Workflows, Modules, Application Access, Email Delivery, Audit Trail, Deleted Items | 6C Forms & Templates and catalogue configuration |

Keep notifications, account controls and sign-out in the header. Add **Other SIG Applications** as a launcher in 6B. Add Help & Support once a maintained guide or support destination is available. Keep Offices & Teams inside Approval Workflows.

## 6A · Reorganise the current portal

### A1. Separate page access from menu placement

- [x] In [App.tsx](apps/attendance-web/src/App.tsx), inventory current route guards before moving entries. Extract shared access predicates so every guarded route can be checked independently of its menu label or position. The current `showFor` looks up a menu item by exact URL.
- [x] Give each destination a stable key, label, route, visibility rule and active-state rule. Resolve the active entry from the pathname and relevant query parameters. Open its group and show its breadcrumb on reload, browser navigation and notification clicks.
- [x] Use one filtered navigation definition on desktop and mobile. Hide empty groups. Support keyboard navigation, visible focus, labelled expand buttons and Escape to close the mobile menu. Keep the SIG blue theme.
- [x] Preserve explicit links through sign-in. For a visit to the portal root, open the first permitted destination until Home is ready. Show a clear access message if no page is available. Keep kiosk, registration, wallet, person reports and View As entry points working.

### A2. Move and split destinations

All routes below are relative to `/attendance`. Only the leave management query parameters are new in 6A.

| Destination | Route | Implementation |
|---|---|---|
| My Attendance and My Leave | `/me`, `/my-leave` | Retain separate self-service permissions. Preserve the existing attendance tabs. |
| My Identity | `/me?tab=identity` | Link to the existing tab for a linked employee with attendance access. Select only My Identity in the menu. |
| Leave Approvals | `/leave` | Keep the approvals queue, assigned tasks, stand-ins and existing request links. |
| Leave Management | `/leave?tab=balances` | Make balances, records and types addressable in [Leave.tsx](apps/attendance-web/src/pages/Leave.tsx). Support `tab=records` and `tab=types`. Keep existing read and write checks for each action. |
| Corrections and absence reasons | `/corrections`, `/absence` | Keep officers’ own submission paths accessible from My Attendance. Show reviewer shortcuts in Tasks & Approvals only to eligible reviewers. Preserve existing self-service links until equivalent shortcuts are verified. |
| Supervisor Confirmations and Stand-ins | `/directory-changes/supervisors`, `/acting` | Preserve confirmation eligibility and acting dates. |
| Today’s Attendance and Reporting Lines | `/today`, `/organisation?view=reporting-lines` | Reuse the existing scope and reporting access. Keep ministry or agency and division filters. Reporting access alone grants no organisation editing. |
| Workforce records | `/people`, `/employee-directory`, `/organisation`, `/schedules`, `/payroll` | Keep credentials, matching, structure, schedules and headcount reconciliation behind current permissions. |
| Reports | `/reports`, `/summary`, `/reports/person/:employeeId` | Preserve report filters and scoped drill-down links. |
| Administration | `/admin`, `/roles`, `/workflows`, `/modules`, `/application-access`, `/email-delivery`, `/audit`, `/deleted` | Retain each existing guard. Keep Kiosks & Accounts together until each has its own destination. |

**Link priority.** An email link with `/leave?request=123` opens the reviewer’s authorised request even if a management tab was previously selected. The applicant’s link remains `/my-leave?request=123`. An inaccessible or stale request shows an unavailable message. Never display another request as a fallback.

### A3. First release acceptance

- [ ] Compare before-and-after destinations for each pilot role below. Test direct URLs and API access separately from menu visibility.
- [x] Verify management tab reload, browser Back, notification links and reporting-only access. Confirm attendance and leave submissions remain reachable on a phone.
- [ ] Walk through the published ICTS Annual Leave route, including a return for correction and final certificate download. Verify the existing preview-only notification setting.
- [x] Update officer and administrator guides with the new paths. Record screenshots and test results before proposing UAT.

## 6A.1 · Personalised Home

[Open Home locally](https://localhost:9443/attendance/home). The dashboard brings B1 forward. It reads existing permissions, employee links and workflow authority. There are no new grants, database migrations or sign-in changes.

- **My workplace** shows today’s first clock-in and last clock-out when recorded, or the scheduled status. Leave balances use the current Solomon Islands year. A day off is shown even when the detailed attendance report has no activity to display.
- **My recent requests** shows the latest five submissions by date across permitted leave, correction and absence pages. Each one opens in [My Requests](#6b2-my-requests).
- **Waiting for my review** counts eligible leave decisions, corrections and absence reasons. A team assignment alone does not give broader team reporting access. Each count opens [My Approvals](#6b3-my-approvals).
- **Today’s attendance** counts active staff in the existing reporting scope, including unscheduled people. Its link opens the existing activity report, which omits days off without activity.
- **Administration checks** shows access group sync warnings and failed email attempts in the last 24 hours to central administrators. Workflow managers can see counts of blocked or overdue leave steps within scope.
- **Refresh** updates the page on demand. It also refreshes every five minutes while visible and when the tab becomes visible. The dashboard uses read-only GET requests to `/home` and `/home/team` under the attendance API. Personal reasons, family details, notes and attachments stay off the dashboard.

Before UAT, test an attendance-only account, a team reviewer, an acting supervisor, scoped HR and a central administrator. Check a scheduled working day, a day off, a returned request, an expired assignment and a partial load failure. Deploy the API before the web image. To roll back, restore the previous web image first.

## 6A.2 · Announcements and circulars

[Home](https://localhost:9443/attendance/home) shows up to three current notices, pinned first. [Announcements & Circulars](https://localhost:9443/attendance/announcements) lets officers search by title or reference and download a circular as a PDF generated from the published text. Original document uploads are outside this release.

1. Under **Administration → [Manage Notices](https://localhost:9443/attendance/manage-notices)**, select **New notice**. Choose an announcement or a Public Service circular. Circulars require a reference.
2. Choose the audience explicitly. A unit includes its descendants. Readers follow their linked employee placement, or their account unit when unlinked. Only a central administrator can target all Workforce users.
3. Enter the title, message and start date. Optionally pin the notice and set an inclusive last day in Solomon Islands time. Save the draft, check its audience and dates, then select **Review & publish**.
4. To correct published text, archive the notice and publish a replacement. Archiving removes access to the board entry and future PDF downloads. Previously downloaded copies remain with readers.

The migration grants notice management only to the central administrator role by default. Scoped delegates need Read for management access, Create for drafting and editing, and Update for publishing and archiving. Confirm delegated publishers and test audience boundaries before UAT.

### Announcement permissions

In **Administration → [Roles & Permissions](https://localhost:9443/attendance/roles#announcement-access)**, expand **Announcements & Circulars · Who has access?** to see saved grants and active account counts. Select a role, adjust its checkboxes under **Announcements & Circulars** and save. These changes apply to every account assigned to that role.

| Permission | Access |
|---|---|
| Announcement board and circulars · Read | Home feed, board, PDF downloads and eligibility for addressed emails |
| Manage notices · Read | View drafts, schedule, archives and delivery totals in scope |
| Manage notices · Read + Create | Draft and edit |
| Manage notices · Read + Update | Publish on Workforce and withdraw |
| Email distribution · Update plus publishing rights | Review audience counts, send, attach PDFs and retry failures |

Existing active roles retain board access. Existing publishers retain email distribution. A new blank role has no notice permissions. Roles scoped to own records have no management audience. Team and organisation roles need an assigned unit. Only the central Administrator role can target all users. Delivery checks board permission again before sending.

### Email distribution

At publication, email defaults on for circulars and off for announcements when available. Review the mode, unique mailbox count and accounts missing addresses. Optionally attach the generated circular PDF. Clear the email option to publish only on Workforce. Attached files cannot be withdrawn from inboxes.

- Local preview renders one simulation. Graph test mode sends one copy to the configured test mailbox. Live mode sends individually to distinct addresses of active accounts in the selected audience. Review again if the audience changes before confirmation.
- The publication transaction records the recipient list as account IDs and address fingerprints. New joiners after scheduling can use the board. Delivery skips changed addresses, inactive accounts and officers who have moved outside the audience.
- The scheduler runs `workforce:notice-mail` every minute, up to 25 messages per run. Apply the migration and deploy the API, scheduler and web together. Verify the scheduler and API share the same mail settings before enabling Graph.
- In Manage Notices, refresh delivery history for status totals, attempts and last update. Graph acceptance does not confirm inbox receipt. Retry failed emails manually after checking the cause. Check ambiguous timeouts or interrupted sends with the mail administrator before resending. Archiving stops queued copies. A send already in progress may complete.

## 6B · One place for daily work

**6B.2 My Requests, 6B.3 My Approvals, 6B.4 My Team and 6B.5 My Documents are built locally. Next is B6 Other SIG Applications.** Each can be piloted independently.

| Order | Deliverable | First usable version | Acceptance check |
|---|---|---|---|
| B1 | Home · delivered locally in 6A.1 | Show today’s attendance, leave balance, recent requests and permitted quick actions. Add supervisor cards only within scope. | An attendance-only adviser sees attendance without personal leave balances. A failed card does not block the rest of Home. |
| B2 | My Requests · built locally | Combine the officer’s leave, attendance corrections and absence submissions. Show reference, submitted date, status, stage, next action and a link to the original record. | The officer can locate a returned request, correct it and track the outcome without seeing colleagues’ submissions. |
| B3 | My Approvals · built locally | Start with assigned leave steps. Add corrections, absence reviews and supervisor confirmations as each supports a reliable eligibility check. | Count distinct actionable tasks. Two eligible team members see the same task. After one acts, the other cannot decide it again. |
| B4 | My Team · built locally, without stand-ins | Add team attendance, upcoming approved leave, authorised stand-ins and a calendar. Reuse reporting scope. | A reviewer assigned one cross-ministry task gains no access to the other ministry’s team calendar. Exclude medical reasons and documents. |
| B5 | My Documents · built locally | Start with Annual Leave certificates and letters through the existing download endpoint. | Download is available only after final approval and becomes unavailable after cancellation. No duplicate PDF storage. |
| B6 | Other SIG Applications | Publish verified links to the HR and payroll portal and other approved applications. Label external destinations. | Confirm the destination with its owner. No credentials or employee details in URLs. Each application manages its own access. |

### 6B.2 My Requests

**Built locally 27 December 2026.** [Open My Requests](https://localhost:9443/attendance/my-requests). It reads the existing records. There is no migration and no new permission.

| Request | Reference | Stage and responsible person |
|---|---|---|
| Annual Leave | `AL-12`, as printed on the certificate | Workflow step and its officer or team, or Supervisor and HR where no workflow is on |
| Other leave | `LV-12` | Supervisor, then HR |
| Attendance correction | `AC-12` | One review by a supervisor or HR |
| Absence or lateness reason | `AR-12` | One review by a supervisor or HR |

- Officers see five statuses: Pending, Returned to you, Approved, Rejected and Cancelled. Accepted reasons show as Approved and withdrawn reasons as Cancelled.
- The list needs a linked employee record. Leave needs My leave (read). Corrections and reasons need My attendance (read). Someone else's request gives the same answer as one that does not exist, including for HR, reviewers and the Administrator.
- Correcting, cancelling and withdrawing stay on the original pages. Corrections and reasons cannot be returned for changes. That needs a workflow for those types.
- Checked in the browser with a local test request: submit, return, correct, send again, approve the first step, cancel.

The original scope was:

Place **My Requests** first in **My Workspace**, above Announcements & Circulars. Keep Home as the top-level entry and link its recent requests card to the full history. Add My Documents in 6B.5.

- Combine the signed-in officer’s leave applications, attendance corrections and absence or lateness explanations. Search by reference or request type and filter by status.
- Show a unique reference, request type, submission date, current approval stage, status and next action. Use the source type and record ID to distinguish requests with the same numeric ID.
- Open a request to see the approval timeline, responsible team or officer where available, authorised supporting documents and a link to the original record. Show the Annual Leave certificate after final approval and remove download access on cancellation.
- Verify that an officer can find a returned request, correct it through the existing form and follow its progress after resubmission. Check that another officer cannot open the request or its files by direct link.

### 6B.3 My Approvals

**Built locally 27 December 2026.** [Open My Approvals](https://localhost:9443/attendance/my-approvals). There is no migration and no new permission.

- It lists only what the signed-in person can decide now: leave steps (theirs, their team's, HR's or those of someone they stand in for), leave on the supervisor and HR path, attendance corrections, and absence or lateness reasons. Read-only roles do not see the page.
- Overdue steps come first, then the longest waiting. Search by officer, unit or reference.
- **Review** opens that one request on its existing page, where the authority is checked again. Nothing is decided from the list.
- Reasons, notes, form answers and documents stay on the original pages. A step in another ministry shows that one request only.
- The menu count, the list and Home use the same rules. The menu count refreshes on each page change, after a decision and every five minutes.
- Clock-in photo checks and supervisor confirmations are done in batches. They are linked under **Other checks** and are not in the count.

The original scope was:

Place **My Approvals** under **Tasks & Approvals**. Link Home’s review count to this unified inbox. Begin with assigned leave decisions, then include the other reviews listed in B3. Use the same eligibility checks for the count, list and decision screen, including team and stand-in assignments.

### 6B.4 My Team

**Built locally 27 December 2026.** [Open My Team](https://localhost:9443/attendance/my-team). There is no migration and no new permission.

- **Access.** Roles with team scope and attendance reports, which is the built-in Supervisor role. HR, Corporate Services, administrators and officers do not see it. Someone who has direct reports but the Officer role needs the Supervisor role first.
- **Stand-ins are left out for now.** An acting officer does not get the page. A supervisor who also stands in for another sees only their own team here. Today's Attendance still includes the people they cover.
- **Today** counts the team by status. **Away in the next 60 days** lists approved leave and duty. **Team calendar** shows one month, up to 12 months back or ahead, with search, unit and "only people away" filters and the number away each day.
- People away show as On leave or Official duty. The kind of leave, reasons, references and documents are never sent to the page, because sick leave is medical information. Requests still waiting for approval are not shown.
- Weekends and public holidays follow each person's schedule and province and do not count as days away.

### 6B.5 My Documents

**Built locally 27 December 2026.** [Open My Documents](https://localhost:9443/attendance/my-documents). There is no migration and no new permission.

- **Leave certificates.** One PDF with the certificate and approval letter for each approved Annual Leave. It is made when it is downloaded and never stored. It leaves the list, and its link stops working, when the leave is cancelled.
- **My supporting documents.** Images attached to the officer's own absence or lateness reasons, with who added them if it was someone else. They open through the existing link, which checks the access and records the view in the audit trail.
- Officers see only their own list. Approvers get no copy. Attendance-only advisers see attachments but no certificates.
- Workforce does not hold payslips, contracts or other personnel files. Those stay in the HR and payroll portal.

### Shared implementation rules

- Use the existing request and approval services as the source of truth. Start with read-only lists and links to original decision screens. Recheck authority on every action.
- Give each list item a source type and source ID. Use task ID and approval round for actionable items. Distinguish an unread notification from a pending task.
- Apply user, role, ministry, team and assignment scope on the server before calculating counts or paginating. Return only the fields required for the card or row. Refresh after a decision, cancellation or resubmission.
- Keep Phase 5C monitoring independent of navigation. Group membership alone never grants HR, administrator or approval permissions. Preserve the per-ministry approach in [Application access](sig-workforce-implementation.md#phase-5c--application-access-and-entra-identity-governance).

## 6C · Service catalogue and digital forms

1. **Catalogue.** Start with existing services, including Annual Leave and attendance corrections. Each entry needs an owner, eligible audience, enabled ministry or division, short instructions and a working application link. Search and group by service category.
2. **Forms.** Pilot a low-risk administrative request chosen with Corporate Services. Support text, dates, choices and required fields. Define data access, retention and attachment handling before collecting documents.
3. **Approval and publication.** Link the form to a versioned workflow and responsible team. Preview routing, test unavailable reviewers and record publication approval. Keep submitted requests on their original versions.
4. **Outputs.** Generate a versioned PDF when required, expose it through My Documents and send a request link through the existing notification service. Verify cancellation and access rules.
5. **Expansion.** Add Travel & Holiday Passage, ICT Services, Administration Services and Training as owners approve each process. Keep Holiday Passage separate from leave approval pending [MoFT decisions](sig-workforce-implementation.md#holiday-passage-follows-separately). Financial transactions remain with their authorised systems.

## Pilot tests and release controls

| Test account or role | Verify |
|---|---|
| Officer | Own attendance, eligible leave, corrections and reasons remain accessible. No management pages. |
| Attendance-only adviser | No personal leave menu or balance. An independently assigned approval remains available. |
| Supervisor or stand-in | Team scope, current tasks and expiry of delegated authority. |
| Approval team member | Only eligible steps. No self-approval or extra HR permissions. |
| Corporate Services read-only | Approved ministry reports and records only. No edits, medical evidence or payroll check. |
| HR officer | Scoped leave management including bulk balances. No unrelated ministry records. |
| Director or Permanent Secretary | Authorised organisational scope only. Job title alone grants no access. |
| System administrator | Administration, View As, audit trail and return to the original session. |

**Release sequence.** Develop in local Docker. Run the web build, API regression tests and desktop and mobile browser checks. Use test accounts and preview-only email. Capture the build identifier, tested roles, links, screenshots and known issues. Pilot in ICTS before expanding to MoFT. Coordinate UAT through the existing [pilot release process](docs/attendance-improvement-plan.md#release-checklist-for-every-uat-package).

**Rollback.** Keep the previous web image and route map for 6A. Restore that image if the new navigation blocks access or breaks existing links. For later phases, disable the affected feature and retain submitted requests, decisions, documents and audit records. Do not reverse HR links or change Entra membership to roll back a menu release.

## Decisions before later phases

| Decision | Proposed owner | Needed by |
|---|---|---|
| Confirm the order built in My Approvals: overdue first, then the longest waiting | ICTS and Corporate Services | UAT of B3 |
| Decided 27 December 2026: supervisors see the team calendar. Still open: acting officers and senior management | Ministry HR | After B4 |
| Supply the official HR and payroll portal URL and support contact | Portal owner | B6 |
| Select the first configurable form, its reviewer, records policy and publisher | Corporate Services and ICTS | 6C |
| Confirm passage eligibility, financial delegation, Finance and Payroll teams | MoFT | Phase 5B integration |
