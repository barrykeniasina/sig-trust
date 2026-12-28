# Web clock-in with photo, and where staff clock in from

**Design · 24 December 2026 · phase A agreed and built in SIG TAMS 1.1.25**

| Part | Status | Outcome |
|---|---|---|
| Web clock-in and clock-out with a photo | **Agreed, built in 1.1.25** | Desk staff clock in and out in SIG TAMS (My attendance) with a photo matched to their HR-confirmed photo. |
| On site or remote | **Agreed, built in 1.1.25.** Remote allowed | Every web clock-in is marked **on site** or **remote** from the network it comes from. |
| Windows sign-in clock-in, tightened | Proposed | The second method counts only sign-ins from SIG networks and, later, SIG computers. |
| Teams work location | Checked (section 6) | A hint shown to supervisors, never the deciding evidence. |

## 1. The idea

SIG TAMS is hosted only on the MoF network. Officers reach it at the office or, for some, through the VPN. So SIG TAMS itself can act as an on-site clock, like the kiosk:

- **Primary:** the officer signs in to the SIG TAMS web app (Microsoft sign-in) and clocks in or out, **with a photo taken at that moment**.
- **Secondary:** Windows sign-in on a work computer (already built: Entra sign-in logs).

The aim is to stop an officer clocking in for someone else, or from home as if at work, without tracking staff during the day.

## 2. What already exists

- **Web clock draft:** on branch `web-clock-draft`, commit `a324873`, built as 1.1.12 and never released.
  - Clock in and Clock out buttons on My attendance, from the office networks only (`ATTENDANCE_WEB_CLOCK_NETWORKS`). Clock-ins are recorded with source "web" and flagged "Clocked on the web".
  - A reminder to clock out before the schedule ends (`./uat.sh reminders`, by the bell and email).
  - Migration number 000024 is kept for it. It has no photo, and refuses anything outside the office networks.
- **Face check:**
  - The face service already matches kiosk and QR card clock-ins against the HR-confirmed photo.
  - A low match goes to **Card reviews**.
- **Camera capture in the browser:** used by My attendance for the officer's own photo (1.1.19).
- **Windows sign-in clock-in:**
  - It reads Entra sign-in logs (AuditLog.Read.All).
  - It is limited by `ENTRA_SIGNIN_NETWORKS`, which is `0.0.0.0/0`, any address, on UAT at present.

## 3. The evidence, strongest first

### 3.1 The network a clock-in comes from

The server is reachable only inside the SIG network, so every request comes from an internal address. The address tells us where the officer is:

| Address range | Meaning | Rule (decided: remote allowed) |
|---|---|---|
| MoF office networks (wired, office Wi-Fi) | On site | Recorded as **on site** |
| Provincial office networks | On site at that office | Recorded as **on site**, with that office as the site |
| VPN address pool | Remote | Recorded as **remote**: it counts, and is marked "Remote" in My attendance, reports and the Summary report |
| Any other address | Unknown | Refused, with the computer's address shown so IT can add the range |

- **Why this works:** it can't be faked from home. A VPN user always gets an address from the VPN pool.
- **What it needs:**
  - The address ranges from the network team (open: section 8).
  - Confirmation that the gateway sees each computer's own address, not a proxy's. The draft's "This computer's address" message checks this.
- **Until the ranges are known:** every web clock-in is recorded as **unknown network** and listed for supervisors. Nothing is refused.

### 3.2 A photo matched to the officer

- **The photo:** taken with the computer's camera at clock-in and clock-out, never at other times.
- **The match:** against the officer's HR-confirmed photo, by the face service the kiosk uses.
- **A random prompt** guards against holding up a photo of the officer: for example "turn your head to the left", checked across a few frames.
- **Outcomes:**
  - A good match records the clock-in.
  - A low match, no face, or a failed prompt records it **for review** in Card reviews, as the kiosk does. It is not refused, so a poor camera does not lose a day.
- **No HR-confirmed photo yet:** the clock-in goes to review, as a self-taken photo does today.
- **No camera:** the officer uses the kiosk or the QR card.

### 3.3 Only SIG computers (later)

