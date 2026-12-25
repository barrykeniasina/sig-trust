# SIG Workforce implementation plan

**25 December 2026 · Proposed first release · SIG ICT Services pilot**

Rename **SIG TAMS** to **SIG Workforce**, apply the supplied logo and give authorised SIG ICTS staff a graphical view of who reports to whom. The first release lets a reviewer find an officer, trace their reporting line to the Director, identify missing or incorrect relationships and verify corrections made in the directory.

Implementation belongs in `~/Projects/opencrvs-core-develop/sig-digital-trust`. This plan is held in the AMIS repository for cross-system planning. No AMIS runtime dependency is required.

## 1. Decisions and boundaries

| Area | First release |
|---|---|
| Product | SIG Workforce. Keep Time & Attendance and Leave as recognisable modules. |
| Scope | SIG ICT Services Division (SIG-ICTS) under MOFT. Include the Director, deputies, administrative staff, managers, officers and all other approved ICTS staff, regardless of job title or existing TAMS login. |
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
2. See the Director and direct reports, the number of staff included, data exceptions and the last successful refresh. Expand a branch to see its officers.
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
- Confirm the Director’s object ID with ICTS. Use it as the expected top of the ICTS view. If their manager is outside the pilot, stop at the division boundary. Do not infer a Director from a title or make someone a direct report merely to complete the tree.
- Show a separate exception list for people who cannot reach the confirmed Director. Every enabled in-scope person must be accounted for once in the connected chart or unresolved list. A person may also carry a data-quality warning.
- Never infer reporting order from titles, group nesting, alphabetical order or application permissions. An acting officer may appear according to the directory relationship. Approval powers stay in the existing authorised workflow.

## 4. Implementation design

### Existing components to reuse

All paths in this section are relative to the digital trust repository.

| Component | Use |
|---|---|
| `apps/attendance-api/database/data/sig-organisation.md` | Already identifies SIG ICT Services Division under MOFT and calls for an approved internal chart. Confirm the pilot unit instead of inventing subordinate teams. |
| `apps/attendance-api/app/Services/Identity/EntraClient.php` | Reuse the group user reader and batched manager lookups. The client already selects names, titles, departments and enabled status. Verify the pilot app can read both members and managers. |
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

1. Add proposed configuration for feature enablement, approved ICTS group IDs, expected Director object ID and refresh interval. Default the feature off. An empty allowlist must stop the refresh and display a configuration message.
2. Read every page of nested group membership, deduplicate by identity and exclude disabled accounts from the active chart. Fetch manager IDs in batches. Use the least directory read permissions verified for this flow. No directory write permissions are required by the feature.
3. Keep a minimal snapshot with tenant, unit, person ID, display name, title, department, manager ID, issue flags and refresh time. Keep inactive or departed staff out of the current chart. Never interpret disappearance as confirmed termination.
4. Build a manager-to-reports index. Detect loops and disconnected branches before rendering. Do not return out-of-scope manager profiles. If available, compare with the existing Workforce supervisor for authorised reviewers and label differences without overwriting either source.
5. Publish atomically after all required reads succeed. On a failed page, denied permission, invalid response or incomplete batch, retain the previous snapshot, show its age and record the failure. Treat an unexpected empty result or missing Director as requiring review before replacing a populated chart.
6. Start with a proposed 30-minute scheduled refresh plus a rate-limited manual refresh. Prevent overlapping runs. Show last attempt and last success separately. Account for upstream AD-to-Entra sync delays.
7. Serve the latest snapshot through a proposed authenticated `GET /org/reporting-lines` and a separate authorised `POST /org/reporting-lines/refresh`. Follow the existing API base path. Resolve tenant and permitted unit on the server. Do not accept arbitrary group IDs from the browser.

### Exceptional cases

