# QR card, face check and offline kiosk: design

Status: agreed 2026-12-10. Stages 1 to 3 are built; face matching (from stage 5) is built 2026-12-11; field testing and live-face detection are still to do.

## Goal

Officers without a phone, or without SIG Trust Wallet, can clock in with a **printed QR
card**. Because anyone holding the card (or a copy of it) could show it, a card clock-in
also takes a **photo** of the person, which the kiosk compares with their approved photo.
The kiosk becomes an **Android tablet app** (React Native, SQLite) that keeps working
when the network is down and sends its records once it is back online.

## Decisions

| Question | Decision |
| --- | --- |
| Face does not match | The clock-in is **recorded as "needs review"** with the photo taken, not refused. HR decides in Corrections. Lighting and cameras cause false mismatches; refusing would stop real staff from clocking in. |
| Who takes the reference photo | **Both**: the officer takes it when requesting an account; HR confirms it with the officer in person (or takes a new one) before a card is printed. A photo HR takes in person is approved at once. |
| Photo check for wallet clock-ins | Not needed: the wallet credential is bound to a key on the officer's phone. |
| Tablets | Not chosen yet. The model and Android version decide which face-matching model runs fast enough (stage 5). |

## Stage 1: reference photos (built)

- **Registration** requires a photo (camera, or a file when there is no camera) and
  consent: "I agree that SIG may keep this photo and use it to confirm my identity when I
  record attendance."
- **People & credentials**: account requests show the photo. After approval the photo is
  "To confirm"; HR compares it with the person and chooses **Confirm: this is them** or
  **Reject**, or takes a new photo. Employees from the HR registry or Entra ID have no
  photo until HR takes one.
- **Rules**: one approved photo per employee; nobody can take or confirm their own photo;
  officers cannot see or change photos; inactive employees cannot get a new one.
- **Storage** (`employee_photos.image`, `card_clock_ins.photo`, in SQL Server): every
  upload is decoded and re-encoded as a JPEG of at most 480 px, quality 80, which checks it
  is an image and drops metadata (a phone photo can carry its GPS position). Images are
  encrypted with AES-256-GCM under a key derived from `APP_KEY` and stored as base64 in
  `varchar` columns: about 1.33 x the JPEG (a face photo is roughly 30-50 KB, so 40-65 KB
  stored). **Rotating `APP_KEY` makes stored photos unreadable**. Rejected and replaced photos keep their row
  (who, when) but lose the image. Rejecting a registration deletes its photo. Photos are
  served only to HR and administrators, never cached.
- **Limits**: uploads up to 600 KB on the two photo paths only (gateway); everything else
  stays at 64 KB.

## Stage 2: the QR card (built)

- **Token in the QR**: a compact JWS signed with Ed25519 (`alg` EdDSA, `typ` sigcard),
  about 270 characters:
  `{"v":1,"cid":"<card number>","sub":"<employee number>","iat":…,"exp":…}`.
  No name or photo, so the QR stays easy to print and scan and a lost card reveals little.
  Ed25519 signatures are deterministic: reprinting gives the same QR.
- **Card key**: separate from the wallet issuer key. Created on the first card printed,
  kept in `card_signing_keys` with the private half encrypted with `APP_KEY`.
  `php artisan sig:card-key-rotate` retires it (private half destroyed); cards already
  printed keep verifying until they expire, unless cancelled, but cannot be reprinted.
- **Printing** (People & credentials → QR card): only for an active employee with an
  approved photo, never your own card. The card is ID-1 size (85.6 × 54 mm, like a bank
  card) with the SIG Trust logo, photo, name, employee number, department, card number,
  expiry and QR. It prints at real size in the corner of the page: print on card stock and
  cut along the border, or use a card printer. **Print** reprints the active card; **New**
  prints a new one and the old card is refused from then on; **Cancel** (with a reason)
  is for lost cards. Cards are valid for 730 days (`ATTENDANCE_CARD_VALIDITY_DAYS`).