- **The best control:** an Entra **Conditional Access** policy on the SIG TAMS app registration that requires a compliant or Entra-joined device. A personal laptop cannot sign in at all, VPN or not. Microsoft enforces it, not SIG TAMS code.
- **Decision:** **not yet** (decision 2). It needs Intune or Entra ID P1 and an administrator with Conditional Access rights.
- **Until then:** the Entra sign-in logs record the device (managed, compliant, join type). SIG TAMS can show "personal device" next to a web clock-in. A later phase can refuse such clock-ins once Conditional Access is in place.

### 3.4 Windows sign-in clock-in (secondary), tightened

- **Networks:** set `ENTRA_SIGNIN_NETWORKS` to SIG's public internet addresses (MoF and each provincial office, for example Buala's) instead of `0.0.0.0/0`. A Windows sign-in at home then does not count. This waits for the address list (decision 3).
- **Devices:** count only sign-ins from SIG-joined computers, using the sign-in log's device details.
- **Labelling:** reports show "Windows sign-in" as weaker evidence than a photo clock-in.

### 3.5 How the evidence ranks

| Evidence | Strength | Use |
|---|---|---|
| Kiosk or QR card with face check | Strong | Primary (unchanged) |
| Web clock-in on site, photo matched | Strong | **New primary for desk staff** |
| Web clock-in over VPN, photo matched | Medium | Counts, marked **Remote** |
| Windows sign-in from a SIG network | Medium | Secondary |
| Teams work location | Weak: a hint | Shown to supervisors, never decides (section 6) |

## 4. Rules

1. **Recorded with every web clock-in:** the time, the photo, the face score, the network type (on site, remote, unknown), the site, and the device details when known.
2. **Remote clock-ins count** (decision 1). They are visible as "Remote" to the officer, the supervisor and HR. They can be linked to approved remote work or official duty (A2.3) later.
3. **No double clock-ins:** the duplicate window applies across kiosk, card, web and Windows sign-in.
4. **Review, not refusal:** a doubtful photo goes to review, and only an unknown network is refused (once the ranges are known).
5. **The reminder to clock out** from the draft stays.

## 5. Privacy

- **Tell staff** in the officer guide what is recorded at each clock-in: the photo, the network type, the device.
- **Photo keeping:** photos are kept for a set period (proposed: 90 days, or until a review is closed), then deleted. The face score and decision stay.
- **No location tracking:** no GPS or browser location, and nothing recorded between clock-in and clock-out.
- **Who sees it:** the officer, their supervisor, HR and auditors, as for kiosk photos today.

## 6. Teams work location: what Microsoft offers (checked 24 December 2026)

- **What it is:** Teams and Outlook show a **work location** for each person: office (optionally a building), remote, or time off.
- **How it gets set:**
  - **Manually** by the user.
  - **From a work plan**, the user's usual weekly pattern.
  - **Automatically**, when the computer joins office Wi-Fi or connects to office peripherals such as a docking station.
- **What automatic detection needs:**
  - An administrator turns it on with a Teams PowerShell policy (`New-CsTeamsWorkLocationDetectionPolicy`). It is off by default.
  - **Microsoft Places** must be set up with the buildings and the office Wi-Fi network names and access points (SSID and BSSID).
  - **Users consent for Wi-Fi:** they opt in by default, or the admin makes it on by default and users can opt out.
  - Its general release has moved several times in 2026, so it may not be available in every tenant yet.
- **Reading it from SIG TAMS:**
  - Microsoft Graph's presence has a `workLocation` property (type, source: manual, scheduled or automatic, and place) in v1.0.
  - An application with `Presence.Read.All` can read other users' presence. Microsoft's examples show `workLocation` only for a user's own presence, so whether SIG TAMS can read it for others must be tested in SIG's tenant.
  - Precedence is **manual over automatic over scheduled**: a user can set "In the office" by hand, and that wins.
- **Conclusion:**
  - **Not proof:** Teams work location can say "this person's laptop joined the office Wi-Fi" or "this person said they were in the office". It can't prove where someone is, and a manual setting overrides automatic detection.
  - **A useful hint:** it can sit beside a clock-in for supervisors, especially a remote one: "Teams: in the office (automatic)".
  - **Better Microsoft evidence:** the **Entra sign-in logs** SIG TAMS already reads (IP address, approximate city from it, device). Microsoft records them, and the user cannot set them.
- **To use it (optional, later):**
  1. Grant the sign-in app `Presence.Read.All`.
  2. Test reading `workLocation` for another user in SIG's tenant.
  3. If SIG wants automatic detection, set up Places and the detection policy.

