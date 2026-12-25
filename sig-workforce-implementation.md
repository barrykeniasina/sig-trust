# SIG Workforce implementation plan

**25 December 2026 · SIG ICT Services pilot · Phase 4 in progress · Phase 5 proposed**

SIG Workforce runs in the local Docker environment. The portal reads groups linked in Organisation through a dedicated Microsoft Graph connection. ICTSU-GrpIT is linked to SIG ICT Services Division under Finance and Treasury. It has no AMIS runtime dependency. UAT remains separate.

## Delivery roadmap

| Phase | Status | Outcome |
|---|---|---|
| 1. Branding | Implemented locally | Workforce name, supplied logo and blue theme. Paired device upgrade testing is outstanding. |
| 2. Entra integration | Live locally | Read nested ICTS group membership and manager IDs. No operational sync or account provisioning. |
| 3. Reporting lines | Live locally | Search, chart, accessible list, team focus, data exceptions and scheduled refresh. |
| 4. Employee directory and reconciliation | In progress | Search scoped staff, review eligible matches and record or reverse individual HR-approved directory links. |
| 5. [Workflow management and cross-group approvals](#phase-5--workflow-management-and-cross-group-approvals) | Proposed next | Design and test annual leave and conditional Holiday Passage routing across ICTS and MoFT. |
| 6. My Team and leave rollout | Planned | Validate team scope, publish approved routes and show assigned work on the team dashboard. |
| 7. Executive reporting | Planned | Aggregated workforce measures with scoped access. |
| 8. UAT | Planned | Release package, migration checks, acceptance evidence and rollback. |

The first live check on 25 December found 71 enabled members, two candidate branches, five people in those branches and 66 unresolved. These are historical observations. Use the latest successful refresh in the portal for current counts.

## Phase 4 — Employee Directory

Open [People → Employee Directory](https://localhost:9443/attendance/employee-directory) as the designated local administrator. Search by name, title, email, employee number or manager. Select a person to see their Entra profile, manager, direct reports and Workforce reconciliation. Select a manager or report to navigate to their profile.

### Read-only comparison

- List every active group member, including people outside the connected chart. Review disabled Entra identities separately. Disabled membership alone does not establish an employment change.
- Show the Entra employee number and the Workforce employee ID separately. Search terms, email addresses, titles, employee numbers and display names never establish an identity link.
- Compare existing employee and login records independently using Entra object IDs for the same tenant. Legacy records store only object IDs. When the operational tenant cannot be confirmed, flag any matching ID as unverified and withhold local record details.
- **Unlinked** means there is no verified Entra link. A Workforce record or local login may already exist. Never create a second record based on this label.
- Flag conflicting account links and supervisor differences. Compare supervisors only when both employee identities are verified. Preserve manual decisions and refer disagreements to HR.
- The initial local database had no employee or login records carrying an Entra object ID. Reconcile against an approved roster before proposing links.

### Access, data and refresh

The authenticated read endpoint is `GET /attendance/api/v1/org/employee-directory`. Live access requires both the built-in administrator role and explicit inclusion in the reporting admin allowlist. Chart-only reviewers cannot read the directory. Log the actor, unit, time and summary count. Keep search terms and personal fields out of logs.

The directory shares the encrypted reporting snapshot. Its additional fields include work email and Entra employee number for active members and a minimal disabled-member list. The chart API excludes these fields. **Reload directory** rechecks the snapshot and local links. **Reporting lines → Refresh from Entra** requests a new directory read. Scheduled reads run every 30 minutes by default. Show the last success and any failed attempt. A denied group read clears the cached view. A temporary failure keeps the last successful snapshot within its 24-hour lifetime.

### Local verification on 25 December 2026

At 14:04 Solomon Islands time, the refreshed pilot had 71 unique active members and no disabled members. The chart placed 15 people in two branches and 56 in review. The directory found 57 people without a manager and three without a job title. A person with direct reports and no manager can head a candidate branch and still need review.

All 71 members lacked verified employee and login links in this local database. Zero detected conflicts is inconclusive while records are unlinked. No new accounts were created.

- The API suite passed 19 tests with 117 assertions, including cross-tenant isolation and simulated supervisor conflicts.
- Chromium verified desktop and mobile search, filters, profile navigation, the chart link and access denial for an officer account.
- The before-and-after check found no changes to employee placement, supervisor assignments, roles, grants or pending leave records. The chart response excluded private directory metadata.

### Administrator-controlled matching and linking

1. Open **People → Employee Directory**, select an active unlinked person and choose **Review matches**. Only designated reporting administrators with the built-in administrator role can review or save links.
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

1. Open [Employee Directory](https://localhost:9443/attendance/employee-directory) with the designated reporting administrator account. The ICTS pilot uses the SIG ICT Services division in the Workforce tree as the default for its active members.
2. The pilot retains its separate HR-reviewed individual placements and supervisor previews. They have no effect on linked reporting groups. Removing a placement restores the ICTS default.
3. The directory and reporting chart share two filters, **Ministry or agency** and **Division**. Reporting and reconciliation do not request Entra Company or Department. Older company rules are ignored.

The API stores tenant-specific decisions in `directory_reviews` and audits changes. It checks role and allowlist, membership, active targets, snapshot freshness, review revision and cycles. Approval references are attestations. No Graph write, employee import, login permission, operational supervisor or leave routing change follows from a preview decision.

**Fisheries onboarding remains pending.** Confirm the approved AD group and organisation node with HR. Keep any future employee reconciliation separate from reporting-group membership.

### Phase 4C — Reporting by synced AD group

The preferred source for the organisational chart is an explicit link between a synced Entra group and a Workforce organisation node. AD administrators maintain group membership. The local portal reads the synced group through Microsoft Graph. No OU traversal or individual object ID entry is required.

1. As a designated reporting administrator, open [Organisation structure](https://localhost:9443/attendance/organisation). Choose an active ministry, agency, division or unit.
2. In **Reporting groups**, search by the start of the group name or paste its Entra group object ID. Check the returned name and ID before choosing **Link group**. This enables scheduled membership reads. Use the separate operational sync controls only when employee changes are intended.
3. Open [Reporting lines](https://localhost:9443/attendance/organisation?view=reporting-lines). The designated administrator sees all active linked groups by default. With no active links the chart is empty. There is no environment-based fallback. Choose **Refresh from Entra** or wait for the scheduled refresh. **View reporting lines** beside an individual link opens that group alone. Choose **View all reporting groups** to return.
4. Choose **Ministry or agency**, then **Division**. Both use the paths of linked groups in the Workforce tree, including links on descendant units. A person in several groups appears once in each applicable view. Managers outside a selection are marked as filtered. Maintain group membership and manager relationships in AD, allow the changes to sync to Entra, then refresh the portal. The linked chart is read-only.
5. Use **Unlink** on the original node to remove a reporting link before moving it. The next request rejects a snapshot whose link set or paths changed. Inactive branches are excluded. Unlinking leaves the group in AD and Entra intact.

Each tenant group has one target. A node can have many groups. Nested membership is included. The chart deduplicates enabled users by Entra object ID and preserves every source link. The most specific node on one branch takes precedence. Unrelated branches leave placement unresolved and appear in **Needs review**. Placement comes from linked nodes alone.

Only designated directory administrators can access the combined linked snapshot. The browser filters that authorised snapshot. Group selection does not confer access or restrict an administrator to one group. The ICTS Employee Directory, pilot reviewers, operational sync and leave routing remain separate. An unavailable linked group can interrupt the combined refresh. Verify access to all links and refresh after changes.

**ICTS link verified locally.** ICTSU-GrpIT was linked through Organisation to SIG ICT Services Division (SIG-ICTS). The live linked chart showed 71 active members, 15 connected and 56 unresolved. The linked chart and its filters use the saved group and organisation path. Use **Unlink** to remove it. Changing the environment file cannot restore a removed link.

**Directory boundary.** The migration reads the original WORKFORCE_ICTS_GROUP_IDS setting once to preserve approval of the existing ICTS group and division pair in directory_group_approvals. At runtime, the Employee Directory and pilot reviewers require both this approval and an active Organisation link. Linking other groups for reporting gives them no reconciliation access. Re-linking the approved group to the same division restores its eligibility. The scheduler reads the new link on its next run. Ministry-delegated chart access and national employee reconciliation remain pending.

### Remaining Phase 4 decisions

1. Confirm the roster, authoritative tenant and employee number mapping with HR. Review unlinked and conflicting records without assuming the 71 identities need new accounts.
2. Reconcile missing ICTS employee records with HR before any import. Decide separately whether to enable login provisioning or automatic matching after validation.
3. Agree separate access rules before exposing photos, attendance histories or leave balances. No Phase 4 directory action changes employees, logins, roles, reporting assignments or leave approvals.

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

### Original ICTS pilot reference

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
