# SIG Identity: wallet rename and lock-down

**Implementation plan · 23 December 2026 · wallet baseline SIG Trust Wallet 0.22.1-sig.5**

| Phase | Status | Outcome |
|---|---|---|
| 1. Rename and lock-down | **Agreed, to build** | A wallet named **SIG Identity** that works only with SIG: it holds only the SIG staff credential and shares it only with SIG verifiers. |
| 2. Identity use | Proposed, not agreed | The credential can be trusted as staff identity: it can be revoked, it expires, and it carries an HR-confirmed photo. |

The wallet is for **SIG staff only**, for two uses: clocking in and out, and showing who you are.

## Starting point

The phone wallet is **SIG Trust Wallet**: Inji Wallet v0.22.1 from MOSIP, with SIG branding applied when it is built.

- **Build:**
  - `scripts/build-wallet-apk.sh` builds it.
  - `scripts/wallet/apply-sig-branding.py` applies the SIG changes to a copy of `upstream/inji-wallet`; the pinned upstream checkout is never changed.
  - The output is `dist/SIG-Trust-Wallet-<version>[-<env>].apk`.
- **App name and ID:** `SIG Trust Wallet` (with ` UAT` for the UAT build). The ID is `sb.gov.sig.trustwallet.<env>`.
- **Settings server:** the SIG issuer host. It serves the wallet's settings and its issuer and verifier lists from `deploy/wallet-config/`. Both lists are empty today.
- **Getting a credential:** the "Add card" screen always offers *Scan QR code*. Credentials are only issued through credential offer QR codes.
- **Sharing:**
  - Requests from the SIG attendance verifier (`SIG_VERIFY_DID`) are shared in one tap, with no prompts. The kiosk's request decides which fields are sent.
  - Requests from any other verifier still go through the normal Inji consent screens.
- **The credential:** officers hold one **Office Digital ID**, an SD-JWT credential issued by Inji Certify.
- **Signing key:** a development key in `.local/wallet-signing/`.
- **UAT build:** none yet. The UAT guide (section 7) lists it as to be built once the domain was final. That domain is now `sigtams-uat.sig.gov.sb`, with the issuer and verify services on the same domain.

Officers don't need the wallet to clock in. They can also use the kiosk, the QR code from *My attendance*, or Windows sign-in.

## Discussion summary

### The name

"SIG Identity" is a clear, plain name. Its one risk is that "Identity" can be read as **national or legal identity**, which sits close to the civil registration work in this repository. The app makes clear that it is a **staff** credential:

- **App name:** **SIG Identity**, with "For Solomon Islands Government staff" on the splash and About screens.
- **Name family:** SIG TAMS (attendance), SIG Identity (the wallet), and SIG Digital Trust (the issuer behind both).

Renaming is cheapest now. No UAT wallet has been built or issued. A new app ID later would make it a different app: phones could not upgrade, and every credential would have to be issued again.

### "Strictly SIG"

Inji is a general-purpose wallet. For SIG-only use it is restricted on purpose:

| Area | Inji default | SIG Identity |
|---|---|---|
| Issuers | List from the settings server | SIG issuer only, fixed in the app. Credential offers from any other issuer are refused |
| Sharing | Any OpenID4VP or Bluetooth verifier | SIG verifiers only. Requests from anyone else are refused, not just prompted |
| Cloud backup | Google Drive / iCloud | **Off.** Credentials stay on the phone. A lost phone means re-issue, not restore |
| Bluetooth (face-to-face) sharing | On | Off |
| Usage data | Upstream settings | Off. Nothing is sent outside SIG |
| Credential types | Many | One: the SIG staff credential |

### One credential, two uses

There is one staff credential, with selective disclosure (SD-JWT). Each use receives only what it needs:

- **Clock in and out (kiosk):**
  - The kiosk gets the employee number and employment status only.
  - The kiosk camera compares the officer's face with the photo on record. That stops one officer clocking in with a colleague's phone.
- **Identity:**
  - Building security, another ministry or a service counter sees the photo, name, ministry, position and employee number.
  - They check them offline with the SIG verifier.

The credential is bound to a key kept in the phone's secure hardware. Copying it to another phone does not work, and the face check covers someone handing their phone over.

### What identity use adds

Attendance is safe without these, because SIG TAMS checks employment at every clock-in. Someone checking a card offline cannot do that, so identity use needs them (phase 2):