## 7. Phases

| Phase | Contents | Needs |
|---|---|---|
| **A** | Web clock-in and clock-out with a photo and face check (from the draft); **on site, remote or unknown** recorded from the network; review queue; reminders; Remote shown in reports | Nothing new. Network ranges are optional: until they come, clock-ins show as "unknown network" |
| **B** | Network ranges filled in; unknown networks refused; `ENTRA_SIGNIN_NETWORKS` limited to SIG's public addresses | Address lists from the network team (decision 3) |
| **C** | Device check: "personal device" flag, then Conditional Access | Decision 2, licensing |
| **D** (optional) | Teams work location shown beside clock-ins | `Presence.Read.All`, a tenant test; Places for automatic detection |

## 7a. As built (1.1.25)

- **My attendance:** a "Clock in / Clock out" panel.
  - It shows where the computer counts as (on site, remote, network not known).
  - Clocking in opens the camera: photo 1 facing the camera, then photo 2 with the head turned to the side shown. From 1.1.32 the officer chooses **Take photo** once: the page shows the direction, counts down 4 seconds and takes photo 2 by itself.
- **API:**
  - `GET /attendance/api/v1/me/clock` gives the state, the network type and a one-time head-turn prompt.
  - `POST /attendance/api/v1/me/clock` takes the type, both photos and the prompt id.
- **Stored with kiosk card clock-ins** (`card_clock_ins`, channel `web`, no terminal), so Card reviews, reject and reopen work the same. Also stored: network type, prompt, prompt result, the turned photo and when the photos were deleted.
- **Head turn:**
  - The face service returns the five face landmarks.
  - The turn is the nose tip's offset from the middle of the eyes, in eye distances. Photo 2 must reach 0.25 to the asked side, move 0.2 from photo 1, and be the same person (similarity 0.25 or more).
  - These limits can be tuned from what Card reviews show.
- **Settings in `uat.env`:**
  - `ATTENDANCE_WEB_CLOCK`, `_ONSITE_NETWORKS`, `_REMOTE_NETWORKS`, `_SITE_ID`, `_PROMPT`, `_PHOTO_DAYS`.
  - `ATTENDANCE_CLOCKOUT_REMINDER_MINUTES`.
- **Jobs:** `./uat.sh reminders`, every 5 minutes (`./uat.sh reminders-schedule`), sends the clock-out reminders and deletes photos older than 90 days.
- **Tests:** `scripts/attendance/web-clock-selftest.php`.

## 8. Decisions

| # | Question | Decision |
|---|---|---|
| 1 | Web clock-ins over the VPN | **Allow, marked Remote** (24 December 2026) |
| 2 | Conditional Access (SIG computers only) for SIG TAMS | **Not yet** (24 December 2026) |
| 3 | Office, VPN and provincial address ranges; SIG public addresses | **Not yet available** (24 December 2026) |
| 4 | Teams work location | **Checked**: a hint only, optional phase D (24 December 2026) |
| 5 | Phase A as described (photo, face check, network type, review) | **Agreed** (24 December 2026), built in 1.1.25 |
| 6 | Photo keeping period | **90 days** (24 December 2026) |
| 7 | Random head-turn prompt at web clock-in | **Yes** (24 December 2026) |

## Sources

- [Microsoft Graph presence resource (workLocation)](https://learn.microsoft.com/en-us/graph/api/resources/presence?view=graph-rest-1.0)
- [Get presence (Presence.Read.All)](https://learn.microsoft.com/en-us/graph/api/presence-get?view=graph-rest-1.0)
- [presence: setAutomaticLocation](https://learn.microsoft.com/en-us/graph/api/presence-setautomaticlocation?view=graph-rest-1.0)
- [New-CsTeamsWorkLocationDetectionPolicy](https://learn.microsoft.com/en-us/powershell/module/microsoftteams/new-csteamsworklocationdetectionpolicy?view=teams-ps)
- [Microsoft Places: enable work plans (SSID and BSSID set-up)](https://learn.microsoft.com/en-us/microsoft-365/places/configuring-places/enable-work-plans)
- [Microsoft Q&A: automatic work location using BSSID (release dates)](https://learn.microsoft.com/en-us/answers/questions/5879375/automatic-update-of-work-location-on-ms-teams-usin)
