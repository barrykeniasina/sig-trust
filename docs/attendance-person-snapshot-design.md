# Step 2 design: one person's attendance snapshot

**Status: approved with the suggested answers and built in 1.1.13.** Date: 21 December 2026.

## Purpose

The Summary report shows who may need a conversation. This page supports that conversation: one person's
attendance for a month, quarter or year, on one screen, with a PDF. Officers see the same page about themselves.

## Who sees what

| Role | Sees |
|---|---|
| Officer | Only their own page, under My attendance |
| Supervisor | Their own team |
| HR officer, ministry administrator | Their organisation |
| Administrator | Everyone |

- Other people's pages need the existing "Attendance performance" permission. No new permission is needed.
- Everyone sees their own bands, with the same figures and wording that HR sees.
- Opening or downloading another person's page is recorded in the audit log.

## How it opens

- Summary report: click a name on the watch list ("Show days" stays).
- People page: an "Attendance" button on the person's row.
- My attendance: a new "My summary" tab for the officer.

## The page

```
Ben Absent · ICTS-BABSENT · SIG ICT Services Division          [Quarter v] [Q4 2026 v]  [PDF]
Overall: CONCERN   attendance 50%; 5 unexplained absent days
--------------------------------------------------------------------------------------------
Attendance 50% CONCERN | Unexplained 5 CONCERN | Late 12% WATCH | Hours 91% WATCH | No clock-out 8% WATCH
  down 20 from Q3      |   up 4 from Q3        |  18 min avg    |                 |
--------------------------------------------------------------------------------------------
Calendar     Mon  Tue  Wed  Thu  Fri
  5 Oct       P    P    L    P    P        P present    L late          A unexplained absence
 12 Oct       P    A    P    P    V        E explained  V leave, duty   H holiday   . not due
--------------------------------------------------------------------------------------------
Month by month: attendance rate and late rate, last 12 months
Usual first IN 08:06 · Usual last OUT 16:04 · Recorded by: kiosk card 40, computer sign-in 12
Leave taken by type · Accepted absence reasons · Open corrections
```

1. **Overall band and the plain reasons**, as on the watch list.
2. **Five measures** with band and change from the period before. Definitions are the same as in the Summary report.
3. **Calendar:** one square for each day. Each has a letter as well as a colour, so it works in black and white
   and for colour-blind readers. Clicking a day shows its clock-ins, flags and any reason.
4. **Month by month** for the last 12 months, starting from the month the person was added.
5. **Usual times and how days were recorded.** Usual last OUT uses only real clock-outs, not computer sign-ins or
   the official clock-out.
6. **Leave and reasons:** days of leave by type, accepted absence reasons, and requests still waiting.

The officer's own page also has "Explain this day" and "Request a correction" on a day in the calendar. These
use the forms that already exist.

## Fairness and privacy

- No single score, and no ranking against colleagues.
- Fewer than 10 days: "not enough days" instead of a band.
- Medical details and uploaded documents are not shown on this page or in the PDF. Reasons appear by category only.
- The PDF has the definitions and the line "A prompt for a conversation, not a decision".

## How it would be built

- Two new routes: `/people/{id}/performance` and `/me/performance`, each with a PDF. The first checks the
  permission and that the person is in the user's scope.
- The figures come from the Summary report's service, so the two can never disagree.
- No new tables and no new scheduled jobs.
- Tests: figures equal the Summary report for the same person and period; an officer cannot open someone else's
  page; a supervisor cannot open someone outside their team; the PDF has no medical details.

## Decisions

| # | Question | Decision |
|---|---|---|
| 1 | Do officers see their own bands, or only the figures? | Bands too, so nothing about them is hidden |
| 2 | Can HR write notes about a conversation on this page? | Not now. Notes need their own rules on who reads them and for how long |
| 3 | Which period opens first? | The current quarter, as in the Summary report |
| 4 | A day whose only clock-in was rejected at the photo check counts as attended today. Should it? | No. Count it as unexplained until corrected, here and in the Summary report |

## Not in this step

Band settings page, Bradford Factor and Monday/Friday patterns (step 3), monthly sign-off sheet (step 4), web clock.
