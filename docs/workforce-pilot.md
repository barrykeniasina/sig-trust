# SIG Workforce pilot implementation

## Phase 6A navigation in local Docker

Use [the navigation map](../sig-workforce-phase-6.md#a2-move-and-split-destinations) to find the new menu paths. The public URL prefix remains `/attendance`. On mobile, open the menu and expand a group. Escape closes the menu.

| Task | Menu |
|---|---|
| Review assigned leave | Tasks & Approvals → Leave Approvals |
| Maintain leave records | Workforce Management → Leave Management → Balances, Leave & duty records or Leave types |
| Review reporting relationships | My Team → Reporting Lines |
| Edit the structure or link a reporting group | Workforce Management → Organisation |
| Reconcile employee links | Workforce Management → Employee Directory |
| Configure teams and routes | Administration → Approval Workflows |
| Review sign-in monitoring or email previews | Administration → Application Access or Email Delivery |

Use **View as** to inspect a role without editing records. Check direct links with actual pilot accounts before UAT.

## Branding

Run `scripts/build-sigtime-branding.sh` to regenerate web, report and tablet images from `branding/workforce/sigworkforce.png`. Rebuild the web, API and kiosk packages after regenerating. The browser uses content hashes for the logo and favicon. The tablet retains package ID `sb.gov.sig.kiosk`. Use the existing signing key and verify an upgrade on an enrolled device.

The old names remain in historical guidance, hostnames, cache prefixes, filenames and Outlook category matching for existing leave events. The wallet retains SIG Identity branding. See the [officer guide](officer-guide/README.md).

## Local ICTS demonstration

Set `WORKFORCE_REPORTING_DEMO=true` in the local `.env`. Run `scripts/compose.sh up -d --build attendance-api attendance-web reporting-scheduler`. The local administrator can then open [Organisation → Reporting lines](https://localhost:9443/attendance/organisation?view=reporting-lines). A first snapshot should appear within a minute. **Refresh preview** also generates it immediately.

Search for **Hana Demo** and press Enter to trace the path through Eli and Bea to Ari. Select Eli and **Focus on team**, then **Show full chart**. **Expand all** and **Fit to screen** show the whole connected branch. Drag empty space to pan. Use **List** for an indented view. **Needs review** contains one missing title and five disconnected people. All 16 people are fictional. No employee records are created.

## Test one group without enabling sync

Use the local development container and a private file named `.local/workforce-entra.env` with permissions 600. Enter these four values as plain text, one per line. Use the client secret value, not the secret ID. Keep the file out of source control.

```dotenv
ENTRA_TENANT_ID=
ENTRA_CLIENT_ID=
ENTRA_CLIENT_SECRET=
WORKFORCE_ICTS_GROUP_IDS=
```

Run `scripts/compose.sh exec -T attendance-api php artisan workforce:check-group < .local/workforce-entra.env`. This diagnostic uses process-local credentials and token caching. It reads nested group members and manager relationships, prints counts only and leaves the web snapshot, operational group links and sign-in settings unchanged.

With no Director configured, a group member reporting outside ICTS starts a candidate branch. Someone without a manager who has direct reports also starts a branch and carries a warning. People without a manager or reports and people in broken or circular chains appear in review. The chart never infers the Director from a title. Confirming a Director ID is optional and restricts the connected chart to that person's tree.

## Local live chart

After the diagnostic succeeds, keep the private file in place. In the project `.env`, set `WORKFORCE_REPORTING_LOCAL_FILE=true`, `WORKFORCE_REPORTING_DEMO=false`, and `WORKFORCE_REPORTING_ENABLED=true`. Then switch the Directory module on for the unit under **Administration → Modules** and give roles the Reporting lines or Employee directory permission. The Administrator role has both.

The local `scripts/compose.sh` wrapper reads the four private settings as literal values and maps the credentials to reporting-only variables. It does not enable operational Entra sign-in or employee sync. Recreate both services with `scripts/compose.sh up -d --build attendance-api reporting-scheduler`. Use `scripts/compose.sh exec -T attendance-api php artisan workforce:refresh` to initialise a new scope. After rotating credentials recreate both services again. Use `config --quiet` for Compose validation to avoid displaying secrets.

## Directory pilot configuration

Both modes default off. Demo mode takes precedence in local development and is unavailable in UAT. Before enabling real data, confirm the roster and reference date, pilot owner, group IDs, reviewer accounts, directory correction contacts, Graph permissions and retention policy with ICTS.

| Setting | Purpose |
| --- | --- |
| `WORKFORCE_REPORTING_DEMO` | Local synthetic mode for local accounts with the built-in administrator role |
| `WORKFORCE_REPORTING_ENABLED` | Explicitly enable live reads after turning demo mode off |
| `WORKFORCE_ICTS_GROUP_IDS` | Comma-separated approved Entra group object IDs, including nested members |
| `WORKFORCE_ICTS_DIRECTOR_ID` | Optional confirmed Director's Entra user object ID |
| `ENTRA_TENANT_ID` | Existing tenant GUID for the Graph client |
| `WORKFORCE_REFRESH_MINUTES` | Refresh interval, default 30 minutes |

Keep operational group links and `ENTRA_SYNC_GROUP_ID` unchanged. The preview uses the existing Graph credentials. It never calls employee sync. A malformed scope, missing explicitly configured Director, conflicting account status, incomplete page or failed batch stops publication. Other disconnected staff appear in the unresolved set. The result omits external manager IDs.

The authenticated API serves `GET /attendance/api/v1/org/reporting-lines` and permits three manual requests per minute per account with the update permission at `POST /attendance/api/v1/org/reporting-lines/refresh`. Search runs in the browser. The encrypted snapshot in the shared database cache expires 24 hours after success. A temporary failure preserves the previous chart. A denied group read clears it. A changed scope suppresses it. Each view and completed refresh writes summary counts to the audit log.

Local Compose runs the scheduler. On UAT, `./uat.sh reminders` runs it every 5 minutes from version 1.1.26, when `WORKFORCE_REPORTING_ENABLED=true`. The command checks the interval and uses a shared lock. Recreate the API and scheduler after configuration changes. To disable, set both flags false and recreate the services.

Run `vendor/bin/phpunit` in `apps/attendance-api` with PHP 8.4 and development dependencies. Before rollout, reconcile the live roster, verify directory corrections after synchronisation and check existing supervisor assignments and leave decisions. Manual supervisor differences still require HR review outside the chart.
