# SIG Workforce implementation plan

**26 December 2026 · SIG ICT Services pilot · Phase 4D in progress · Phase 5A published locally · Phase 5C monitoring built locally**

SIG Workforce runs in the local Docker environment. The portal reads groups linked in Organisation through a dedicated Microsoft Graph connection. ICTSU-GrpIT is linked to SIG ICT Services Division under Finance and Treasury. It has no AMIS runtime dependency. UAT remains separate.

## Delivery roadmap

| Phase | Status | Outcome |
|---|---|---|
| 1. Branding | Implemented locally | Workforce name, supplied logo and blue theme. Paired device upgrade testing is outstanding. |
| 2. Entra integration | Live locally | Read nested ICTS group membership and manager IDs. No operational sync or account provisioning. |
| 3. Reporting lines | Live locally | Search, chart, accessible list, team focus, data exceptions and scheduled refresh. |
| 4. Employee directory and reconciliation | In progress | Search scoped staff, review eligible matches and record or reverse individual HR-approved directory links. |
| Modules. [Directory and Workflow](#directory-and-workflow-as-configurable-modules) | Steps 1 and 2 built locally | Switch each module on by ministry or division and change workflows on screen. |
| 4D. [Manager change requests](#phase-4d--manager-change-requests) | Supervisor confirmation live locally | [Use Entra manager](#use-entra-manager) is available. The request, approval and AD verification workflow is pending. |
| 5. [Workflow management and cross-group approvals](#phase-5--workflow-management-and-cross-group-approvals) | In progress | Annual Leave runs in local Docker. Holiday Passage remains a separate simulation. |
| 5A. [Approval routes for ICTS leave](#phase-5a--approval-routes-for-icts-leave) | Published locally | ICTS Annual Leave version 3 routes through the Management Team, Director Team and Corporate Team. [Deputies and the Director start later](#different-routes-for-different-staff). |
| 5B. [Holiday Passage](#holiday-passage-follows-separately) | Awaiting MoFT decisions | Confirm eligibility, financial delegation and the Finance and Payroll teams. |
| 5C. [Application access and Entra identity governance](#phase-5c--application-access-and-entra-identity-governance) | **In progress** | One access group per ministry. Monitoring is built locally; enforcement is not. Pilot `GrpSIGWorkforce-MOFT` for MoFT, starting with ICTS. Compare membership before enforcing access. |
| 6. [Workforce portal, My Team and leave rollout](sig-workforce-phase-6.md) | 6A through 6A.2 and 6B.2 through 6B.6 built locally | 6A reorganises menus. [6A.1](sig-workforce-phase-6.md#6a1--personalised-home) adds personalised Home. [6A.2](sig-workforce-phase-6.md#6a2--announcements-and-circulars) adds announcements and downloadable circulars. [6B.2](sig-workforce-phase-6.md#6b2-my-requests) adds My Requests. [6B.3](sig-workforce-phase-6.md#6b3-my-approvals) adds My Approvals. [6B.4](sig-workforce-phase-6.md#6b4-my-team) adds My Team with a calendar for supervisors. [6B.5](sig-workforce-phase-6.md#6b5-my-documents) adds My Documents. [6B.6 SIG Applications](sig-workforce-phase-6.md#6b6-sig-applications) lists verified group-based links. 6C introduces the service catalogue and forms. Validate team scope and publish approved leave routes during rollout. |
| 7. Executive reporting | Planned | Aggregated workforce measures with scoped access. |
| 8. UAT | 1.1.27 installed 27 December 2026. 1.1.28 (portal, new address) in preparation | Release package, migration checks, acceptance evidence and rollback. |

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
2. Compare the Entra identity with existing active employees in your approved units. Work email and employee number matches rank suggestions. A name search only narrows the list. Nothing is preselected. Leave the member unlinked when the evidence is insufficient.
3. Verify the pair against the HR roster. If the employee already has an eligible login, the administrator may also include it. The login must already belong to the selected employee. The workflow never creates a new login.
4. Enter the HR approval reference and confirm the identity check. The administrator attests to approval obtained outside Workforce. The application records the reference but cannot verify an external HR ticket.
5. Select **Confirm link**. Reload the directory to verify the employee number and linked login. For a correction use **Remove directory link**, enter the approval reference and confirm removal. Review the correct pair before linking again.

The application stores the tenant and Entra object ID, employee ID, optional user ID, approving reference, recording administrator and time in `directory_links`. Existing Microsoft sign-in fields, passwords, permissions, placements, supervisor assignments and leave routing stay unchanged. Directory associations do not grant Microsoft sign-in. The operational Entra sync remains separate.

The server rejects disabled identities, inactive or held employees, deleted records, duplicate links, mismatched logins and outdated reviews. A failed or overdue directory refresh blocks new matches. A fresh snapshot or a changed candidate requires a new review. The database enforces one association per tenant and object ID, employee and linked login. Removal deletes the association only. Both decisions are audited within the same transaction as the change.

### Onboard an employee from the directory

Implemented locally on 26 December 2026. Start with one officer and their manager. HR needs create permission for both **Employee directory** and **People and credentials** to create a record. Each person requires an individual review.

1. Open [Employee Directory](https://localhost:9443/attendance/employee-directory), select **Employee unlinked**, choose the person and open **Review matches**. Check the HR roster and existing records. Use **Confirm link** for an existing employee.
2. If HR confirms a new record is needed, choose **No existing match? Create employee**. Check the name, title, work email and full organisation path. The unit comes from the approved group placement or reviewed placement. Resolve conflicting or missing details before proceeding.
3. Enter the HR employee number, preserving leading zeros, and the HR approval reference. Verify the confirmation and select **Create and link employee**. A missing Entra number is allowed. If present, it must agree with the HR number.
4. Repeat for the manager. Once both records are linked, open [Supervisors to confirm](https://localhost:9443/attendance/directory-changes/supervisors) and review **Use Entra manager** separately. Check the manager has an active Workforce login before testing workflow routing.

The server rechecks the current snapshot, permissions, unit, identity and possible duplicates. A matching name, work email or existing number may require HR investigation, including inactive records. The transaction creates an active manual employee, a directory link and audit entries together. Removing the link leaves the employee in place. This action creates no account and assigns no role or supervisor. The work email is available to existing identity matching processes. Directory refresh never onboards anyone automatically.


| Method | Path below `/attendance/api/v1/org/employee-directory` | Purpose |
|---|---|---|
| POST | `/matches` | Review the eligible local employees and compare details |
| POST | `/links` | Revalidate the selected pair and record the decision |
| DELETE | `/links/{id}` | Remove a directory association after confirmation |

### Use Entra name and job title

**Built locally 26 December 2026.** For a linked employee, the Employee Directory compares the name and job title in Entra with the employee record. The **Details differ** filter lists everyone to check. An operator with Employee directory → Update enters an HR reference and clicks **Use Entra name and job title**.

- Nothing is copied by a refresh. Each person is confirmed separately and the old and new values are audited.
- The server compares the values shown with the current ones and refuses if either side changed.
- A job title missing in Entra never clears the one in Workforce. Nobody updates their own record.
- The name on the person's login changes too, because approvals and the leave form use it. Usernames, roles and sign-in stay the same.
- The leave form reads the current record, so forms downloaded again show the new name and title.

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
3. Agree separate access rules before exposing photos, attendance histories or leave balances. Directory refresh is read-only for employee records. Creating an employee and confirming a supervisor each require a separate HR decision.

## Directory and Workflow as configurable modules

**Decided 25 December 2026. Steps 1 and 2 are built in the local environment. Phase 5A now uses the engine locally.** Phase 4 becomes the **Directory** module and Phase 5 becomes the **Workflow** module. Both are managed on screen. ICTS becomes the first unit switched on, not a name in the code.

### Decisions

| Question | Decision |
|---|---|
| How much of a workflow can be changed on screen? | Steps can be added, removed, reordered and assigned. A few safety locks always apply. |
| Who changes a workflow? | The Administrator drafts and a second person publishes. The rule has been on in local Docker since 26 December 2026. |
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

**Second-person rule.** When it is on, the person who drafts a version cannot publish it. This applies to the Administrator too. It is on in local Docker, where a separate account with the Workflow Publishing Administrator role publishes. When it is off, one Administrator can do both. Each version records who drafted it and who published it.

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
| 3 | Phase 4D manager changes, as the first workflow | Supervisor confirmation available separately. Change requests next. |
| 4 | Phase 5A leave, in check mode first | On in local Docker. Check mode built 27 December 2026 for UAT 1.1.26 |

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
- Published leave workflows apply to new Annual Leave requests in local Docker. Manager change requests remain pending implementation.
- The engine routes requests, records decisions and stand-ins, returns and resubmits, and sends steps with nobody to decide to a review queue. The local Leave page shows assigned steps.
- `attendance:approvals` runs hourly in the scheduler. It sends reminders and moves steps to review. It never decides. The UAT server's reminder script does not run it yet; add it with step 3.
- Checks: the API test suite, and `scripts/attendance/workflows-selftest.php` on the real database.

## Phase 4D — Manager change requests

**Change request design agreed 25 December 2026. Only supervisor confirmation is implemented.** **Building the rest was deferred on 26 December 2026:** the live leave route uses teams, so nothing depends on it yet. Workforce becomes the place where a manager change is requested, approved and checked. AD stays the place where it is made. Workforce gets no write access to AD or Entra.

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

This is a deliberate exception to the rule that a chart refresh changes no employee record. It applies only to an approved request. Direct AD changes do not alter supervisors unless HR confirms them with **Use Entra manager**. No role or login is changed.

### Use Entra manager

**Built locally 26 December 2026.** The chart can already show the right manager while the employee record has no supervisor. Workflows read the employee record, so a "Person's supervisor" step then finds nobody. HR can copy the manager across without a change request, because nothing changes in AD.

Open [Workflows → Supervisors to confirm](https://localhost:9443/attendance/directory-changes/supervisors) or use the shortcut in Employee Directory. The page requires Manager changes → Update (`directory_changes`), an organisation or all-scope role and the Directory module in the relevant units. The Workflow switch and access to the full Employee Directory are independent. No role grants were changed.

1. A **Supervisors to confirm** list shows each matched person's Entra manager beside their Workforce supervisor. It lists people whose supervisor is empty or different.
2. HR selects up to 20 missing supervisors, clicks **Review selected**, checks the names, enters a reference and clicks **Use Entra manager**. Nothing is copied without this confirmation.
3. Empty supervisors can be confirmed together. A different supervisor is replaced one person at a time, with both names shown, because HR may have chosen it on purpose.
4. **Needs attention** explains missing employee matches, missing managers and other blockers. An authorised directory operator must verify both employee links before confirmation.

These rules apply to every row:

- The person and the manager are both matched to active employee records, and both are within the HR officer's organisation.
- The manager comes from the latest successful refresh. The server reads it again when HR confirms. If it has changed since the list was shown, that row is refused.
- Nobody confirms their own supervisor.
- A supervisor who already reports to the person, at any level, is refused.
- A person with an open manager change request is left out until it finishes.
- The supervisor is saved as chosen by HR, so the staff sync does not overwrite it. A later change in Entra puts the person back on the list. It does not change the supervisor.
- Requests already in a workflow keep the person they were sent to. Leave that still uses the present supervisor and HR steps follows the new supervisor at once.
- The audit entry keeps the old and new supervisor, the reference and the time of the refresh used.

Confirmation checks the directory snapshot, then reads the selected managers again from Graph. It ignores local preview overrides. Each batch saves its updates and audit entries in one transaction. Any failed row prevents the entire batch from being saved. The service uses `employees.supervisor_id`, `supervisor_source = manual`, existing employee links and the audit trail. No new table is required.

The current guard excludes unfinished `manager_change` approvals in `approval_requests`, including returned requests. When the separate AD change workflow is built, extend that guard through pending AD work and final verification.

**Local check on 26 December.** All 71 members required employee matching. Thirteen had a manager within the directory snapshot. No live supervisors were updated. Synthetic tests verified bulk confirmation, replacement, rejection, rollback and the **Try it** supervisor step. That step also requires an active Workforce account for the manager.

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
| HR officer whose organisation covers ICTS | Request, approve others' requests, use the missing managers screen, confirm supervisors with **Use Entra manager** |
| Administrator | Request, view and confirm supervisors with **Use Entra manager** |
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
| GET | `/directory-changes/supervisors` | Entra manager beside Workforce supervisor, where they differ |
| POST | `/directory-changes/supervisors` | Confirm the Entra manager for the chosen people, with a reference |

**Request manager change** appears beside a person in Reporting lines and the Employee Directory. A new **Directory changes** page has three lists: waiting for me, in progress and finished. Pending changes show as a note on the person's card and never redraw the chart. Notices go through the existing in-app and email service.

### Acceptance

- [ ] A change goes from request to `verified` with a real test account, and the person moves once on the chart.
- [ ] Marking a task applied without changing AD never verifies it and shows it as overdue.
- [ ] Self-approval, requester approval, loops, stale requests and a second open request are refused.
- [ ] A failed or partial Entra refresh changes no request and no supervisor.
- [ ] An unlinked person's supervisor stays unchanged and updates after linking.
- [ ] A batch with one invalid row saves nothing and names the row.
- [x] **Use Entra manager** fills an empty supervisor from Entra, and **Try it** then names that person for the supervisor step.
- [x] It refuses a person's own record, an unmatched person or manager, a loop, a manager that changed since the list was shown, and anyone outside the HR officer's organisation.
- [x] A refresh alone never changes a supervisor, including one confirmed this way.
- [ ] Users without the permissions are refused by the API, not only by hidden buttons.
- [ ] HR confirms the finished ICTS chart against its own roster.

### Later: automatic AD updates

Microsoft's API-driven provisioning can send changes to on-premises AD through an agent on a Windows server. It needs Entra ID P1 or higher. It would replace step 4 only. Consider it after the manual process has run cleanly, and first confirm that it can update only the Manager field of existing accounts. Workforce would need a separate credential for it.

## Phase 5 — Workflow management and cross-group approvals

**Proposed design for review with ICTS, MoFT Corporate Services, Finance and Payroll.** The [current leave service](apps/attendance-api/app/Services/Leave/LeaveService.php) supports a supervisor decision and an optional HR decision. The additional stages below are a worked example awaiting confirmation of SIG delegations. The ICTS route is active only in local Docker. No payment processing is active.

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

**Current route: version 2, published in local Docker on 26 December 2026**, reference `Annual-Leave-ICTS-V2`. It applies to Annual Leave only and replaced version 1, which is retired and described below for the record.

| Step | Responsible | Action |
|---|---|---|
| 1 | ICTS Management Team | Recommend or return |
| 2 | ICTS Director Team | Approve, return or reject |
| 3 | ICTS Corporate Team | Check and complete, or return |

Any one member of a team can act on its step. The applicant's own supervisor is not a step in version 2, so confirmed supervisors do not affect who receives the request. The Director's leave can be approved by the other Director Team member.

**Version 1 (retired).** Revision 4, reference `LOCAL-TEST-ICTS-ANNUAL-20261226`, applied to new Annual Leave requests across SIG ICT Services, including units that inherit the route. Existing requests and other leave types keep their previous approvals. The integration starts new workflows only in local and testing environments.

### ICTS annual leave route

| Step | Responsible | Action |
|---|---|---|
| 1 | Direct manager | Approve, return or reject |
| 2 | ICTS Director | Approve, return or reject |
| 3 | ICT Corporate Services | Recommend or return |
| 4 | HR for the applicant's unit | Check and complete, or return |

One Director decision covers the first two steps when the Director is also the manager. The applicant cannot decide any step. A Director applying without a confirmed higher authority needs review. Corporate Services membership gives access to the current task only. The final HR decision rechecks dates, working days and available balance before recording leave.

### Local walkthrough

1. Open [My leave](https://localhost:9443/attendance/my-leave) as `test-gideon` or `test-jacinta`. Each has two test days for 2026 and two for 2027. The three local test account credentials are in the private, Git-ignored file `.local/icts-test-logins.txt`.
2. Select Annual leave and a working day. Sending a request reserves the days. [Leave approvals](https://localhost:9443/attendance/leave) shows the current step and earlier decisions. Gideon's request goes to Barry, then Steve, then the Corporate Services team, then HR.
3. Jacinta reports to Steve. Her request skips the duplicate manager step. The synthetic `test-icts-backup` Officer is the only other team member and can review her request. Replace the synthetic appointment with an authorised officer before operational use.
4. A return requires a note. Under **My leave**, use **Edit and resubmit** to revise the reason and restart approval. Cancel and submit again to change dates.
5. For missing reviewers and late steps, use [Approval workflows](https://localhost:9443/attendance/workflows) with workflow update permission. Choose an eligible replacement and record the reason. Reassignment does not approve the request.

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
6. An authorised workflow administrator can reassign a blocked or late step with a reason. Only assigned reviewers may decide it.
7. Nobody decides their own request. The person who completes step 4 must differ from those who decided earlier steps.
8. **Return** sends the request back to the applicant for changes. The original dates stay reserved until it is resubmitted or cancelled. Resubmitting starts again at step 1.
9. Late steps send a reminder and then appear in the workflow review queue. Nothing is approved because time has passed.

### Fitting into the current leave service

- A request uses a route only if one is published for its leave type and the applicant's unit. All other requests keep the present supervisor and HR steps. Requests already open when a route is published finish on the old steps.
- `leave_requests.status` keeps its five values, so reports, Outlook notices and the calendar pilot continue to work. The first three steps and returned requests show as `pending_supervisor`. HR completion shows as `pending_hr`. Screens take the exact step name from the route.
- [LeaveService](apps/attendance-api/app/Services/Leave/LeaveService.php) keeps the date, overlap and balance checks and remains the only code that writes the leave record. The route decides who acts next.
- The Director's decision fills the existing supervisor fields and step 4 fills the existing HR fields. The full history is in the route tasks.

Leave uses the shared workflow tables, screens and safety locks. It adds no tables of its own.

### Check mode as built

Built 27 December 2026 for UAT 1.1.26. `ATTENDANCE_LEAVE_WORKFLOW` is `off`, `check` or `on`. It is on in local Docker and off on UAT unless set.

- In check mode the supervisor and HR approve as before. When an Annual Leave request is sent, Workforce stores who was asked and who each step of the published workflow would have gone to that day. It notifies nobody. A failure in the check is logged and never stops the request.
- **Workflows** lists the newest 200 checked requests in the reader's units, for people who may publish. It marks steps nobody could take. The list is hidden once the setting is `on`.
- A request keeps the approval it started with, whatever the setting becomes.

### Proposed checks before deployment beyond local Docker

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

### Local annual leave routing check, 26 December 2026

The read-only Entra check returned Gideon Garebola → Barry Keni → Steve Erehiru. At the initial check, none of the three had an employee link in the directory. The current Director office holder had a matching work email for Steve and one active account. An email match alone cannot establish identity.

ICTS draft revision 3 used two approval decisions followed by HR completion. In the isolated tests in `apps/attendance-api/tests/Feature/WorkflowTest.php`, synthetic officers exercised both that draft and the proposed manager recommendation → Director approval → ICT Corporate Services completion. A Corporate Services team member without HR permission could not take the draft's HR step.

The separate Holiday Passage test uses a test-only route and assumes eligibility after leave completion. Finance returned the request for evidence and approved it after resubmission. Payroll completed it once. Early and duplicate decisions were refused, and the completed leave approval stayed unchanged. These tests exercise the approval engine only. They do not implement eligibility, leave balance posting, payroll payments or the handoff between systems. No route was published in the local application.

**Local test data, 26 December 2026.** Four directory links were saved under `LOCAL-TEST-ICTS-2026-12-26`. Barry and Steve retained their existing employee records. Gideon and Jacinta have random test numbers. Workforce matches Entra for Gideon → Barry → Steve and Jacinta → Steve. The ICT Corporate Services team now includes Jacinta. Gideon and Jacinta have local Officer test logins. Verify all four links, numbers and appointments with HR before operational use.

**Local verification.** Both test applicants completed the published route in SQL Server transactions. Each approval created one leave record and used one day. Rolling back restored the balances and left no test requests. Browser checks covered the three logins, the submission form, the assigned queue and a simulated recommendation. Automated tests also covered missing supervisors, reassignment, duplicate decisions, insufficient balance at completion, return, resubmission, cancellation and the existing route for other leave types.

### Holiday Passage follows separately

Phase 5B adds the passage as its own request linked to the leave, with Finance and Payroll steps. Its first task opens only when the leave is final. A delay there never changes the leave. It needs people outside ICTS, so it waits for MoFT to confirm the Finance team, the Payroll team, the eligibility rules and the financial delegation.

### Staff with attendance only

**Built locally 26 December 2026.** Some people, such as advisers, clock in and out but have no leave in Workforce. **My attendance and leave** is now two permissions, **My attendance** and **My leave**. Existing roles have both, so nothing changes for current staff. The new role **Advisor (attendance only)** has My attendance and not My leave.

- The API refuses leave requests, balances, corrections and leave forms without My leave. The menu entries are hidden.
- The advisor's clock-ins stay in attendance reports. With no leave recorded, a day away counts as absent. They can give a reason afterwards, or HR can record leave or duty for them.
- An advisor who is in an approval team, or supervises someone, still sees the steps they must take.
- A first Microsoft sign-in creates an Officer account. Create the advisor's account first, or change its role afterwards.
- First people: David Air and Lewis Harold Herbertson, agreed 26 December 2026. Both still need an employee record and a login. Neither is in `GrpSIGWorkforce` yet.

### Corporate Services officer

Built 27 December 2026 for UAT 1.1.27. MoFT Corporate Services Support Division is the ministry's human resources and administration. The role reads reports, performance, leave records, staff, organisation and schedules, and has its own attendance and leave. It changes nothing. It leaves out absence and lateness reasons, because they hold medical documents, and the payroll check.

The account's unit decides whose records it sees. `CorporateServicesSeeder` gives Frank Wate the Ministry of Finance and Treasury, with a staff record in the division and a placeholder employee number. HR officers who decide leave or change records keep the HR officer role.

### View as another role

Built 27 December 2026 for UAT 1.1.27. The Administrator chooses **View as…** in the menu under their name, then a role and a ministry, division or unit. Workforce then shows the menu, pages and people that role would have there. Any role with the scope Organisation can be chosen.

- The server applies the role and unit to every request, so the view follows the real permission, module and unit rules.
- Nothing can be changed during a view. The server refuses every change with `VIEW_ONLY`.
- The Administrator's account is never altered. The choice is kept in their session and ends with **Exit view** or signing out.
- My attendance, My leave and notifications are left out, because they would be the Administrator's own.
- Starting and ending a view is in the audit trail under the Administrator's name.

### Menus and My Identity

**Phase 6A deployed locally 27 December 2026.** [Navigation plan and checks](sig-workforce-phase-6.md). My Workspace links to My Identity in My Attendance. Tasks & Approvals contains Leave Approvals for authorised reviewers, including assigned team members and stand-ins. Workforce Management contains Leave Management for authorised staff. My Team links to Reporting Lines. The [officer guide](docs/officer-guide/README.md) covers the pilot menus. Earlier menu names below and in older attachments refer to previous releases.

### Administration: find accounts and delete sites

**Built locally 26 December 2026.** **Accounts** has a search over name, username, role, employee number, unit and status, and shows 10 accounts until you search or choose **Show all**. **Sites** has a **Delete** button, for the Administrator role by default (`devices` delete permission).

- A deleted site is kept under **Deleted items** and can be restored. Past clock-ins and kiosks keep its name.
- A site cannot be deleted while an active kiosk is registered there, while it is the site set for web clock-ins, or when it is the last active site.
- A kiosk at a deleted site cannot be enabled until the site is restored.

### ICTS setup as a seed

**Built locally 26 December 2026, before the UAT release.** Teams, groups and the workflow are data, so a release does not carry them. `IctsWorkforceSeeder` holds the agreed setup and applies it to any Workforce database.

| Part | What it sets |
|---|---|
| Organisation | IS, Infrastructure, DTSP, Client Support, Cyber Security, Assets and Admin Team under ICTS. "Information Systems" is renamed to IS Team |
| Staff | Team and supervisor for the 33 linked officers, found by work email because employee numbers differ between systems |
| Modules | Directory for MoFT and ICTS. Workflow for ICTS only |
| Staff groups | `MoFT-AllStaff` for MoFT and `ICTSU-GrpIT` for ICTS, approved for the directory |
| Application access | `GrpSIGWorkforce-MOFT` for MoFT, monitor only |
| Roles | Advisor (attendance only) for David Air and Lewis Harold Herbertson when they have an Officer login. Workflow Publishing Administrator, and the rule that a second person publishes |
| Annual Leave | The Director office, the four approval teams and version 3's steps, saved as a draft |

**Run it.** Preview first; it lists every change and saves nothing.

| Where | Preview | Apply |
|---|---|---|
| UAT server | `./uat.sh seed IctsWorkforceSeeder preview` | `./uat.sh seed IctsWorkforceSeeder` |
| Local Docker | `docker exec -e SEED_PREVIEW=1 sig-digital-trust-attendance-api-1 php artisan db:seed --class='Database\Seeders\IctsWorkforceSeeder' --force` | The same without `-e SEED_PREVIEW=1` |

**What it never does**

- Create staff records or logins. Missing people are listed; HR adds them with real numbers, then it is run again.
- Overwrite a different choice made on screen, reopen an ended team membership, or restore a withdrawn directory approval. It reports these.
- Publish the workflow. Someone with the Workflow Publishing Administrator role tries it and publishes it.
- Link staff to Entra. HR confirms each link in the employee directory.

**Before running it on UAT:** MoFT HR agrees to reading MoFT staff details, and MoFT confirms who approves the Director's leave. When the setup changes on screen, change the seeder too. Checks: `IctsWorkforceSeederTest.php`.

### Correcting a returned request

**Built locally 26 December 2026.** When an approver returns Annual Leave, the applicant uses **Correct and send again** in My leave to change the dates, the application form and the reason. The kind of leave cannot change; cancel and apply again for that.

- Working days, overlaps and the balance are checked again. The resume date must follow the new last day. Dates linked to an Outlook absence must still touch it.
- The request starts again at the first step, on the same workflow version.
- The earlier answers are kept in `leave_request_versions`, one row for each return, with the form encrypted. Approvers see **Corrected** with the old and new values. Form answers show only to the applicant and the current approver.
- The audit entry has the old and new dates and the names of changed form fields, never the answers.

### Different routes for different staff

**Built locally 26 December 2026 with a simpler rule than the one below.** ICTS now has teams under the division, so the question of who skips what is settled by position, not by who supervises whom:

| Applicant | Route |
|---|---|
| Staff in the teams | Management Team recommends, Director Team approves, Corporate Team checks and completes |
| Deputy Directors and the Head of Corporate Services | Director Team approves, Corporate Team checks and completes |
| Director | Corporate Team approves |

- Each step has a setting, **Who starts after this step**, naming an office or team. Its members' own requests skip that step and every step before it. It is one workflow for the division, not one for each unit.
- For ICTS, the first step names the new team **ICTS Deputies and Heads** and the second names the office **Director**. When someone takes or leaves such a post, change the team or office, not the workflow.
- If skipping leaves no approval, the last step approves for that request, with approve, return and reject. The leave form names that person. A published workflow must still have an approval step for everyone else.
- Nobody decides their own request. **Try it** shows the steps for any person before publishing.
- Team leaders who are not deputies, such as those of Client Support and Assets, take all three steps.
- **MoFT still has to confirm** that Jacinta or Costello, who work under the Director, may approve the Director's leave. Do not use this on UAT before then.

The earlier decision and the supervisor-based rule are kept below for the record.

**Decided 26 December 2026: keep version 2 as the normal process for now.** Everyone's Annual Leave goes to the Management Team, the Director Team and then the Corporate Team, including staff who report straight to the Director. The rule below is recorded for later and is not built.

#### Comments from ICTS, 26 December 2026

> Could we make a rule that if the person is applying does not have any of his/her supervisor in the group then that group can be skipped for approval and directly goes to the group where at least has their supervisor. If they don't have any supervisor in the groups then and only then, they should be approved by the people in the last stage (stage 3).

| Question | Answer |
|---|---|
| Who should approve Steve's leave: the Permanent Secretary or someone else? | "Corporate Team likely Jacinta or Costello or Someone in the HR in Ministry of Finance." |
| Is it right that only the applicant's own supervisor recommends, rather than either deputy? | "Yes, i put team of deputies in case one is [on] leave." |

#### The requested rule

The three teams stay. A request starts at the first team that contains the applicant's supervisor and skips the teams before it. If no team contains the supervisor, it goes only to the last team, which approves it.

| Applicant | Supervisor | Route under the rule |
|---|---|---|
| John, Gideon | Barry | Management Team, Director Team, Corporate Team |
| Costello, Jacinta, Barry, Cornell, Charlie | Steve | Director Team, Corporate Team |
| Steve | Nobody in the teams | Corporate Team approves |

The applicant's own supervisor recommends. The other deputy acts when the supervisor is away.

**To settle before building**

1. **Missing supervisors.** Someone with no supervisor recorded must not be treated like Steve, or their leave would skip both approvals. Proposed: hold the request for review until HR records a supervisor or confirms that the person has none in the teams.
2. **The last step cannot approve today.** "Check and complete" is not an approval, and every route needs one. The rule needs the Corporate Team's step to count as the approval in this case only, with the leave form naming that person.
3. **Who in the last team approves the Director.** Jacinta and Costello both report to Steve. Confirm with MoFT whether they may approve the Director's leave, or whether an HR officer in the Ministry of Finance and Treasury should.
4. **When the other deputy may act.** At present either deputy can act at any time. Decide whether the other one waits for a recorded absence (Stand-ins) or a number of days.

#### Earlier option

This needs less new work, but replaces the Management and Director teams with named people. The requested rule above is preferred. Each request would follow the person's supervisor:

| Step | Who | Action |
|---|---|---|
| 1 | Person's supervisor | Recommend |
| 2 | Director (office) | Approve |
| 3 | ICTS Corporate Team | Check and complete |

The engine already skips step 1 when the supervisor is also the Director. A trial with rolled-back data gave these routes:

| Applicant | Route |
|---|---|
| John, Gideon | Barry, then Steve, then the Corporate Team |
| Costello | Steve, then Jacinta |
| Jacinta | Steve, then Costello |
| Barry, Cornell, Charlie | Steve, then the Corporate Team |
| Steve | Nobody for steps 1 and 2. A separate rule is needed. |

- **Needed first:** record supervisors for John (Barry), Costello, Cornell and Charlie (Steve). Entra already shows a manager for all but Costello.
- **The Director step must name the office, not the Director Team.** The skip works only when a step names one person. Charlie would act through Stand-ins.
- **The Director's own leave:** earlier proposal, replaced by the comments above, "If the applicant holds this office, send the step to another named office", such as the Permanent Secretary. That person needs an employee record and login. MoFT must confirm who it is.

### Approval by another ministry

**Proposed 26 December 2026. No live workflow uses this.** A step can go to an office or team that belongs to any ministry, so annual leave can need approval from the Ministry of Public Service (MPS). An automated test runs this route:

| Step | Who | Action |
|---|---|---|
| 1 | ICTS Management Team | Recommend |
| 2 | ICTS Director Team | Approve |
| 3 | Public Service Leave Team | Approve |
| 4 | ICTS Corporate Team | Check and complete |

**Setting it up**

1. Give each MPS officer an active employee record and login under the Ministry of Public Service. If application access is monitored for MPS, put them in the MPS access group, not the group of the ministry they approve for.
2. In Workflows, create the team under the Ministry of Public Service and add the officers with a reference.
3. Make a new version of the ministry's leave workflow, add the step and publish it. Requests in progress keep their version.

**What the test confirms**

- MPS officers see a request only while it waits for them. They cannot open the ministry's other leave, balances or workflows.
- They cannot decide early, and the ministry cannot complete the leave without them.
- If they return a request, every step is taken again after the applicant resubmits.
- The Workflow module can be off for MPS. It must be on for the applicant's unit.
- An HR step reaches only HR officers who cover the applicant's unit. Use an office or team for MPS.

**Gaps to close before real use**

| Gap | Today | Needed |
|---|---|---|
| Conditions | A step can depend only on the leave type | Conditions such as length of leave or grade, if MPS wants only some requests |
| Shared step | Each ministry's workflow needs the step added | One whole-of-government step or template, if many ministries need it |
| History | A request leaves the approver's list once decided | A read-only list of the requests each approver decided |
| Leave form | The PDF names the last approver and the officer who completed it. With this route that is the MPS officer, not the Director | Agree which approvers the form must show |

**Decision for MPS:** which leave needs its approval (all, long leave only or senior staff only), and who approves with an alternate. The answer decides whether conditions are needed.

### Leave rollout beyond local Docker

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
5. **MoFT:** confirm who the Director reports to and who approves the Director's leave. ICTS suggests the Corporate Team (Jacinta or Costello) or an HR officer in the Ministry of Finance and Treasury. See [Different routes for different staff](#different-routes-for-different-staff).
6. **MPS:** confirm which leave needs its approval and who approves. See [Approval by another ministry](#approval-by-another-ministry).

## Phase 5C — Application access and Entra identity governance

**Monitoring built locally 26 December 2026. Enforcement is not built.** Start with SIG Workforce in the Ministry of Finance and Treasury (MoFT). ICTS can begin this pilot while MoFT confirms the Phase 5B Holiday Passage rules. The group exists and has synced. The current local sign-in and leave workflow remain in place.

### First action for ICTS

The AD administrator creates the security group **`GrpSIGWorkforce`** in an AD organisational unit that syncs to Entra. Agree the named pilot roster with HR, including ICTS pilot officers, the administrator and the HR Manager. Add each approved Microsoft user account directly. Include the people needed to exercise manager, Director and Corporate Services steps. Keep synthetic local test accounts outside the Entra roster.

After sync, verify the group in the approved SIG tenant, compare its direct members with the roster and record its Entra group Object ID and owner. The administrator enters the group ID for the ministry in **Administration → Application access**. Workforce should read member Object IDs from Entra automatically. No individual Object ID entry is needed for the Director or other staff.

**28 December 2026.** A read-only Entra lookup confirmed the current display name `GrpSIGWorkforce-MOFT` for the same Object ID. The membership figures below are from 26 December.

**Checked 26 December 2026.** `GrpSIGWorkforce`, Object ID `c2ca1fdb-2bd9-4b52-9501-555bf45fda07`, is a security group synced from AD with 31 direct user members and no nested groups. None is disabled or a guest. Entra holds no employee number for any of them, so HR must confirm each link. One member is outside the ICTS directory group, and HR should confirm that this is intended.

### Monitoring as built

**Administration → Application access** is for the Administrator role only. HR reviewers do not have a limited view yet.

- **Ministries:** a list of access groups, each with its ministry, mode and member count. Groups are added, changed and removed with an approval reference. Removing one changes nothing in Entra.
- **Settings for each group:** Off or Monitor only, how often it is read and how old the member list may be. The emergency administrator is set once. **Test connection** reads the group and saves nothing. The server refuses any enforcing mode.
- **Reading the group:** the scheduler reads each group's direct members at its own interval, 15 minutes by default. A fault with one ministry's group does not affect another. Nested groups are counted and ignored. A failed, partial or suddenly empty answer keeps the last complete list and shows a warning.
- **Comparison:** each member's employee link, login, supervisor and unit, the ministry's active accounts that would be refused, and people removed from the group. Someone is ready when they are enabled in Entra, linked to an active employee of that ministry and have an active login. A member whose employee record belongs to another ministry is flagged.
- **Sign-ins:** each successful sign-in by someone whose ministry is monitored, or who belongs to no ministry, is recorded as allowed, would be refused, waiting for HR to link, or could not be checked, with the reason. Records are kept for 90 days. A fault in monitoring never stops a sign-in.
- **Password sign-ins** are judged by the linked employee's Entra membership. Microsoft sign-in is not set up in local Docker, so the "valid Microsoft identity" part of Enforced mode has not been observed.
- Names and emails in the member list are stored encrypted. Changes to settings and membership are audited.
- The UAT server does not run the scheduler, so `access:sync` must be added to its timer before use there.
- Checks: `ApplicationAccessTest.php`, and `scripts/attendance/application-access-selftest.php` on the real database.

**MoFT on 26 December 2026:** 6 of 31 members ready and 25 without an employee link. Three of the six have no supervisor. Eight active accounts would be refused, because none is linked to an Entra person. They include `ctuitupu`, `jbutafa` and `admin-publish`, which are used for leave or for publishing workflows. Accounts of other ministries are not checked.

### Adding a ministry

1. Under **Administration → Modules**, switch on the Directory module for the ministry.
2. Under **Organisation**, link the ministry's staff group to it and approve it for the directory. This group says who works there.
3. The AD administrator creates the ministry's access group and adds the approved users directly. This group says who may use Workforce. Do not use the same group for both.
4. Under **Administration → Application access → Add a ministry**, choose the ministry, enter the group's Object ID, test the connection and save.
5. HR matches each person in the Employee Directory. Review the sign-ins before any decision to enforce.

### Responsibilities across SIG systems

**Decided 26 December 2026: one access group per ministry.** Workforce serves many ministries, so each one has its own access group tied to it. This replaces the earlier plan of one group for the whole application.

| Organisation | Access group | State |
|---|---|---|
| Ministry of Finance and Treasury | `GrpSIGWorkforce-MOFT` | Monitor only |
| Each further ministry | Its own group, for example `GrpSIGWorkforce-Health` | Added when that ministry starts |
| Whole of government | One group for people who cover every ministry | Optional, not created |

- A person needs the group of the ministry in their employee record. Another ministry's group is not enough.
- The whole-of-government group is enough for any ministry.
- A group serves one ministry, and a ministry has one group. Groups are tied to ministries, not to divisions.
- An access group never places or moves anyone. The organisation groups and HR do that.
- Each ministry is monitored, and later enforced, separately. A ministry that has not started is not checked.
- The emergency administrator is one setting for the whole application.

A separate SIG Workflow application would use its own access groups. The Workflow module inside Workforce continues to use Workforce permissions and module settings.

| Question | Source of authority |
|---|---|
| Who is eligible to sign in to this application? | The ministry's access group, synced from AD to Entra, checked against the authenticated tenant and user Object ID |
| Which ministry or agency and division does the employee belong to? | Approved group mappings and reviewed placements in [Organisation](https://localhost:9443/attendance/organisation) |
| Who is the manager? | The AD Manager attribute synced to Entra, followed by the existing Workforce supervisor confirmation process |
| Which employee and login belong to this person? | HR-verified employee matching and a separately verified sign-in association |
| What can the person see or change? | Workforce role, organisational scope and enabled modules |
| Who can act on a particular request? | The saved approval route, confirmed supervisor, current office or team appointments and valid stand-ins |

For example, Gideon's membership in `GrpSIGWorkforce-MOFT` makes him eligible to use Workforce. `ICTSU-GrpIT` places him in ICTS. His confirmed manager is Barry. Adding the application group must never place its entire membership under one division or grant HR, administrator or approval authority. Keep the **Ministry or agency** and **Division** filters. Entra Company and Department do not determine placement.

### Implementation sequence

1. **Configure access.** Add **Administration → Application Access** for central administrators. Show the application, tenant, authentication method, group name and Object ID, membership mode, enforcement mode, sync interval, last successful sync and latest error. Provide **Test connection**, **Sync now** and **Save**. Validate the group against the tenant and audit configuration changes. Keep secrets out of the screen.
2. **Reconcile read-only.** Start with direct user members and a proposed 15-minute refresh. Compare the complete group snapshot with active accounts, employee links and approved placements. Keep the last complete result on failure. A partial or failed read cannot establish removals. Test nested membership separately before allowing it.
3. **Review exceptions.** Show counts and filters for active accounts, pending onboarding, conflicts, disabled users, removed members, missing employee links, missing placement, missing supervisors and privileged accounts. Limit HR reviewers to their existing scope. Send unplaced identities to central review.
4. **Complete onboarding.** Reuse [Employee Directory](https://localhost:9443/attendance/employee-directory) to review existing employees before creating records. Require HR verification for each link. Treat names, email and employee numbers as matching hints. A directory link alone does not enable Microsoft sign-in. Keep account provisioning and privileged role grants separate.
5. **Run Monitor only.** Compare actual sign-ins with the proposed access decision. Investigate unexpected denials, existing accounts outside the group and privileged users before switching modes. Record the outcome and reason without storing tokens or passwords.
6. **Test revocation and recovery.** Verify removal, disabled accounts, expired membership data, session invalidation and emergency administrator access. Agree a maximum snapshot age and revocation target with ICTS before enforcement.
7. **Enforce for the pilot.** Obtain ICTS and HR sign-off on the roster and exceptions. Enable enforcement, repeat the sign-in tests and retain an audited way to return to Monitor only. Review the results before expanding membership.

### Access modes and sign-in decisions

| Mode | Behaviour |
|---|---|
| Disabled | Existing sign-in rules continue. The application group has no effect. |
| Monitor only | Existing sign-in rules continue. Record who would be allowed, denied, pending onboarding or unverifiable. |
| Enforced | Require a valid SIG Microsoft identity, enabled account, verified group membership, approved employee association and active Workforce login. Apply existing roles, scope and modules after these checks. |

In Enforced mode, deny access to non-members and disabled users. Show an onboarding message without staff data to eligible members awaiting verification. If membership cannot be verified within the agreed freshness limit, deny new access and require revalidation of existing sessions. Keep a protected, audited emergency local administrator available independently of Entra. Disable ordinary local test logins before production enforcement and test recovery before changing modes.

When a confirmed removal or disablement is detected, revoke application access and invalidate sessions. Preserve employee records, attendance, leave balances, approval history and audit evidence. Flag open tasks for authorised review where the assigned person can no longer act. A transfer between divisions triggers placement review. A manager change goes to **Supervisors to confirm**.

### Pilot acceptance and expansion

- [ ] An approved ICTS officer can sign in with Microsoft and sees only the expected modules and records.
- [ ] A non-member cannot enter under enforcement. A member without a verified link receives the onboarding message.
- [ ] Adding a member grants no elevated role. HR and administrator permissions match the approved assignments.
- [ ] A confirmed removal or disabled account blocks the next sign-in and ends an existing session within the agreed target. Historical records remain available to authorised staff.
- [ ] An incomplete sync triggers a warning without mass revocation (done in monitoring). Stale data, emergency access and rollback are tested under enforcement.
- [ ] Gideon's and Jacinta's Annual Leave routes still resolve correctly. An unavailable reviewer triggers review without automatic approval.

Expand in stages from the ICTS pilot to MoFT HR, Finance and Payroll, then the remaining MoFT divisions, the Ministry of Public Service and other ministries and agencies. Repeat the roster and scope checks for each cohort in the shared Workforce deployment. The local SIG Applications launcher uses each application's configured access groups to list eligible systems while each application continues to enforce its own access rules.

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

### Local email checks before UAT

Open [Administration → Email delivery](https://localhost:9443/attendance/email-delivery) as a system administrator. **Preview sample email** renders a fictional request. Local Compose defaults to `ATTENDANCE_MAIL_DRIVER=preview`. New bell notifications produce encrypted previews without contacting Microsoft. Existing bell entries are not replayed. Unread notifications grouped together keep the first email. History follows the bell retention policy, which removes read notifications after 90 days.

1. Submit an Annual Leave request and check the intended reviewer, dates, working days and step in **View email**. Check each decision through completion and confirm the applicant receives the outcome. The email links use `ATTENDANCE_PORTAL_URL`, which defaults to `https://localhost:9443/attendance` locally. The signed-in account still needs access to the request.
2. For a separately authorised mailbox test, set `ATTENDANCE_MAIL_TEST_TO` to one nominated mailbox in the private local environment. Set `ATTENDANCE_MAIL_SENDER` to the approved sender, supply the dedicated Graph mail credentials privately and set `ATTENDANCE_MAIL_DRIVER=graph`. Recreate attendance-api and reporting-scheduler with scripts/compose.sh. Local Graph sends require a valid test address. All notification emails go there, including notifications for accounts with no email. Use synthetic data for these tests.
3. Check the actual destination and status in delivery history. Pending means awaiting processing, failed means the attempt did not complete successfully, and sent means Graph accepted the message. Verify arrival in the test inbox separately. The Open request button requires an authorised Workforce session. Return to preview mode and recreate the same services when finished.

This setting covers notification email only. Calendar integration and user account permissions are separate. No UAT configuration changes are required for local testing.
