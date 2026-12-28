# Outlook availability for Entra-linked staff

**Implemented locally · 27 December 2026 · UAT rollout pending**

## The rule

When calendar reads are enabled, Workforce reads availability for active staff with a unique link to their own Microsoft account in the configured tenant. Membership in `GrpSIGWorkforce` is independent of calendar eligibility. Application access continues to monitor sign-in eligibility. Organisational groups continue to support staff sync and placement.

Use Microsoft Object IDs from the employee record, linked active account and confirmed directory links for this tenant. Resolve matching IDs once. Exclude missing or conflicting identities, IDs shared across staff, inactive or removed staff, records on hold and Microsoft identities attached to a disabled Workforce account. Never infer identity from names or addresses.

Recheck eligibility before a read and before displaying cached availability, report history, shared titles or reconciliation notices. Losing the link or becoming inactive stops subsequent reads and hides Outlook information on refresh. **Disable calendar reads** remains the global stop. Leaving an application access group alone has no effect.

## What stays the same

- **Read:** event times, all day or not, busy or out of office, SIG categories, and the dates of scheduled automatic replies.
- **Not read:** notes, locations, who is invited and automatic reply text. Private events show only as **Busy**. A title is read only when the officer adds the category `SIG Share Activity`.
- **Who sees it:** the officer, their supervisor or stand-in, the HR officers for their unit, and the Administrator.
- Outlook is only a hint. It does not approve leave, change a balance or change attendance hours. Nothing in the calendar is changed.

## Administration

Open **[Kiosks & Accounts](https://localhost:9443/attendance/admin) → Outlook calendars** as Administrator. Search by name, employee number or exclusion reason. The roster is visible even with reads off. Eligible means the local identity checks passed. Last success and read warnings show actual mailbox results. Staff deleted from Workforce do not appear.

The reader evaluates saved Workforce records. It does not query Entra for account status every time a page loads. Changes in Microsoft 365 take effect when reflected in Workforce or when Graph denies a read. A failed calendar read cannot establish eligibility. The approved-leave writer remains a separate setting.

## UAT checks

1. Follow the [UAT rollout instructions](../deploy/uat/SIG-TRUST-UAT.md#outlook-calendars). The existing switch survives upgrades. Review the expanded audience while reads are disabled.
2. Verify the previous roster against the new list, including the 18 ICTS officers previously outside the application group. Their eligibility depends on their individual links. No group changes are required for Outlook.
3. Confirm Microsoft 365 mailbox scope, then check a successful read, a denied mailbox, privacy, unlinking and the global stop. Compare elapsed time for a full run with the chosen interval. The command reports staff checked and elapsed seconds.

## Local verification

On 27 December 2026 the local roster contained 33 eligible staff and 52 excluded, including 49 active staff without a link. Calendar reads remained off. The API tests and synthetic calendar and reconciliation checks used no live mailbox data. UAT totals and actual mailbox permissions remain to be verified.