- **Kiosk endpoints** (terminal token): `GET /attendance/api/v1/cards/trust` gives the
  public keys (JWK) and the refused cards (replaced, cancelled, or of an employee no longer
  active, until they expire) for offline checks; `POST /attendance/api/v1/cards/check`
  checks a scanned token online. Neither records attendance: that is stage 3.

## Stage 3: kiosk tablet app (built; face matching comes in stage 5)

**App** (`apps/kiosk-app`, Expo SDK 58 / React Native, package `sb.gov.sig.kiosk`; build
with `scripts/build-kiosk-apk.sh`, output `dist/SIG-Kiosk-<version>.apk`):

- **Setup**: Administration → Kiosk terminals → register a terminal, open "Set up the SIG
  Kiosk tablet app" and scan the code with the tablet (server address + terminal token).
  The token is kept in Android's secure storage. If the address is behind Cloudflare
  Access, enter an Access service token (see below).
- **Clocking in**: IN or OUT, then the officer shows the printed card to the front camera.
  The tablet checks the card itself (signature, dates, refused list), takes a photo after a
  3-second countdown, writes the clock-in to SQLite and shows "Clocked IN". It is sent at
  once when online, otherwise as soon as the network is back (every 15 seconds).
  **Use SIG Trust Wallet instead** shows the wallet QR as on the web kiosk (online only).
- **Hidden settings**: hold the title for 3 seconds: connection, last contact, clock
  difference, clock-ins waiting, card keys, Sync now, Unregister.
- Photos leave the tablet once the server has them; sent records are kept a week.
- Screen stays on. Lock the tablet to the app with Android **screen pinning** (or a
  device-owner kiosk mode when the tablets are managed).

**Server**:

- `POST /attendance/api/v1/card-clock-ins` (terminal token): batches of up to 10, each
  `{id, token, action, occurred_at, photo, face_result, face_score, offline}` plus the
  tablet's `sent_at`. The ID makes resending safe. The card is judged **at the time it was
  shown**: a clock-in recorded offline before a card was cancelled still counts.
  Results: `recorded`, `duplicate` (an event in the duplicate window covers it) or
  `refused` with a reason (forged or unknown card, cancelled/replaced, expired, inactive
  employee, missing or invalid photo, time more than a day ahead or 30 days old).
- Recorded clock-ins are attendance events with source `card`. Unless the face **matches**
  and the tablet's clock is within 5 minutes of the server's, the clock-in is marked
  **needs review**. The server's own face check decides (see "Face matching" below); the
  tablet's result is kept and only used when the face service cannot be reached.
- **Corrections → Card clock-ins: photo check** (supervisors for their department, HR for
  everyone): kiosk photo next to the approved photo. **Same person** keeps it; **Not
  them** stops it counting (the event stays in the database, excluded like a voided one).
  Days with an open check show the flag **Photo check** in reports; days with a rejected
  clock-in show the red **Photo check failed** and the struck-through time.
- **Reopen** (Show → Rejected, same people): for a "Not them" given in error. A reason is
  required. The clock-in counts again at once and goes back to waiting, and someone other
  than the person who rejected it must decide it (`SAME_REVIEWER` otherwise). Rejection,
  reopening and the new decision each stay in the audit trail (`card_clock.rejected`,
  `card_clock.reopened`, `card_clock.accepted`). If a manual entry was added meanwhile for
  the same clock-in, the reopen message says so: remove one so it is not counted twice.

**Cloudflare Access**: the tablet cannot do the Access email login. Either create an
Access **service token** (Zero Trust → Access → Service credentials) and add a
"Service Auth" policy for it to the trust-attendance application, then enter its client ID
and secret in the app; or point the tablets at an address that is not behind Access.