| Situation | Expected result |
|---|---|
| Officer belongs to multiple ICTS groups | One card. Membership in multiple groups creates no extra reporting lines. |
| Manager is missing | Show **Manager not set** after a confirmed missing relationship. A failed lookup must never be presented as a vacancy. |
| Manager is outside ICTS | Show **Reports outside ICTS** without disclosing an unauthorised profile. Treat the confirmed Director’s external line as an expected boundary. |
| Self-reference or circular chain | Flag affected officers, stop traversal and list any disconnected reports. Keep healthy branches usable. |
| Missing job title or conflicting department | Retain the officer and show the field requiring correction. |
| Director absent or several disconnected roots | Show the exception and preserve the last verified view. Never promote an officer automatically. |
| Manual Workforce supervisor differs from Entra | Clearly label the displayed relationship as the Entra manager. Refer the difference to HR before changing any workflow. |
| Group access revoked or pilot scope changed | Invalidate access to the old scope immediately. Serve cached data only while the viewer and snapshot remain authorised for the same scope. |

## 5. Permissions and administration

| Responsibility | Proposed pilot access |
|---|---|
| Director and authorised ICTS reviewers | View the ICTS tree and reporting exceptions. |
| Designated Workforce administrator | Configure pilot scope, refresh and inspect sync diagnostics. No editing of directory reporting lines from Workforce. |
| Entra or AD administrator | Correct membership, job title, department or manager in the authoritative directory. |
| HR or delegated authority owner | Validate disputed reporting lines and any future use for approvals. |
| Other staff, kiosk users and unrelated ministries | No access by default. A personal reporting-chain view can be considered later. |

Enforce permissions on every API request, including search, refresh and cached results. Audit chart access and refresh outcomes with actor, unit, time and summary counts. Exclude tokens, full directory payloads and search terms from logs. Agree retention and access rules with SIG ICTS before enabling the pilot.

## 6. Delivery and acceptance checklist

| Stage | Work | Exit evidence |
|---|---|---|
| 1. Baseline | Confirm the approved ICTS roster, group IDs, Director ID, designated reviewers, directory edit process and approved logo. Record current attendance and leave behaviour. | Named pilot owner and comparison roster with a reference date. |
| 2. Branding | Update source artwork, labels, generated assets and user guidance. Build web, PDF and kiosk outputs. | Visual review and upgrade smoke test. |
| 3. Directory reader | Implement scoped read-only preview, validation, caching, refresh and permissions. | Automated tests with nested groups, duplicate members, missing managers, cycles, external managers and failed batches. |
| 4. Chart | Add the interactive tree, search, team focus, reporting path and unresolved list. | Desktop, tablet and keyboard walkthrough using synthetic records. |
| 5. ICTS pilot | Compare the live chart to the approved roster. Validate corrections in the directory and refresh. | Director or nominated reviewer confirms the chart or records outstanding exceptions. |
| 6. Release | Publish the product branding and enable the chart only for approved ICTS reviewers. | Release record, support instructions and tested rollback. |

### Pilot demonstration

- [ ] Verify counts for all approved ICTS staff, including deputies and administrative officers. Reconcile any missing or unexpected identities.
- [ ] Select a known officer and trace the reporting chain to the Director. Check a direct report and a multi-level team.
- [ ] With an approved test identity, have the directory administrator change the manager at source. After sync, verify that the officer moves exactly once and disappears from the previous manager’s team.
- [ ] Verify an unauthorised user cannot fetch the chart or trigger a refresh through a direct request.
- [ ] Simulate a directory failure and verify the stale-data warning, last successful snapshot and audit entry.
- [ ] Compare employee records, supervisor assignments, role grants and pending annual-leave approvers before and after chart refresh. Expect zero chart-induced changes.
- [ ] Test existing local and Microsoft sign-in, attendance, leave, kiosk pairing and reports after rebranding.

### Rollback

Disable the chart flag and scheduled reader, restrict stored snapshots and restore the previous branding build if needed. Preserve existing application identifiers, staff records, history and kiosk enrolment. The pilot makes no directory writes to reverse.

## 7. Later decisions

After ICTS validates the reporting tree, assess position numbers, vacancies, acting appointments, effective dates, delegation limits and approval rules. Entra manager relationships alone cannot establish an approved post or the legal authority to approve a transaction. Before using the chart for annual leave, test self-approval prevention, conflicts, absent managers, HR escalation and the treatment of applications already in progress. Expand ministry by ministry after the ICTS pilot review.