1. **Revocation.** Today a credential cannot be revoked; the UAT guide's *Limits* lists this. A departed officer would still show a valid card. A status list that verifiers check shows leaving, suspension or a lost phone as revoked.
2. **Expiry and re-issue.** The credential has a validity period, and is re-issued on transfer, promotion or a change of name.
3. **HR-confirmed photo.** Photos officers took themselves (from SIG TAMS 1.1.19) go on the identity credential only after HR confirms them.
4. **Lost phone.** HR revokes the credential and re-issues it to the new phone, and officers are told how to report a lost phone.

### Getting it onto phones

- **Production:**
  - Install through **Microsoft Intune**, as a private app in managed Google Play; SIG already has Microsoft 365. This gives updates and remote removal.
  - Do not ask staff to install sideloaded APKs.
- **UAT:** an APK, installed by hand on test phones.
- **Signing key:**
  - Production needs its own key, kept safely with a backup. A lost key means no more updates.
  - The development key is for development and UAT only.
- **iPhone (agreed 23 December 2026):** no iPhone app for now.
  - iPhone users clock in with the kiosk, their printed QR card from My attendance, or Windows sign-in. None of these needs the wallet.
  - iPhones cannot install apps from a website. An iPhone app later needs an Apple Developer account in SIG's name (with a D-U-N-S number), a Mac with Xcode, and iOS branding.
  - Later routes, if wanted: TestFlight for a pilot; an unlisted App Store app, or a custom app through Apple Business Manager, for production.

## Phase 1: rename and lock-down (agreed)

All changes are made in `scripts/wallet/apply-sig-branding.py` and the build script, as today. Upstream Inji code is not edited.

### 1.1 Rename

| Item | From | To |
|---|---|---|
| App name | SIG Trust Wallet (UAT) | **SIG Identity** (UAT build: **SIG Identity UAT**) |
| App ID | `sb.gov.sig.trustwallet.<env>` | `sb.gov.sig.identity.<env>` |
| APK file | `SIG-Trust-Wallet-<version>-<env>.apk` | `SIG-Identity-<version>-<env>.apk` |
| Version | 0.22.1-sig.5 | 0.22.1-sig.6 |
| Text shown in the app | "Inji" / "SIG Trust Wallet" | "SIG Identity". The splash and About screens add "For Solomon Islands Government staff" |
| Logo, icon, splash | SIG Trust | The SIG Identity logo (`branding/sig-identity.png`). `scripts/wallet/make-wallet-icons.py` makes the launcher icons (standard, round and adaptive), store icon, splash and in-app logos in `deploy/branding/wallet/`. The home header shows the logo as a 48 dp square |

**References elsewhere** to "SIG Trust Wallet" are updated to "SIG Identity". These include the SIG TAMS *Administration* page text, the UAT guide, the officer guide and `docs/identity-and-onboarding.md`. The signing key alias and file locations stay the same, so the development key can still sign the new app.

**Existing installs:** the old development wallet (`sb.gov.sig.trustwallet.dev`) and the new app are separate apps. Test phones remove the old one and get a credential issued again into SIG Identity.

### 1.2 Lock-down

1. **SIG issuer only.**
   - The wallet accepts a credential offer only when its issuer is the SIG issuer, set at build time from `SIG_ISSUER_URL`.
   - Any other offer is refused with a clear message: "SIG Identity only accepts credentials from the Solomon Islands Government".
2. **SIG verifiers only.**
   - Any OpenID4VP request from a verifier that is not on the SIG list is refused before any card or field is shown. The list is set at build time: `SIG_VERIFY_DID`, plus any other SIG verifiers named.
   - Requests from the SIG attendance verifier stay one-tap, as today.
   - Other SIG verifiers, such as an identity check, keep the consent screen, so the officer sees what is shared.
3. **Cloud backup off.** The backup and restore screens and settings are removed or hidden.
4. **Bluetooth sharing off.** The face-to-face share and receive screens are removed or hidden.
5. **Usage data off.** Any telemetry or analytics upstream sends is disabled. The settings server already points at SIG, not MOSIP's servers.
6. **One credential type.** Only the SIG Employee Credential can be added: the wallet checks the card's configuration ID (and its SD-JWT type when the ID is not reported) before the card is stored, and refuses any other card with "SIG Identity only holds the SIG Employee Credential". The SIG settings server keeps serving SIG-only issuer and verifier lists.
7. **Unlock.** The app requires the phone's PIN, pattern or fingerprint to open. This is Inji's own app lock, kept on.

Each lock is enforced in the app's code, not only by what the settings server serves. A tampered or impersonated settings server cannot widen it.

### 1.3 Checks before release