**Tests**: `python3 scripts/test-card-kiosk.py` (server: resends, duplicates, offline,
tablet clock, cancelled card, forged cards, reviews, reports);
`node --experimental-strip-types apps/kiosk-app/scripts/check-card.test.ts` (the
tablet's offline card check against cards from the server).

## Face matching (built 2026-12-11)

Models (OpenCV Zoo, open licences): **YuNet** 2023mar finds the face and 5 landmarks (MIT);
**SFace** 2021dec turns the aligned 112 x 112 face into a 128-number **face template**
(Apache-2.0). Two photos of the same person give templates with a cosine similarity of at
least **0.363** (OpenCV's recommended threshold); faces smaller than 48 px on the 640 px
canvas count as "no face" (too far away).

One pipeline, two places: `apps/kiosk-app/src/face-core.ts` (detection decoding,
alignment, comparison; no dependencies) is used unchanged by
- the **tablet** (`src/face.ts`): TFLite models via react-native-fast-tflite, bundled in the
  APK (about 39 MB); and
- the **face service** (`apps/face-service`, Node + ONNX Runtime): internal only, on a
  compose network with no internet access, telemetry off, no published port.

`scripts/fetch-face-models.sh` downloads the ONNX models (pinned SHA-256), converts them to
TFLite and checks that TFLite equals ONNX Runtime and ONNX Runtime equals OpenCV.
`scripts/test-face.sh` checks face-core.ts against OpenCV: on identical pixels the face
boxes and landmarks are equal and the templates have a cosine of 0.9999.

Flow:
- **Approved photo → template.** When HR takes or confirms a photo, the API asks the face
  service for its template and stores it encrypted (like the photo). People shows **No face
  found** when the photo has no usable face: retake it, facing the camera, close up.
  `php artisan sig:face-templates` (run on every API start) fills in missing templates.
- **Templates to the tablets.** The trust list (`/cards/trust`, every 10 minutes) carries
  the templates of employees with an active card, never the photos. Cancelling a card or an
  employee leaving removes the template from the next trust list.
- **At the kiosk.** After the photo the tablet compares the face with the card holder's
  template, offline too. Match: recorded. No face or no match: "try again" (up to 3 photos),
  then recorded anyway for review. No template on the tablet: recorded as `not_checked`.
- **On the server.** Each card clock-in's photo is checked again against the approved
  photo's template; `server_face_result` and `server_face_score` are stored next to the
  tablet's `face_result`/`face_score`, and the server's result decides the review (a
  tablet cannot skip the review by reporting "match"). Reviewers see both results.

Limits: no live-face (anti-spoofing) check yet, so a printed photo of the card holder could
match; the review of the kiosk photo remains the safeguard, and the next step is a
live-face model. The threshold should be confirmed with real staff, cameras and lighting
during the pilot.

## Stage 4: offline mode (largely in place)

Already working from stage 3: the tablet keeps the card keys and refused-card list
(refreshed every 10 minutes), checks cards and takes photos offline, queues clock-ins in
SQLite and sends them when back online; the server judges each card at the time it was
shown, ignores resends, and flags a tablet clock more than 5 minutes off.

Still to do:
- Face templates on the tablet: done (see "Face matching"); they come for all active card
  holders, not only the tablet's site, and are kept in the app's private storage.
- Wallet clock-ins offline (Bluetooth sharing, as Inji supports): later.

## Stage 5: field testing

- Face matching: built (YuNet + SFace). Still to do: a live-face (blink or head-turn)
  check, and confirming the match threshold with real staff, lighting and cameras.
- Pilot at one site; review the "needs review" rate and adjust.

## Privacy

Face photos and face templates are sensitive (biometric) personal data. Templates are
encrypted on the server, sent only to authenticated kiosks over TLS, and the face service
cannot reach the internet. Before the pilot, agree with
the SIG data protection owner: the consent wording, who may see photos (today: HR and
administrators), how long kiosk photos taken at clock-in are kept, and what happens to
photos when an employee leaves.
