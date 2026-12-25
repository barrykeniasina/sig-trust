# SIG Workforce implementation plan

**25 December 2026 · SIG ICT Services pilot · Phase 4 in progress · Module step 1 built locally · Phase 4D agreed · Phase 5A designed for review**

SIG Workforce runs in the local Docker environment. The portal reads groups linked in Organisation through a dedicated Microsoft Graph connection. ICTSU-GrpIT is linked to SIG ICT Services Division under Finance and Treasury. It has no AMIS runtime dependency. UAT remains separate.

## Delivery roadmap

| Phase | Status | Outcome |
|---|---|---|
| 1. Branding | Implemented locally | Workforce name, supplied logo and blue theme. Paired device upgrade testing is outstanding. |
| 2. Entra integration | Live locally | Read nested ICTS group membership and manager IDs. No operational sync or account provisioning. |
| 3. Reporting lines | Live locally | Search, chart, accessible list, team focus, data exceptions and scheduled refresh. |
| 4. Employee directory and reconciliation | In progress | Search scoped staff, review eligible matches and record or reverse individual HR-approved directory links. |
| Modules. [Directory and Workflow](#directory-and-workflow-as-configurable-modules) | Steps 1 and 2 built locally. 4D next | Switch each module on by ministry or division and change workflows on screen. |
| 4D. [Manager change requests](#phase-4d--manager-change-requests) | Design agreed, not built | Request and approve ICTS manager changes, apply them in AD and check the result in Entra. |
| 5. [Workflow management and cross-group approvals](#phase-5--workflow-management-and-cross-group-approvals) | Proposed next | Design and test annual leave and conditional Holiday Passage routing across ICTS and MoFT. |
| 5A. [Approval routes for ICTS leave](#phase-5a--approval-routes-for-icts-leave) | Designed, for review | Route ICTS annual leave to the direct manager, Director and Corporate Services. |
| 6. My Team and leave rollout | Planned | Validate team scope, publish approved routes and show assigned work on the team dashboard. |
| 7. Executive reporting | Planned | Aggregated workforce measures with scoped access. |
| 8. UAT | Planned | Release package, migration checks, acceptance evidence and rollback. |

The first live check on 25 December found 71 enabled members, two candidate branches, five people in those branches and 66 unresolved. These are historical observations. Use the latest successful refresh in the portal for current counts.

## Phase 4 — Employee Directory

Open [People → Employee Directory](https://localhost:9443/attendance/employee-directory) with the Employee directory permission. Search by name, title, email, employee number or manager. Select a person to see their Entra profile, manager, direct reports and Workforce reconciliation. Select a manager or report to navigate to their profile.

### Read-only comparison

- List every active group member, including people outside the connected chart. Review disabled Entra identities separately. Disabled membership alone does not establish an employment change.
- Show the Entra employee number and the Workforce employee ID separately. Search terms, email addresses, titles, employee numbers and display names never establish an identity link.
- Compare existing employee and login records independently using Entra object IDs for the same tenant. Legacy records store only object IDs. When the operational tenant cannot be confirmed, flag any matching ID as unverified and withhold local record details.
- **Unlinked** means there is no verified Entra link. A Workforce record or local login may already exist. Never create a second record based on this label.
- Flag conflicting account links and supervisor differences. Compare supervisors only when both employee identities are verified. Preserve manual decisions and refer disagreements to HR.
- The initial local database had no employee or login records carrying an Entra object ID. Reconcile against an approved roster before proposing links.

### Access, data and refresh

The authenticated read endpoint is `GET /attendance/api/v1/org/employee-directory`. Access needs the `directory` permission, the Directory module switched on for the unit, and that unit within the person's organisation. Someone with only the chart permission cannot read the directory. Log the actor, unit, time and summary count. Keep search terms and personal fields out of logs.

The directory shares the encrypted reporting snapshot. Its additional fields include work email and Entra employee number for active members and a minimal disabled-member list. The chart API excludes these fields. **Reload directory** rechecks the snapshot and local links. **Reporting lines → Refresh from Entra** requests a new directory read. Scheduled reads run every 30 minutes by default. Show the last success and any failed attempt. A denied group read clears the cached view. A temporary failure keeps the last successful snapshot within its 24-hour lifetime.

### Local verification on 25 December 2026

At 14:04 Solomon Islands time, the refreshed pilot had 71 unique active members and no disabled members. The chart placed 15 people in two branches and 56 in review. The directory found 57 people without a manager and three without a job title. A person with direct reports and no manager can head a candidate branch and still need review.

All 71 members lacked verified employee and login links in this local database. Zero detected conflicts is inconclusive while records are unlinked. No new accounts were created.

- The API suite passed 19 tests with 117 assertions, including cross-tenant isolation and simulated supervisor conflicts.
- Chromium verified desktop and mobile search, filters, profile navigation, the chart link and access denial for an officer account.
- The before-and-after check found no changes to employee placement, supervisor assignments, roles, grants or pending leave records. The chart response excluded private directory metadata.

### Administrator-controlled matching and linking

1. Open **People → Employee Directory**, select an active unlinked person and choose **Review matches**. The `directory` permission is needed: create to save links, update to remove them.
2. Compare the Entra identity with existing active employees in SIG ICT Services and its subunits. Work email and employee number matches rank suggestions. A name search only narrows the list. Nothing is preselected. Leave the member unlinked when the evidence is insufficient.
3. Verify the pair against the HR roster. If the employee already has an eligible login, the administrator may also include it. The login must already belong to the selected employee. The workflow never creates a new login.
4. Enter the HR approval reference and confirm the identity check. The administrator attests to approval obtained outside Workforce. The application records the reference but cannot verify an external HR ticket.
5. Select **Confirm link**. Reload the directory to verify the employee number and linked login. For a correction use **Remove directory link**, enter the approval reference and confirm removal. Review the correct pair before linking again.

The application stores the tenant and Entra object ID, employee ID, optional user ID, approving reference, recording administrator and time in `directory_links`. Existing Microsoft sign-in fields, passwords, permissions, placements, supervisor assignments and leave routing stay unchanged. Directory associations do not grant Microsoft sign-in. The operational Entra sync remains separate.

The server rejects disabled identities, inactive or held employees, deleted records, duplicate links, mismatched logins and outdated reviews. A failed or overdue directory refresh blocks new matches. A fresh snapshot or a changed candidate requires a new review. The database enforces one association per tenant and object ID, employee and linked login. Removal deletes the association only. Both decisions are audited within the same transaction as the change.

| Method | Path below `/attendance/api/v1/org/employee-directory` | Purpose |
|---|---|---|
| POST | `/matches` | Review the eligible local employees and compare details |
| POST | `/links` | Revalidate the selected pair and record the decision |
| DELETE | `/links/{id}` | Remove a directory association after confirmation |

### Phase 4A — Whole-of-SIG discovery

[Read-only Entra audit completed on 25 December 2026](sig-workforce-entra-discovery.md). Of 6,745 enabled member accounts, 6,669 had company labels and 31 had manager links. The proposed next step is an HR-reviewed Fisheries and Marine Resources comparison. The live portal remains scoped to ICTS.

### Phase 4B — Organisation management and review

**Local ICTS preview, 25 December 2026.** [Organisation structure](https://localhost:9443/attendance/organisation) supports ministries, agencies, divisions and units. The existing organisation permission and assigned subtree govern local HR and ministry administrators. The local staff placement editor changes operational records. Keep those changes separate from the directory preview.

1. Open [Employee Directory](https://localhost:9443/attendance/employee-directory) with the Employee directory permission. The ICTS pilot uses the SIG ICT Services division in the Workforce tree as the default for its active members.
2. The pilot retains its separate HR-reviewed individual placements and supervisor previews. They have no effect on linked reporting groups. Removing a placement restores the ICTS default.
3. The directory and reporting chart share two filters, **Ministry or agency** and **Division**. Reporting and reconciliation do not request Entra Company or Department. Older company rules are ignored.

The API stores tenant-specific decisions in `directory_reviews` and audits changes. It checks permission, module and organisation, membership, active targets, snapshot freshness, review revision and cycles. Approval references are attestations. No Graph write, employee import, login permission, operational supervisor or leave routing change follows from a preview decision.

**Fisheries onboarding remains pending.** Confirm the approved AD group and organisation node with HR. Keep any future employee reconciliation separate from reporting-group membership.

### Phase 4C — Reporting by synced AD group

The preferred source for the organisational chart is an explicit link between a synced Entra group and a Workforce organisation node. AD administrators maintain group membership. The local portal reads the synced group through Microsoft Graph. No OU traversal or individual object ID entry is required.

1. As the Administrator, open [Organisation structure](https://localhost:9443/attendance/organisation). Choose an active ministry, agency, division or unit.
2. In **Reporting groups**, search by the start of the group name or paste its Entra group object ID. Check the returned name and ID before choosing **Link group**. This enables scheduled membership reads. Use the separate operational sync controls only when employee changes are intended.
3. Open [Reporting lines](https://localhost:9443/attendance/organisation?view=reporting-lines). The Administrator sees all active linked groups where the Directory module is on by default. With no active links the chart is empty. There is no environment-based fallback. Choose **Refresh from Entra** or wait for the scheduled refresh. **View reporting lines** beside an individual link opens that group alone. Choose **View all reporting groups** to return.
4. Choose **Ministry or agency**, then **Division**. Both use the paths of linked groups in the Workforce tree, including links on descendant units. A person in several groups appears once in each applicable view. Managers outside a selection are marked as filtered. Maintain group membership and manager relationships in AD, allow the changes to sync to Entra, then refresh the portal. The linked chart is read-only.
5. Use **Unlink** on the original node to remove a reporting link before moving it. The next request rejects a snapshot whose link set or paths changed. Inactive branches are excluded. Unlinking leaves the group in AD and Entra intact.

Each tenant group has one target. A node can have many groups. Nested membership is included. The chart deduplicates enabled users by Entra object ID and preserves every source link. The most specific node on one branch takes precedence. Unrelated branches leave placement unresolved and appear in **Needs review**. Placement comes from linked nodes alone.

The server cuts the combined snapshot to the units each person covers before sending it. The Employee Directory, operational sync and leave routing remain separate. An unavailable linked group can interrupt the combined refresh. Verify access to all links and refresh after changes.

**ICTS link verified locally.** ICTSU-GrpIT was linked through Organisation to SIG ICT Services Division (SIG-ICTS). The live linked chart showed 71 active members, 15 connected and 56 unresolved. The linked chart and its filters use the saved group and organisation path. Use **Unlink** to remove it. Changing the environment file cannot restore a removed link.

**Directory boundary.** The Employee Directory reads only groups marked **Approved for directory**, on units where the Directory module is on. Linking a group for reporting gives no directory access. The approval of the original ICTS group was carried forward. See [Step 1 as built](#step-1-as-built).

### Remaining Phase 4 decisions

1. Confirm the roster, authoritative tenant and employee number mapping with HR. Review unlinked and conflicting records without assuming the 71 identities need new accounts.
2. Reconcile missing ICTS employee records with HR before any import. Decide separately whether to enable login provisioning or automatic matching after validation.
3. Agree separate access rules before exposing photos, attendance histories or leave balances. No Phase 4 directory action changes employees, logins, roles, reporting assignments or leave approvals.

## Directory and Workflow as configurable modules

**Decided 25 December 2026. Steps 1 and 2 are built in the local environment. No request uses a workflow yet.** Phase 4 becomes the **Directory** module and Phase 5 becomes the **Workflow** module. Both are managed on screen. ICTS becomes the first unit switched on, not a name in the code.

### Decisions

| Question | Decision |
|---|---|
| How much of a workflow can be changed on screen? | Steps can be added, removed, reordered and assigned. A few safety locks always apply. |
| Who changes a workflow? | Only the Administrator drafts and publishes for now. A rule that a second person must publish can be switched on later. |
| How is a module switched on? | Per ministry, division or unit, by the Administrator. ICTS only at first. |

### What is hardcoded today and what replaces it

| Today | Replacement |
|---|---|
| Chart and directory access from user IDs in `WORKFORCE_ADMIN_IDS` and `WORKFORCE_REVIEWER_IDS` | Permission modules under Roles, limited to each person's organisation |
| One approved directory unit, set by a migration | An **Approved for directory** setting on each linked group, for any number of units |
| ICTS named in the snapshot, audit records and screen text | The unit of the linked group |
| Director from `WORKFORCE_ICTS_DIRECTOR_ID` | The office holder recorded for the unit |
| Supervisor then HR, fixed in the leave code | A published workflow for the unit. The present steps remain where none is published. |

The Entra connection details, the refresh interval and `WORKFORCE_REPORTING_ENABLED` stay in the server settings. That flag remains the master switch for reading Entra.

### Switching a module on

1. **Administration → Modules** shows each module and the units where it is on. Only the Administrator can change it, with a reference. Every change is audited.
2. A setting covers the unit and everything below it. A lower unit can have its own setting, and the nearest one wins. With no setting, the module is off.
3. A person can use a module only when it is on for the unit, their role has the permission and the unit is within their organisation. The API checks all three.
4. Switching a module off hides its screens and stops new requests. Records are kept. Open requests can still be finished or cancelled.

### Permissions

| Permission module | Create | Read | Update |
|---|---|---|---|
| `reporting_lines` | | See the chart | Refresh. Link groups, for roles that cover everyone |
| `directory` | Link staff to employee records | See the directory | Review placements, remove staff links. Approve groups, for roles that cover everyone |
| `directory_changes` | Request a manager change | See requests | Act on HR steps |
| `directory_apply` | | See approved AD tasks | Mark them applied |
| `workflows` | Draft a workflow, record office holders and teams | See workflows | Publish or retire a workflow |

**Linking and approving groups stays central.** Otherwise a ministry's HR could link another ministry's group to its own unit and see its members.

**Access changes when the user ID lists are removed.** The built-in Administrator role receives these permissions, so every Administrator could see the directory, not only those listed today. Check who holds that role first. Chart reviewers need a role with `reporting_lines` read.

The server limits every answer to the units the person covers. A manager outside the viewer's organisation is shown as outside it, without a name.

### The workflow engine

Manager changes and leave use the same engine. A workflow belongs to one request type and one unit, and is an ordered list of steps.

| Part of a step | Choices |
|---|---|
| Who | Direct manager, new manager, office holder, team, or HR officers for the unit |
| Action | Recommend, approve, or check and complete |
| When it applies | Always, or only for a chosen leave type |
| If nobody is found | HR review queue |
| Reminder | Number of working days |

The unit's own published workflow is used, or the nearest one above it. Without one, leave keeps the present supervisor and HR steps, and manager changes cannot be submitted.

### Safety locks

These are in the code and cannot be switched off on screen.

1. Nobody approves their own request.
2. Every workflow has at least one approval step, and the requester cannot be the only approver.
3. A manager change is finished only when Entra shows it.
4. Leave dates, overlaps and balance are checked again before leave becomes final.
5. Nothing is approved because time has passed.
6. A published version cannot be edited. Changes make a new version, and open requests stay on the old one.
7. A workflow cannot be published while one of its offices or teams has nobody with an active login.
8. The last check is made by someone who has not already decided the request.

**Second-person rule.** When it is on, the person who drafts a version cannot publish it. This applies to the Administrator too. It is off for now, so one Administrator can do both. Each version records who drafted it and who published it.

Before publishing, **Try it** shows who each step would go to for a chosen employee, without sending anything.

### Data

| Table | Purpose |
|---|---|
| `unit_modules` | Module, unit, on or off, reference, who and when |
| `directory_group_approvals` (existing) | Becomes the on-screen **Approved for directory** setting. The ICTS row stays. |
| `approval_routes`, `approval_route_steps` | Versioned workflows, with who drafted and who published |
| `approval_parties` | Offices and teams of a unit |
| `approval_party_members` | Who holds an office or belongs to a team, from when to when, with a reference |
| `approval_requests` | One request going through a published version, linked to the leave or manager change |
| `approval_tasks` | Each step of one request: assignee, how they were found, decision, stand-in, note and times |

### Acceptance

- [x] ICTS sees no change in its chart and directory after the move. There were no staff links to compare.
- [ ] A second test unit is switched on, linked, approved and given a workflow entirely on screen.
- [x] An HR officer cannot see or count people outside their organisation through the chart, directory or matching. Repeat for each new endpoint.
- [ ] Each safety lock is tested against a direct API request. Publishing locks are done. Decision locks are tested in the engine and need repeating when steps 3 and 4 add their endpoints.
- [x] Switching the Workflow module off stops new requests, and open ones can still be finished. Tested in the engine.
- [x] A new version does not alter an open request. Tested in the engine.

### Build order

| Order | Work | Status |
|---|---|---|
| 1 | Module switches, permissions and server-side limits. Move ICTS onto them. | Built locally 25 December 2026 |
| 2 | Workflow engine, workflow screens, offices and teams | Built locally 25 December 2026 |
| 3 | Phase 4D manager changes, as the first workflow | Next |
| 4 | Phase 5A leave, in check mode first | Not started |

### Step 1 as built

- **Administration → Modules** has the Directory module. Step 2 added Workflow.
- The migration switched Directory on for the unit that already had an approved group, SIG ICT Services, and gave the Administrator role both new permissions. No other role received them.
- `WORKFORCE_ADMIN_IDS` and `WORKFORCE_REVIEWER_IDS` are no longer read and can be deleted from the settings files.
- A group is approved for the directory under **Organisation → Reporting groups**. Unlinking a group now also removes its approval, so linking it again needs a new one.
- **Refresh from Entra** refreshes the chart and then the directory.
- Someone without a placement is taken to belong to the unit of their linked group. A reviewed placement can only choose a unit where the module is on.
- `WORKFORCE_ICTS_DIRECTOR_ID` still works, but only while one unit is approved for the directory. Office holders replace it in step 3.
- ICTS showed the same result before and after: 71 members, 15 connected and 56 unresolved.
- Checks: the API test suite, and `scripts/attendance/modules-selftest.php` on the real database.

### Step 2 as built

- **Administration → Modules** has the Workflow module. It is off everywhere until the Administrator switches it on.
- **Administration → Approval workflows** has the workflows, offices and teams, **Try it** and the second-person rule. Only the Administrator role has the permission.
- Workflows can be prepared and published now, but leave and manager changes do not use them. Leave keeps its present supervisor and HR steps.
- The engine routes requests, records decisions and stand-ins, returns and resubmits, and sends steps with nobody to decide to a review queue. The screens for deciding come with step 3.
- `attendance:approvals` runs hourly in the scheduler. It sends reminders and moves steps to review. It never decides. The UAT server's reminder script does not run it yet; add it with step 3.
- Checks: the API test suite, and `scripts/attendance/workflows-selftest.php` on the real database.

## Phase 4D — Manager change requests

**Design agreed 25 December 2026. Not built.** Workforce becomes the place where a manager change is requested, approved and checked. AD stays the place where it is made. Workforce gets no write access to AD or Entra.

### Decisions

| Question | Decision | Status |
|---|---|---|
| Where are accounts mastered? | All ICTS accounts and groups are synced from on-premises AD. Changes are made in AD and reach Entra through the sync. | Confirmed 25 December 2026 |
| Which staff first? | ICTS only, using the approved ICTS group link. | Confirmed 25 December 2026 |
| Which change first? | Manager only. Unit, job title and group membership follow once this works. | Agreed 25 December 2026 |
| Who approves? | The new manager accepts and HR approves. The current manager is told but does not decide. | Agreed 25 December 2026 |
| Who is HR for ICTS here? | A named HR officer and an alternate. | Needed from MoFT HR |
| Who applies changes in AD? | A named AD administrator and an alternate. | Needed from ICTS |

### How a change moves

This is the first ICTS workflow. Steps 2 and 3 are configurable. Steps 4 and 5 always follow.

| Step | Who | What happens | Status after |
|---|---|---|---|
| 1. Request | HR officer or Administrator | Chooses the person, the new manager, an effective date and a reason. | `in_approval` |
| 2. Accept | New manager | Accepts or declines. Without a linked Workforce login, HR records their acceptance with a reference. | `in_approval` |
| 3. Approve | HR officer, not the requester | Approves or rejects with a reference. | `pending_ad` |
| 4. Apply | AD administrator | From the effective date, sets the Manager field in AD and marks the task applied. | `applied` |
| 5. Check | Workforce, at the next Entra refresh | Finds the new manager in Entra and closes the request. | `verified` |

A request can also end as `rejected` or `cancelled`. The requester or HR can cancel until it is applied. Reversing a change after that needs a new request.

**Only the Entra refresh can mark a request verified.** An administrator's word that it is done is not enough. If the change is not visible one working day after it was marked applied, the AD administrator and HR are told and the request shows as overdue.

### Rules

1. The person and the new manager must both be active members in the latest successful ICTS refresh, with no conflicting records. The snapshot does not keep the identity of managers outside ICTS, so the Director's link to the PS is outside this phase.
2. A person has one open request at a time.
3. A new manager who already reports to the person, at any level, is refused. The check runs at request, at HR approval and at verification, because other changes may land in between.
4. The request stores the manager shown when it was made. If Entra shows a different manager before HR decides, HR must review it again.
5. If Entra already shows the requested manager before HR approves, the request is flagged as changed outside the process. It still needs HR's decision.
6. Nobody approves or applies a change to their own manager. The requester cannot give the HR approval. HR cannot record acceptance for a new manager who has a linked login.
7. An account that Entra reports as not synced from AD is refused and referred to the administrator.
8. Manager changes made directly in AD still appear on the chart. They are listed under **Needs review** as having no request.

### What happens to the Workforce supervisor

The supervisor in the employee record decides who sees and approves a person's work, so the two must agree. At verification, Workforce updates `employees.supervisor_id` in the same transaction, if both people have a valid employee link. A supervisor HR chose earlier is replaced only if the workflow had an HR step. Otherwise the update waits for HR. The audit entry keeps the old and new values.

If either person is not linked, the request is still verified but shows **Workforce supervisor not updated**. It is applied at the first refresh after both links exist, provided Entra still shows the approved manager.

This is a deliberate exception to the rule that a chart refresh changes no employee record. It applies only to an approved request. Direct AD changes do not alter supervisors. No role or login is changed.

### First task: the missing managers

At the last recorded check, 57 of 71 ICTS members had no manager. Single requests would be slow, so HR gets one screen for the whole group:

1. List everyone without a manager, with a manager picker on each row.
2. Leave out the Director and anyone HR confirms has no manager inside ICTS, and record why.
3. Submit the rows together under one HR reference. Each person still gets their own request and history.
4. Give the AD administrator one list of approved changes, downloadable as CSV, with the AD account name of each person and manager.

### Data

Approvals are recorded in the shared `approval_tasks` table. One new table holds the change itself.

| Table | Main fields |
|---|---|
| `directory_changes` | tenant, person object ID, change type (`manager`), previous and new manager object IDs, effective date, reason, batch reference, status, requested by, applied by and at, verified at, supervisor updated at |

A filtered unique index allows one open request per tenant and person.

The refresh also reads `onPremisesSyncEnabled` and `onPremisesSamAccountName`. They stay in the encrypted snapshot and are left out of the chart response. Confirm that the current Graph permission returns them.

The existing **Reporting manager** option in [the review form](apps/attendance-web/src/pages/OrganisationReview.tsx) only saves a preview. This request replaces it. HR converts or removes any saved manager previews. Unit previews stay as they are.

### Access

| Who | Can do |
|---|---|
| HR officer whose organisation covers ICTS | Request, approve others' requests, use the missing managers screen |
| Administrator | Request and view |
| New manager | See and answer requests naming them |
| AD administrator | See approved tasks and mark them applied |
| The person | Is notified when the change is verified |

Access uses the `directory_changes` and `directory_apply` permissions in [Modules.php](apps/attendance-api/app/Support/Modules.php). The AD administrator gets a new role holding only the second one. HR sees ICTS names, titles and work emails on these screens, not the full Employee Directory.

### API and screens

| Method | Path below `/attendance/api/v1/org` | Purpose |
|---|---|---|
| GET | `/directory-changes` | Requests the user may see, by status |
| GET | `/directory-changes/missing-managers` | People without a manager |
| POST | `/directory-changes` | Submit one request or a batch |
| POST | `/directory-changes/{id}/decision` | Decision on the current step |
| POST | `/directory-changes/{id}/applied` | AD administrator reports the change made |
| POST | `/directory-changes/{id}/cancel` | Cancel before it is applied |
| GET | `/directory-changes/ad-tasks.csv` | Approved changes ready for AD |

**Request manager change** appears beside a person in Reporting lines and the Employee Directory. A new **Directory changes** page has three lists: waiting for me, in progress and finished. Pending changes show as a note on the person's card and never redraw the chart. Notices go through the existing in-app and email service.

### Acceptance

- [ ] A change goes from request to `verified` with a real test account, and the person moves once on the chart.
- [ ] Marking a task applied without changing AD never verifies it and shows it as overdue.
- [ ] Self-approval, requester approval, loops, stale requests and a second open request are refused.
- [ ] A failed or partial Entra refresh changes no request and no supervisor.
- [ ] An unlinked person's supervisor stays unchanged and updates after linking.
- [ ] A batch with one invalid row saves nothing and names the row.
- [ ] Users without the permissions are refused by the API, not only by hidden buttons.
- [ ] HR confirms the finished ICTS chart against its own roster.

### Later: automatic AD updates

Microsoft's API-driven provisioning can send changes to on-premises AD through an agent on a Windows server. It needs Entra ID P1 or higher. It would replace step 4 only. Consider it after the manual process has run cleanly, and first confirm that it can update only the Manager field of existing accounts. Workforce would need a separate credential for it.

## Phase 5 — Workflow management and cross-group approvals

**Proposed design for review with ICTS, MoFT Corporate Services, Finance and Payroll.** The [current leave service](apps/attendance-api/app/Services/Leave/LeaveService.php) supports a supervisor decision and an optional HR decision. The additional stages below are a worked example awaiting confirmation of SIG delegations. No new approval authority or payment processing is active.

### Reporting relationships and workflow responsibilities

Maintain group membership and each person's manager in AD, then allow the changes to sync to Entra. Use [Organisation structure](https://localhost:9443/attendance/organisation) to link groups to the Workforce tree. Use [Reporting lines](https://localhost:9443/attendance/organisation?view=reporting-lines) to check supervision across those groups. Keep the ministry and division filters for viewing the chart. Changing a filter must never change a request's route.

A supervisor relationship identifies a potential decision-maker. A processing team can receive a task without becoming the applicant's supervisor. Workforce must check the assigned role, active delegation and request scope before accepting a decision. Group membership alone grants no authority.

### MoFT group and reporting checks

| Responsibility | Entra finding on 25 December 2026 | Action or decision |
|---|---|---|
| ICT Services | `ICTSU-GrpIT` is linked to SIG ICT Services Division. | Keep the existing link. Confirm the employee, manager and Director relationships with HR. |
| Permanent Secretary (PS) | `MoFT-PS Office` and `MOFT-PSOFFICE-DL` were found. Steve had seven direct reports and no manager set in Entra. | Confirm who supervises the Director and which group represents the PS Office. Do not infer the PS from a distribution list. |
| ICT Corporate Services | Jacinta is the example officer for this step. | Confirm the ICTS unit, processing role, group and authorised alternate. |
| MoFT Corporate Services Finance | `MOFT-CORPORATE SUPPORT SERVICES-DL` was found. | Confirm the Finance team and financial delegation. The broader list has not been approved as a processing queue. |
| Payroll | `MoFT-Payroll` was verified with object ID `ae06db79-04b9-40f4-a0ae-887b2e81e115`. A separate `MOFT-PAYROLL-DL` also exists. | Leave the reporting link pending until MoFT confirms the correct organisational home. |

**Payroll placement decision.** The two active locations under the Ministry of Finance and Treasury are listed below. Choose one for the verified group.

- **Treasury Division → Operations branch → Payroll, Revenue and Imprest** is the proposed location if the group represents central payroll processing.
- **Corporate Services Support Division → Human Resources and Payroll** is the alternative if the group represents ministry HR and payroll administration.

**Director to PS.** If MoFT confirms that Steve reports to the PS, the AD administrator should set the Director's Manager field to the confirmed PS user account. Link the approved PS Office group to its confirmed organisation node. After Entra sync, refresh the chart and view the whole ministry to verify the relationship. A division-only view can hide the PS. Confirm leave approval authority separately.

### Worked example — annual leave with Holiday Passage

| Step | Responsible party | Proposed action |
|---|---|---|
| 1 | Gideon Garebola | Submit annual leave dates and indicate whether Holiday Passage is requested. |
| 2 | Gideon's direct manager | Check team coverage and recommend or return the request. |
| 3 | ICTS Director, Steve in this example | Decide the leave request within the approved delegation. |
| 4 | ICT Corporate Services, Jacinta in this example | Verify leave records and supporting documents. Identify any Holiday Passage work required. |
| 5 | MoFT Corporate Services Finance | Complete the required financial checks and record the outcome. Confirm with Finance whether this step also applies to leave without passage. |
| 6 | MoFT Payroll | Process only a requested, eligible and financially authorised Holiday Passage. Record the processing reference and outcome. |
| 7 | Workforce | Notify the applicant of the leave decision and the separate passage outcome, where applicable. |

Track leave and Holiday Passage separately. Skip Payroll when no passage is due. A delayed or returned passage task must not silently reverse approved leave, deduct leave twice or trigger a duplicate payment. Confirm when the leave decision becomes final and when the balance is posted before enabling the route.

| Applicant | Proposed first decision-maker | Exception to handle |
|---|---|---|
| Officer | Direct manager | Resolve the Director stage separately where required. |
| Manager reporting to Steve | Director | Avoid assigning the Director both decisions. Escalate if a second independent approval is required. |
| Director | PS, subject to confirmed authority | Skip the applicant's own Director stage. Hold for HR review if the PS or delegation is missing. |
| PS | Designated higher authority | Confirm the authority and delegation before enabling this route. |

### Workflow configuration and acceptance

1. Define a versioned route by request type, ministry, division and effective dates. Configure each step by relationship, position or authorised team. Keep example names out of routing rules.
2. Record the route version and assigned parties at submission. Recheck authority at decision time. Record any reassignment, including the reason, acting appointment, effective dates and delegation limits.
3. Restrict each team to the assigned request and fields needed for its step. A Finance or Payroll task must not expose the applicant's entire personnel record or grant ministry-wide access.
4. Block self-approval and incompatible duties. Send missing managers, cycles, expired delegations, absent approvers without alternates and ambiguous assignments to an authorised review queue. Never auto-approve on timeout.
5. Audit submission, recommendation, approval, return, rejection, delegation, cancellation and processing references. Define how corrections, resubmissions and changes to pending cases are handled.
6. Before rollout, test all four applicant levels, with and without passage, across different groups. Verify that chart filters cannot affect routing, duplicate submissions cannot repeat a financial action and an unauthorised group member cannot decide a request.

## Phase 5A — Approval routes for ICTS leave

**Proposed design, 25 December 2026. Not built.** This is the leave workflow for ICTS, built on the [Workflow module](#directory-and-workflow-as-configurable-modules). It starts after Phase 4D has given ICTS confirmed managers.

### Why the current approval cannot be reused as it is

Workforce has two fixed steps, supervisor then HR. A supervisor is anyone above the person at any level, or anyone with a supervisor account over the person's unit. The Director could therefore take the direct manager's step. A route needs to name one responsible person or team for each step.

### ICTS annual leave route

| Step | Responsible | Action | If nobody can be found |
|---|---|---|---|
| 1 | Direct manager | Recommend or return | HR review queue |
| 2 | ICTS Director | Approve or reject | HR review queue |
| 3 | ICT Corporate Services team | Check records and balance, then complete | HR review queue |

**Proposed:** leave becomes final, and the balance is taken, when step 3 is completed. This matches the HR step today. HR and the Director need to confirm it.

| Applicant | Route |
|---|---|
| Officer | Steps 1, 2 and 3 |
| Manager who reports to the Director | One Director decision covers steps 1 and 2, then step 3 |
| Member of ICT Corporate Services | Same route, but another team member completes step 3 |
| Director | Held for HR until MoFT confirms who approves the Director's leave |

### How each step finds its person

| Step type | Found from |
|---|---|
| Direct manager | The employee's supervisor only, not people further up |
| Office holder | The person recorded as holding an office, such as ICTS Director, with start and end dates and an HR reference |
| Team | Named members recorded in Workforce, with start and end dates |

Entra group membership and job titles never give approval authority. Office holders and team members are recorded by HR.

### Rules

1. A route belongs to a request type and an organisation unit, and has versions. A published version cannot be edited. A new version applies to new requests only.
2. The route version and the assigned people are saved when the request is submitted. Changing a chart filter or moving a group has no effect on it.
3. Authority is checked again when the decision is made. If the assigned person has left or lost the office, the step goes to the HR review queue.
4. A decision is accepted only from the assigned person, a member of the assigned team, or a stand-in already recorded under **Acting** for those dates. The record shows who they acted for.
5. Being given a step is the authority for that step. It does not require or grant the wider supervisor role.
6. HR can reassign a step with a reason but cannot decide it in the assigned person's place. This differs from today, where HR may give the supervisor decision.
7. Nobody decides their own request. The person who completes step 3 must differ from those who decided earlier steps.
8. **Return** sends the request back to the applicant for changes. The original dates stay reserved until it is resubmitted or cancelled. Resubmitting starts again at step 1.
9. Late steps send a reminder and then appear in the HR queue. Nothing is approved because time has passed.

### Fitting into the current leave service

- A request uses a route only if one is published for its leave type and the applicant's unit. All other requests keep the present supervisor and HR steps. Requests already open when a route is published finish on the old steps.
- `leave_requests.status` keeps its five values, so reports, Outlook notices and the calendar pilot continue to work. Steps 1 and 2 and returned requests show as `pending_supervisor`, and step 3 as `pending_hr`. Screens take the exact step name from the route.
- [LeaveService](apps/attendance-api/app/Services/Leave/LeaveService.php) keeps the date, overlap and balance checks and remains the only code that writes the leave record. The route decides who acts next.
- The Director's decision fills the existing supervisor fields and step 3 fills the existing HR fields. The full history is in the route tasks.

Leave uses the shared workflow tables, screens and safety locks. It adds no tables of its own.

### Trying it safely

1. **Check mode.** For each new ICTS request, Workforce works out the route and records who would have been asked. The present approval still runs. HR reviews the differences and the unresolved cases.
2. **Publish for ICTS annual leave** after every active ICTS officer resolves to a confirmed manager and Director step, or is on an agreed exception list.
3. **Turn off** by retiring the route. New requests return to the present steps. Open requests finish on their saved route or are reassigned by HR.

### Acceptance

- [ ] Officer, manager, Corporate Services member and Director requests each follow the table above.
- [ ] The Director cannot take the direct manager's step for an officer.
- [ ] Self-approval, former office holders and expired stand-ins are refused.
- [ ] Two people in the same team deciding at once produce one decision and one leave record.
- [ ] Return, resubmit, cancel and reassignment keep the full history and the right balance.
- [ ] Leave outside ICTS, and other leave types, behave exactly as before.

### Holiday Passage follows separately

Phase 5B adds the passage as its own request linked to the leave, with Finance and Payroll steps. Its first task opens only when the leave is final. A delay there never changes the leave. It needs people outside ICTS, so it waits for MoFT to confirm the Finance team, the Payroll team, the eligibility rules and the financial delegation.

### Order of work

| Order | Work | Needs first |
|---|---|---|
| 1 | Link ICTS staff to employee records (Phase 4) | HR roster |
| 2 | Build the modules, then Phase 4D, and complete the missing managers | Named HR approver and AD administrator |
| 3 | Build Phase 5A and run it in check mode | Confirmed managers, Director and Corporate Services team |
| 4 | Publish the ICTS annual leave route | HR and Director sign-off on check mode results |
| 5 | Design and build Phase 5B | MoFT Finance and Payroll decisions |

### Decisions still needed

1. **MoFT HR:** name the HR approver for ICTS and an alternate.
2. **ICTS:** name the AD administrator, an alternate, and the ICT Corporate Services team members.
3. **HR and the Director:** confirm that leave is final after the Corporate Services check.
4. **ICTS and HR:** decide when a second person starts publishing workflows, and who it is. Until then the Administrator does both.
5. **MoFT:** confirm who the Director reports to and who approves the Director's leave.

## Original ICTS pilot reference

The sections below describe the original reporting pilot and its acceptance criteria. The delivery stages in section 6 apply to that pilot within the wider roadmap.

## 1. Decisions and boundaries

| Area | First release |
|---|---|
| Product | SIG Workforce. Keep Time & Attendance and Leave as recognisable modules. |
| Scope | SIG ICT Services Division (SIG-ICTS) under MOFT. Include the Director, deputies, administrative staff, managers, officers and all other approved ICTS staff, regardless of job title or existing Workforce login. |
| Membership | Use confirmed SIG ICTS Entra group object IDs and include nested user membership. Never fall back to a tenant-wide import. |
| Reporting line | Read each officer’s manager relationship through Microsoft Graph. Use the manager relationship for edges and job titles for labels. |
| Corrections | The designated administrator makes corrections in Entra where editable. For attributes mastered in on-premises AD, the AD administrator updates the source and waits for synchronisation to Entra. Workforce only reads the result. |
| Authority | A reporting line describes supervision. Leave approval, acting appointments, financial delegation and application permissions require their own rules. No approval or role changes in this release. |
| Rollout | Rebrand the existing product. Restrict the new chart to the ICTS pilot behind a separate feature flag. |

**Two distinct views** belong under Organisation. The existing **Organisation structure** shows ministries, divisions and units. The new **Reporting lines** shows people connected by their manager relationships. Keep existing HR maintenance controls outside the new view.

## 2. Rebrand TAMS

### Supplied asset

- Windows source — `C:\Users\bkeni\Downloads\sigworkforce.png`
- WSL source — `/mnt/c/Users/bkeni/Downloads/sigworkforce.png`
- Verified file — 1254 × 1254 RGB PNG. Inspect the artwork against light and dark surfaces before producing icons. Preserve the original aspect ratio and source file.

Copy the supplied file into the target repository as a versioned branding source, for example `branding/workforce/sigworkforce.png`. Builds should work without access to a developer’s Downloads folder.

| Surface | Implementation work |
|---|---|
| Branding build | Adapt `scripts/build-sigtime-branding.sh` and its image generator to use the new source. Retain compatible output filenames where useful. Regenerate application logos, favicon and kiosk assets. |
| Web portal | Review `apps/attendance-web/index.html`, `src/branding.ts`, `vite.config.ts`, `src/App.tsx`, login, registration, administration, kiosk and help pages. Update title, header, alternative text and visible product references. Preserve content-based cache versioning. |
| Reports and communications | Update the Director and Permanent Secretary PDF branding, printable pages, email templates, notifications and user guidance. Leave already issued records intact. |
| Tablet application | Update `apps/kiosk-app/App.tsx`, `app.config.js`, launcher icon, splash and header. Set the display name to **SIG Workforce Kiosk**. Test an upgrade on an already paired device. |
| Identity and catalogue | Coordinate the Entra enterprise application display name and logo, SYSCAT listing and launcher links with SIG ICTS. Keep SIG Identity wallet branding distinct. |

Preserve the existing `/attendance/` path, API routes, app registration identifiers, redirect URIs, package IDs, signing keys, database, employee identifiers, sessions and kiosk pairing records. A package or infrastructure rename is outside this branding change.

**Acceptance** — Both fresh and previously cached browsers display the approved artwork. The kiosk upgrades without requiring re-enrolment. Sign-in, check-in, attendance, leave and PDF generation continue to work. Search for remaining user-facing TAMS labels and document any intentional historical references.

## 3. SIG ICTS reporting tree

### User journey

1. Open **SIG Workforce → Organisation → Reporting lines → SIG ICT Services**.
2. See the confirmed Director or candidate branches and direct reports, the number of staff included, data exceptions and the last successful refresh. Expand a branch to see its officers.
3. Search by officer name or job title. Selecting a result expands its ancestors, centres the officer and highlights the path to the highest verified manager.
4. Select a card to see the officer’s title, organisational unit, immediate manager, direct reports and reporting chain. Provide **Focus on team**, **Show full chart**, **Expand all**, **Collapse all** and **Fit to screen**.
5. Open **Needs review** to find missing managers, incomplete titles, conflicting records and broken chains. Show the issue and the source field to correct. Keep this page read-only.
6. After the administrator corrects the directory, use **Refresh from Entra** or wait for the next scheduled refresh. Confirm the changed edge and timestamp.

### Illustrative layout

The names and positions below are placeholders. The chart must reflect the actual directory even when it differs from this illustration.

```text
SIG Workforce / Organisation / Reporting lines
SIG ICT Services                     Last successful refresh [time]
[Find an officer or title]   [Fit to screen]   [Needs review]   [Refresh]

                         [Director · Officer A]
                              /       |       \
                   [Deputy B]    [Deputy C]    [Admin D]
                    /     \           |
              [Officer E] [Officer F] [Officer G]

Selected officer     Officer F
Reports to           Deputy B
Reporting chain      Officer F → Deputy B → Director A
```

Use an expandable top-down chart with zoom, pan and keyboard focus. Provide an equivalent indented list for small screens, keyboard navigation and screen readers. Show direct report counts on cards and distinguish exceptions with text as well as colour. Use a neutral placeholder when a title is missing. Staff photos and bulk export are optional later decisions.

### How to interpret the data

- Identify officers by **tenant ID and Entra object ID**. Never join by name, email or job title. An administrator in the organisation chart does not acquire application administrator privileges.
- Determine scope from approved groups. Do not use a walk down from the Director as the sole member list. That would hide officers whose reporting lines need correction.
- The Director’s object ID is optional. Without it, show separate candidate branches for external managers and managers with reports but no assigned manager. With it, validate the confirmed Director as the top of the view. If their manager is outside the pilot, stop at the division boundary. Do not infer a Director from a title or make someone a direct report merely to complete the tree.
- Show a separate exception list for people who cannot reach a candidate root or the configured Director. Every enabled in-scope person must be accounted for once in the connected chart or unresolved list. A person may also carry a data-quality warning.
- Never infer reporting order from titles, group nesting, alphabetical order or application permissions. An acting officer may appear according to the directory relationship. Approval powers stay in the existing authorised workflow.

## 4. Implementation design

### Existing components to reuse

All paths in this section are relative to the digital trust repository.

| Component | Use |
|---|---|
| `apps/attendance-api/database/data/sig-organisation.md` | Already identifies SIG ICT Services Division under MOFT and calls for an approved internal chart. Confirm the pilot unit instead of inventing subordinate teams. |
| `apps/attendance-api/app/Services/Identity/EntraClient.php` | Reuse the group user reader and batched manager lookups. The client already selects names, titles and enabled status. Verify the pilot app can read both members and managers. |
| `apps/attendance-api/app/Services/Identity/EntraDirectorySync.php` | Review existing employee placement, manual supervisor overrides and automatic supervisor-role logic. Keep the chart refresh separate from these writes. |
| `apps/attendance-api/app/Services/Organisation/OrgStructure.php` | Reuse relevant traversal patterns. Keep organisational parent IDs separate from person-to-manager links. |
| `apps/attendance-web/src/pages/Organisation.tsx` | Add a permission-controlled Reporting lines tab and separate chart component. |
| `apps/attendance-api/app/Services/Leave/LeaveService.php` | Regression-test existing supervisor decisions, stand-ins and HR escalation. Do not change approval routing. |

**Critical safeguard** — The existing sync can update supervisors and grant supervisor roles. Do not enable an operational group link solely to populate the chart. Give the pilot its own read-only group allowlist and refresh service. Do not call employee creation, placement, supervisor assignment or role-grant routines. A chart refresh must leave manual HR decisions, existing TAMS sync settings and leave approvers unchanged.

### Proposed data flow

```text
Approved SIG ICTS directory groups
           ↓
Entra group members and manager IDs
           ↓
Read-only Workforce refresh → validate scope, duplicates and cycles
           ↓
Last successful ICTS snapshot → scoped API → chart and exception list
```

1. Configure feature enablement, approved ICTS group IDs, an optional Director object ID and refresh interval. Default the feature off. An empty allowlist must stop the refresh and display a configuration message.
2. Read every page of nested group membership, deduplicate by identity and exclude disabled accounts from the active chart. Fetch manager IDs in batches. Use the least directory read permissions verified for this flow. No directory write permissions are required by the feature.
3. Keep a minimal snapshot with tenant, unit, person ID, display name, title, manager ID, issue flags and refresh time. Keep inactive or departed staff out of the current chart. Never interpret disappearance as confirmed termination.
4. Build a manager-to-reports index. Detect loops and disconnected branches before rendering. Do not return out-of-scope manager profiles. If available, compare with the existing Workforce supervisor for authorised reviewers and label differences without overwriting either source.
5. Publish atomically after all required reads succeed. On a transient failed page, invalid response or incomplete batch, retain the previous snapshot, show its age and record the failure. Withhold the snapshot when group access is revoked. Treat an unexpected empty result or missing configured Director as requiring review before replacing a populated chart.
6. Start with a proposed 30-minute scheduled refresh plus a rate-limited manual refresh. Prevent overlapping runs. Show last attempt and last success separately. Account for upstream AD-to-Entra sync delays.
7. Serve the latest snapshot through a proposed authenticated `GET /org/reporting-lines` and a separate authorised `POST /org/reporting-lines/refresh`. Follow the existing API base path. Resolve tenant and permitted unit on the server. Do not accept arbitrary group IDs from the browser.

### Exceptional cases

| Situation | Expected result |
|---|---|
| Officer belongs to multiple ICTS groups | One card. Membership in multiple groups creates no extra reporting lines. |
| Manager is missing | Show **Manager not set** after a confirmed missing relationship. A failed lookup must never be presented as a vacancy. |
| Manager is outside ICTS | Show **Reports outside ICTS** without disclosing an unauthorised profile. Treat the confirmed Director’s external line as an expected boundary. |
| Self-reference or circular chain | Flag affected officers, stop traversal and list any disconnected reports. Keep healthy branches usable. |
| Missing job title or conflicting name | Retain the officer and show the field requiring correction. |
| Configured Director absent or several disconnected roots | Preserve the previous view if the configured Director is absent. In discovery mode, show separate branches. Never promote an officer automatically. |
| Manual Workforce supervisor differs from Entra | Clearly label the displayed relationship as the Entra manager. Refer the difference to HR before changing any workflow. |
| Group access revoked or pilot scope changed | Invalidate access to the old scope immediately. Serve cached data only while the viewer and snapshot remain authorised for the same scope. |

## 5. Permissions and administration

| Responsibility | Proposed pilot access |
|---|---|
| Director and authorised ICTS reviewers | View the ICTS tree and reporting exceptions. |
| Designated Workforce administrator | Configure pilot scope, refresh and inspect sync diagnostics. No editing of directory reporting lines from Workforce. |
| Entra or AD administrator | Correct membership, job title or manager in the authoritative directory. |
| HR or delegated authority owner | Validate disputed reporting lines and any future use for approvals. |
| Other staff, kiosk users and unrelated ministries | No access by default. A personal reporting-chain view can be considered later. |

Enforce permissions on every API request, including search, refresh and cached results. Audit chart access and refresh outcomes with actor, unit, time and summary counts. Exclude tokens, full directory payloads and search terms from logs. Agree retention and access rules with SIG ICTS before enabling the pilot.

## 6. Delivery and acceptance checklist

| Stage | Work | Exit evidence |
|---|---|---|
| 1. Baseline | Confirm the approved ICTS roster, group IDs, optional Director ID, designated reviewers, directory edit process and approved logo. Record current attendance and leave behaviour. | Named pilot owner and comparison roster with a reference date. |
| 2. Branding | Update source artwork, labels, generated assets and user guidance. Build web, PDF and kiosk outputs. | Visual review and upgrade smoke test. |
| 3. Directory reader | Implement scoped read-only preview, validation, caching, refresh and permissions. | Automated tests with nested groups, duplicate members, missing managers, cycles, external managers and failed batches. |
| 4. Chart | Add the interactive tree, search, team focus, reporting path and unresolved list. | Desktop, tablet and keyboard walkthrough using synthetic records. |
| 5. ICTS pilot | Compare the live chart to the approved roster. Validate corrections in the directory and refresh. | Director or nominated reviewer confirms the chart or records outstanding exceptions. |
| 6. Release | Publish the product branding and enable the chart only for approved ICTS reviewers. | Release record, support instructions and tested rollback. |

### Pilot demonstration

- [ ] Verify counts for all approved ICTS staff, including deputies and administrative officers. Reconcile any missing or unexpected identities.
- [ ] Select a known officer and trace the reporting chain to the Director. Check a direct report and a multi-level team.
- [ ] With an approved test identity, have the directory administrator change the manager at source. After sync, verify that the officer moves exactly once and disappears from the previous manager’s team.
- [x] Verified locally that an unauthorised officer cannot fetch the chart or trigger a refresh through a direct request.
- [ ] Simulate a directory failure and verify the stale-data warning, last successful snapshot and audit entry.
- [ ] Compare employee records, supervisor assignments, role grants and pending annual-leave approvers before and after chart refresh. Expect zero chart-induced changes.
- [ ] Test existing local and Microsoft sign-in, attendance, leave, kiosk pairing and reports after rebranding.

### Rollback

Disable the chart flag and scheduled reader, restrict stored snapshots and restore the previous branding build if needed. Preserve existing application identifiers, staff records, history and kiosk enrolment. The pilot makes no directory writes to reverse.

## 7. Later decisions

After ICTS validates the reporting tree, assess position numbers, vacancies, acting appointments, effective dates, delegation limits and approval rules. Entra manager relationships alone cannot establish an approved post or the legal authority to approve a transaction. Before using the chart for annual leave, test self-approval prevention, conflicts, absent managers, HR escalation and the treatment of applications already in progress. Expand ministry by ministry after the ICTS pilot review.