- **Build:** the APK builds, installs next to other apps, and shows "SIG Identity" on the home screen and in the app.
- **SIG issuer:** a credential offer QR from the SIG issuer adds the SIG Employee Credential, issued by "SIG Identity Issuer", with the officer's photo on the card.
- **Other issuers:** an offer from another issuer is refused, with the message.
- **SIG kiosk:** clock-in and clock-out still work in one tap.
- **Other verifiers:** an OpenID4VP request from a non-SIG verifier is refused, and nothing is shown or sent.
- **Removed features:** no backup, restore or Bluetooth screens can be reached, and no outbound calls are made to hosts outside SIG.
- **App lock:** the app asks for the phone's PIN or fingerprint on opening.

These checks are run on a real Android phone against the UAT server.

### 1.4 Deliverables

- The updated branding script and build script.
- The first UAT wallet, built for the UAT server:
  ```bash
  WALLET_ENV=uat SIG_ISSUER_URL=https://<issuer host> SIG_VERIFY_DID=did:web:<verify host>:v1:verify scripts/build-wallet-apk.sh
  ```
  The output is `dist/SIG-Identity-0.22.1-sig.6-uat.apk` and its checksum.
- Updated UAT guide (section 7) and officer guide text.

### 1.5 Added on 23 December 2026

Requested after the first build, and part of phase 1:

1. **Names without the environment.** On the UAT server the wallet shows the issuer as **SIG Identity Issuer** and the card as **SIG Employee Credential** (they were "SIG Trust Issuer (UAT)" and "SIG Employee Credential (UAT)"). Development keeps "(Development)". Cards already in a wallet keep the old names until they are issued again.
2. **The officer's photo on the card.** SIG TAMS adds the photo on the officer's record to the credential (the `face` claim), which SIG Identity shows on the card:
   - Only a confirmed photo: taken or approved by HR. A photo the officer took of themselves is used once HR confirms it.
   - Cropped to the head and face (3:4 portrait, as the wallet's photo box, no shoulders), using the face position from the face service, and made small: 240 x 320 JPEG, about 10-20 KB.
   - No photo when no face is found or the face service cannot be reached: the card shows the wallet's plain profile icon, and the credential is still issued.
   - Selectively disclosed: kiosks never ask for it (it is not one of the fields an admin can choose to share).
   - Certify's access token carries the claims, so a card with a photo makes a token of about 30 KB. The gateway (nginx `large_client_header_buffers`) and Certify (`server.max-http-request-header-size`) allow 64 KB headers; with the defaults (8 KB) the wallet's download would be refused.
3. **Only this one card.** See 1.2 item 6.

Items 1 and 2 are server changes: they reach the UAT server with the next SIG TAMS update.

### Not in phase 1

- Changes to the verifier, apart from text that names the wallet.
- Intune distribution, a production signing key and the iPhone app.

## Phase 2: identity use (proposed, not agreed)

1. **Revocation:**
   - Add a status list to issued credentials.
   - The SIG verifier and the kiosk check it.
   - SIG TAMS revokes on leaving, suspension or a lost phone.
   - First confirm that Inji Certify 0.14 supports this.
2. **Expiry and re-issue:** set a validity period (for example 1–2 years), with re-issue on transfer, promotion or a change of name.
3. **Identity fields:** agree the fields shown for identity checks, for example photo, name, ministry, position and employee number. Use only HR-confirmed photos.
4. **Lost-phone process:** how officers report a lost phone, and how HR revokes and re-issues.
5. **Production distribution:** Intune-managed Google Play, a production signing key, and optionally iPhone.

## Decisions

| # | Decision | Status |
|---|---|---|
| 1 | Name "SIG Identity", with "For Solomon Islands Government staff" | Agreed (phase 1) |
| 2 | New app ID `sb.gov.sig.identity.<env>` | Agreed (phase 1) |
| 3 | SIG issuer and SIG verifiers only. Cloud backup, Bluetooth sharing and telemetry off | Agreed (phase 1) |
| 4 | UAT wallet as an APK. Intune for production | Agreed for UAT; production in phase 2 |
| 5 | Revocation before identity use goes live | Proposed (phase 2) |
| 6 | Identity fields, and HR-confirmed photos only | Proposed (phase 2) |
| 7 | Credential display name: "SIG Employee Credential", issuer "SIG Identity Issuer" | Agreed (23 December 2026) |
| 8 | Officer's confirmed photo on the card, cropped to the face | Agreed (23 December 2026) |
| 9 | The wallet accepts only the SIG Employee Credential | Agreed (23 December 2026) |
| 10 | No iPhone app for now: iPhone users use the kiosk, printed QR card or Windows sign-in | Agreed (23 December 2026) |
