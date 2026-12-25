#!/usr/bin/env python3
"""Turn a *copy* of Inji Wallet v0.22.1 into SIG Identity, the wallet for SIG staff.

Usage: apply-sig-branding.py <wallet-copy-dir> <branding-dir>
Never run against upstream/inji-wallet (the pinned checkout stays unmodified).
Plan: docs/sig-identity-implementation.md.
Changes: Android flavor `sig` (app name "SIG Identity", own application ID),
launcher icons, splash, in-app logos, orange/purple palette -> SIG blue/navy,
and "Inji" in English UI text. Upstream licence and notice files are kept, and About
still credits Inji Wallet and MOSIP.
Lock-down (strictly SIG): credentials only from the SIG issuer, sharing only with SIG
verifiers, no Bluetooth sharing or receiving, no QR login, no cloud backup, no editable
servers, no telemetry. Each lock is in the app's code, not only in the settings server.
Backend: the wallet settings server (MIMOTO_HOST, normally MOSIP's QA servers) is the
SIG issuer host, which serves /v1/mimoto/{allProperties,issuers,verifiers} itself
(deploy/wallet-config/). The "Add card" screen always offers "Scan QR code", because SIG
credentials are only issued through credential offer QR codes.
"""
import base64
import json
import os
import re
import shutil
import sys
from pathlib import Path

# WALLET_ENV=uat builds a separate app that can be installed next to the development one.
WALLET_ENV = os.environ.get('WALLET_ENV', 'dev')
BRAND = 'SIG Identity'  # in the app's text
APP_NAME = BRAND + ('' if WALLET_ENV == 'dev' else f' {WALLET_ENV.upper()}')  # under the icon
APP_ID = f'sb.gov.sig.identity.{WALLET_ENV}'
VERSION = '0.22.1-sig.6'
VERSION_CODE = 6
TAGLINE = 'For Solomon Islands Government staff'
# The one card the wallet accepts for now (docs/sig-identity-implementation.md).
CREDENTIAL_TYPE = os.environ.get('SIG_CREDENTIAL_CONFIG_ID') or f'SIGEmployeeCredential_sd_jwt_{WALLET_ENV}'
CREDENTIAL_VCT = os.environ.get('SIG_CREDENTIAL_VCT') or f'urn:sig:vct:employee-credential:{WALLET_ENV}:1'
PALETTE = {  # upstream colour -> SIG colour (case-insensitive)
    'FF5300': '016CCB', 'FB5103': '016CCB', 'EE8123': '016CCB',
    '5B03AD': '0055A3', '951F6F': '021638',
    'FFA85A': '8FBFEA', 'FDF1E6': 'E8F1FB',
}


def replace_once(path, old, new):
    text = path.read_text()
    if old not in text:
        raise SystemExit(f'{path}: expected text not found: {old[:60]!r}')
    path.write_text(text.replace(old, new, 1))


def embedded_svg(png: Path, width, height, box=None):
    data = base64.b64encode(png.read_bytes()).decode()
    x, y, w, h = box or (0, 0, width, height)
    return (f'<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" '
            f'width="{width}" height="{height}" viewBox="0 0 {width} {height}">'
            f'<image x="{x}" y="{y}" width="{w}" height="{h}" xlink:href="data:image/png;base64,{data}"/></svg>\n')


def png_size(path: Path):
    data = path.read_bytes()[:24]
    if data[:8] != b'\x89PNG\r\n\x1a\n':
        raise SystemExit(f'{path}: not a PNG')
    return int.from_bytes(data[16:20], 'big'), int.from_bytes(data[20:24], 'big')


def settings_host():
    """Public SIG issuer URL from the project .env (the wallet's settings server)."""
    if os.environ.get('SIG_ISSUER_URL'):
        return os.environ['SIG_ISSUER_URL'].rstrip('/')
    env = Path(__file__).resolve().parents[2] / '.env'
    for line in env.read_text().splitlines() if env.exists() else []:
        if line.startswith('SIG_ISSUER_URL='):
            return line.split('=', 1)[1].strip().rstrip('/')
    return 'https://trust-issuer.support-si.quest'


def sig_auto_share_verifiers():
    """OpenID4VP client_id(s) of the SIG attendance verifier, from the project .env."""
    if os.environ.get('SIG_VERIFY_DID'):
        return [os.environ['SIG_VERIFY_DID']]
    env = Path(__file__).resolve().parents[2] / '.env'
    for line in env.read_text().splitlines() if env.exists() else []:
        if line.startswith('SIG_VERIFY_DID='):
            value = line.split('=', 1)[1].strip()
            if value:
                return [value]
    raise SystemExit('SIG_VERIFY_DID missing from .env: the wallet would not know the kiosk verifier')


def sig_verifiers():
    """All SIG verifiers the wallet may share with: the attendance verifier, plus any in
    SIG_EXTRA_VERIFIERS (comma-separated client IDs, e.g. a staff identity check)."""
    extra = [v.strip() for v in os.environ.get('SIG_EXTRA_VERIFIERS', '').split(',') if v.strip()]
    return list(dict.fromkeys(sig_auto_share_verifiers() + extra))


def issuer_origin(url):
    m = re.match(r'^https://([A-Za-z0-9.-]+)(?::443)?(?:[/?#]|$)', url.strip())
    if not m:
        raise SystemExit(f'SIG_ISSUER_URL must be an https address on the default port: {url!r}')
    return 'https://' + m.group(1).lower()


SIG_AUTO_SHARE_TS = """// SIG Identity: one-tap attendance sharing (added by apply-sig-branding.py).
// Only requests from the SIG attendance verifier are shared automatically; every other
// verifier goes through the normal consent screens.
import {VCMetadata} from './VCMetadata';
import {VCShareFlowType} from './Utils';

const SIG_AUTO_SHARE_VERIFIERS: string[] = __VERIFIERS__;

export function isSigAutoShareVerifier(clientId?: string): boolean {
  if (!clientId) return false;
  const id = clientId.replace(/^decentralized_identifier:/, '');
  return SIG_AUTO_SHARE_VERIFIERS.includes(id);
}

function issuedAt(vc: any): number {
  const t = Number(vc?.vcMetadata?.timestamp);
  return Number.isFinite(t) ? t : 0;
}

// Returns the selection to share, or null when the request is not the SIG kiosk's or
// cannot be answered by a single card without asking the holder.
export function sigAutoShareSelection(context: any): {
  selectedVCs: Record<string, any[]>;
  selectedDisclosuresByVc: Record<string, string[]>;
} | null {
  if (context?.flowType !== VCShareFlowType.OPENID4VP) return null;
  const request = context.authenticationResponse;
  if (!isSigAutoShareVerifier(request?.client_id)) return null;
  const matching = Object.entries(context.vcsMatchingAuthRequest ?? {}).filter(
    ([, vcs]) => Array.isArray(vcs) && vcs.length > 0,
  ) as [string, any[]][];
  if (matching.length !== 1) return null;
  const [descriptorId, vcs] = matching[0];
  // One Office Digital ID per wallet; if an older copy is still held, use the newest.
  const vc = [...vcs].sort((a, b) => issuedAt(b) - issuedAt(a))[0];
  const descriptor = (request.presentation_definition?.input_descriptors ?? []).find(
    (d: any) => d.id === descriptorId,
  );
  const claims: string[] = [];
  (descriptor?.constraints?.fields ?? []).forEach((field: any) =>
    (field.path ?? []).forEach((path: string) => {
      const m = /^\\$\\.([A-Za-z0-9_]+)$/.exec(path);
      if (m && m[1] !== 'vct' && !claims.includes(m[1])) claims.push(m[1]);
    }),
  );
  if (!claims.includes('employee_id')) return null;
  const vcKey = VCMetadata.fromVcMetadataString(vc.vcMetadata).getVcKey();
  return {
    selectedVCs: {[descriptorId]: [vc]},
    selectedDisclosuresByVc: {[vcKey]: claims},
  };
}
"""


SIG_LOCK_TS = """// SIG Identity lock-down (added by apply-sig-branding.py): strictly SIG.
// Credentials only from the SIG issuer; sharing only with SIG verifiers. Set at build time,
// so a different or tampered settings server cannot widen it.
const SIG_ISSUER_ORIGIN: string = __ISSUER_ORIGIN__;
const SIG_VERIFIERS: string[] = __VERIFIERS__;

export const SIG_ISSUER_NOT_ALLOWED = 'SIG_ISSUER_NOT_ALLOWED';
export const SIG_VERIFIER_NOT_ALLOWED = 'SIG_VERIFIER_NOT_ALLOWED';

// "https://host" (lower case) for an https URL on the default port, otherwise ''.
// No user info ("https://sig@other"), no other port, no other scheme.
export function sigOriginOf(url?: string): string {
  const m = /^https:\\/\\/([A-Za-z0-9.-]+)(?::443)?(?=[\\/?#]|$)/.exec(
    String(url ?? '').trim(),
  );
  return m ? 'https://' + m[1].toLowerCase() : '';
}

export function isSigIssuer(url?: string): boolean {
  const origin = sigOriginOf(url);
  return origin !== '' && origin === SIG_ISSUER_ORIGIN;
}

export function assertSigIssuer(url?: string): void {
  if (!isSigIssuer(url)) throw new Error(SIG_ISSUER_NOT_ALLOWED);
}

function queryParams(link: string): Record<string, string> {
  const out: Record<string, string> = {};
  const q = String(link ?? '').indexOf('?');
  const query = q >= 0 ? String(link).slice(q + 1) : String(link ?? '');
  query.split('#')[0].split('&').forEach(pair => {
    const i = pair.indexOf('=');
    if (i <= 0) return;
    try {
      out[decodeURIComponent(pair.slice(0, i))] = decodeURIComponent(
        pair.slice(i + 1).replace(/\\+/g, ' '),
      );
    } catch {
      // malformed: left out, so the checks below refuse it
    }
  });
  return out;
}

// A credential offer QR: openid-credential-offer://?credential_offer_uri=<url> or
// ?credential_offer=<json>. Checked before the wallet contacts anyone.
export function assertSigCredentialOffer(qr: string): void {
  const params = queryParams(qr);
  if (params.credential_offer_uri) {
    assertSigIssuer(params.credential_offer_uri);
    return;
  }
  if (params.credential_offer) {
    let offer: any = null;
    try {
      offer = JSON.parse(params.credential_offer);
    } catch {
      offer = null;
    }
    assertSigIssuer(offer?.credential_issuer);
    return;
  }
  throw new Error(SIG_ISSUER_NOT_ALLOWED);
}

function bareVerifierId(clientId?: string): string {
  return String(clientId ?? '')
    .trim()
    .replace(/^decentralized_identifier:/, '');
}

export function isSigVerifier(clientId?: string): boolean {
  const id = bareVerifierId(clientId);
  return id !== '' && SIG_VERIFIERS.includes(id);
}

function verifierRefused(): Error {
  const error: any = new Error(SIG_VERIFIER_NOT_ALLOWED);
  error.code = SIG_VERIFIER_NOT_ALLOWED;
  error.userInfo = SIG_VERIFIER_NOT_ALLOWED;
  return error;
}

// An OpenID4VP request (openid4vp://authorize?client_id=...): checked before the wallet
// fetches the request, and again on the verifier ID the request was verified against.
export function assertSigVerifierRequest(link: string): void {
  if (!isSigVerifier(queryParams(link).client_id)) throw verifierRefused();
}

export function assertSigVerifier(clientId?: string): void {
  if (!isSigVerifier(clientId)) throw verifierRefused();
}

// The one card SIG Identity holds for now: the SIG Employee Credential (its configuration ID
// at the issuer, and its SD-JWT type as a fallback when the ID is not reported).
const SIG_CREDENTIAL_TYPES: string[] = __TYPES__;
const SIG_CREDENTIAL_VCTS: string[] = __VCTS__;
export const SIG_CREDENTIAL_NOT_ALLOWED = 'SIG_CREDENTIAL_NOT_ALLOWED';

const B64 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

function base64UrlToText(input: string): string {
  let bits = 0;
  let value = 0;
  let out = '';
  for (const ch of input.replace(/\\+/g, '-').replace(/\\//g, '_').replace(/=+$/, '')) {
    const v = B64.indexOf(ch);
    if (v < 0) return '';
    value = (value << 6) | v;
    bits += 6;
    if (bits >= 8) {
      bits -= 8;
      out += String.fromCharCode((value >> bits) & 0xff);
    }
  }
  return out;
}

function sdJwtType(credential: any): string {
  let token: any = credential;
  for (let i = 0; i < 3 && token && typeof token !== 'string'; i++) {
    token = token.credential;
  }
  if (typeof token !== 'string') return '';
  try {
    return String(JSON.parse(base64UrlToText(token.split('~')[0].split('.')[1] ?? ''))?.vct ?? '');
  } catch {
    return '';
  }
}

export function assertSigCredential(configurationId?: string, credential?: any): void {
  const id = String(configurationId ?? '').trim();
  const allowed = id
    ? SIG_CREDENTIAL_TYPES.includes(id)
    : credential !== undefined && SIG_CREDENTIAL_VCTS.includes(sdJwtType(credential));
  if (!allowed) throw new Error(SIG_CREDENTIAL_NOT_ALLOWED);
}
"""


def lock_down(root: Path, host: str):
    """Strictly SIG (docs/sig-identity-implementation.md, phase 1 section 1.2)."""
    verifiers = sig_verifiers()
    (root / 'shared/sigLock.ts').write_text(SIG_LOCK_TS
                                            .replace('__ISSUER_ORIGIN__', json.dumps(issuer_origin(host)))
                                            .replace('__VERIFIERS__', json.dumps(verifiers))
                                            .replace('__TYPES__', json.dumps([CREDENTIAL_TYPE]))
                                            .replace('__VCTS__', json.dumps([CREDENTIAL_VCT])))

    # 1. SIG issuer only. (a) The offer QR, before anything is fetched. (b) The issuer the
    # offer names, when the wallet asks whether to trust it: anyone else is refused
    # (consent "no"), even if trusted earlier. (c) No proof is signed for anyone else.
    # (d) The issuer list only keeps SIG issuers.
    service = root / 'machines/Issuers/IssuersService.ts'
    replace_once(service, "import {NativeModules} from 'react-native';\n",
                 "import {NativeModules} from 'react-native';\n"
                 "import {assertSigCredential, assertSigCredentialOffer, assertSigIssuer, isSigIssuer} from '../../shared/sigLock';\n")
    replace_once(service,
                 "      const trustedIssuersList = await CACHED_API.fetchIssuers();\n"
                 "      return trustedIssuersList;",
                 "      const trustedIssuersList = await CACHED_API.fetchIssuers();\n"
                 "      return (trustedIssuersList ?? []).filter((issuer: any) =>\n"
                 "        isSigIssuer(issuer?.credential_issuer_host),\n"
                 "      );")
    replace_once(service,
                 "    downloadCredentialFromOffer: (context: any) => async (sendBack: any) => {\n",
                 "    downloadCredentialFromOffer: (context: any) => async (sendBack: any) => {\n"
                 "      assertSigCredentialOffer(context.qrData);\n")
    replace_once(service,
                 "        const issuerDisplayObject = issuerDisplay as displayType[];\n",
                 "        if (!isSigIssuer(credentialIssuer)) {\n"
                 "          await VciClient.getInstance().sendIssuerConsent(false);\n"
                 "          return;\n"
                 "        }\n"
                 "        const issuerDisplayObject = issuerDisplay as displayType[];\n")
    # (e) Only the SIG Employee Credential: checked before it is stored.
    replace_once(service,
                 "          signPresentation,\n"
                 "        );\n"
                 "      return credentialResponse;\n",
                 "          signPresentation,\n"
                 "        );\n"
                 "      assertSigCredential(\n"
                 "        credentialResponse?.credentialConfigurationId,\n"
                 "        credentialResponse?.credential,\n"
                 "      );\n"
                 "      return credentialResponse;\n")
    replace_once(service,
                 "    downloadCredential: (context: any) => async (sendBack: any) => {\n",
                 "    downloadCredential: (context: any) => async (sendBack: any) => {\n"
                 "      assertSigCredential(context.selectedCredentialType?.id);\n")
    replace_once(service, "    constructProof: async (context: any) => {\n",
                 "    constructProof: async (context: any) => {\n"
                 "      assertSigIssuer(context.credentialOfferCredentialIssuer);\n")
    replace_once(service, "    constructAndSendProofForTrustedIssuers: async (context: any) => {\n",
                 "    constructAndSendProofForTrustedIssuers: async (context: any) => {\n"
                 "      assertSigIssuer(context.selectedIssuer?.credential_issuer_host);\n")
    replace_once(root / 'machines/Issuers/IssuersActions.ts',
                 "        if (error.includes(NO_INTERNET)) {",
                 "        if (String(error).includes('SIG_ISSUER_NOT_ALLOWED')) {\n"
                 "          return 'sigIssuerNotAllowed';\n"
                 "        }\n"
                 "        if (String(error).includes('SIG_CREDENTIAL_NOT_ALLOWED')) {\n"
                 "          return 'sigCredentialNotAllowed';\n"
                 "        }\n"
                 "        if (error.includes(NO_INTERNET)) {")
    screen = root / 'screens/Issuers/IssuersScreen.tsx'
    replace_once(screen, "  const getImage = () => {\n    if (isGenericError()) {",
                 "  const getImage = () => {\n"
                 "    if (\n"
                 "      controller.errorMessageType === 'sigIssuerNotAllowed' ||\n"
                 "      controller.errorMessageType === 'sigCredentialNotAllowed'\n"
                 "    ) {\n"
                 "      return SvgImage.ErrorOccurred();\n"
                 "    }\n"
                 "    if (isGenericError()) {")
    replace_once(screen,
                 "          controller.errorMessageType != ErrorMessage.TECHNICAL_DIFFICULTIES &&\n",
                 "          controller.errorMessageType != ErrorMessage.TECHNICAL_DIFFICULTIES &&\n"
                 "          controller.errorMessageType != 'sigIssuerNotAllowed' &&\n"
                 "          controller.errorMessageType != 'sigCredentialNotAllowed' &&\n")

    # 2. SIG verifiers only: refused before the request is fetched, and again on the
    # verified verifier ID. Covers scanned QR codes, deep links and presentation during
    # issuance (all go through getAuthenticationResponse).
    ovp = root / 'machines/openID4VP/openID4VPServices.ts'
    replace_once(ovp,
                 "    getAuthenticationResponse: (context: any) => async () => {\n"
                 "      return await OpenID4VP.authenticateVerifier(\n"
                 "        context.urlEncodedAuthorizationRequest,\n"
                 "        context.trustedVerifiers,\n"
                 "      );\n"
                 "    },",
                 "    getAuthenticationResponse: (context: any) => async () => {\n"
                 "      assertSigVerifierRequest(context.urlEncodedAuthorizationRequest);\n"
                 "      const response: any = await OpenID4VP.authenticateVerifier(\n"
                 "        context.urlEncodedAuthorizationRequest,\n"
                 "        context.trustedVerifiers,\n"
                 "      );\n"
                 "      assertSigVerifier(response?.client_id);\n"
                 "      return response;\n"
                 "    },")
    replace_once(ovp, "import {NativeModules} from 'react-native';\n",
                 "import {NativeModules} from 'react-native';\n"
                 "import {assertSigVerifier, assertSigVerifierRequest} from '../../shared/sigLock';\n")
    replace_once(root / 'shared/hooks/useOvpErrorModal.ts',
                 "    } else if (\n      error.includes('Verifier authentication was unsuccessful') ||",
                 "    } else if (error.includes('SIG_VERIFIER_NOT_ALLOWED')) {\n"
                 "      setErrorModal({\n"
                 "        show: true,\n"
                 "        title: t('errors.sigVerifierNotAllowed.title'),\n"
                 "        message: t('errors.sigVerifierNotAllowed.message'),\n"
                 "        additionalMessage,\n"
                 "        showRetryButton: false,\n"
                 "      });\n"
                 "      generateAndStoreLogMessage('VERIFIER_AUTHENTICATION_FAILED');\n"
                 "    } else if (\n      error.includes('Verifier authentication was unsuccessful') ||")

    # 3. No Bluetooth sharing and no QR login: such QR codes are invalid, and the Share tab
    # goes straight to the QR scanner without asking for Bluetooth or nearby-device access.
    guards = root / 'machines/bleShare/scan/scanGuards.ts'
    replace_once(guards, "    isOpenIdQr: (_context, event) => event.params.startsWith('OPENID4VP://'),",
                 "    isOpenIdQr: (_context, event) => false, // SIG Identity: no Bluetooth sharing")
    replace_once(guards, "    isQrLogin: (context, event) => {\n",
                 "    isQrLogin: (context, event) => {\n      return false; // SIG Identity: no QR login\n")
    replace_once(root / 'machines/bleShare/scan/scanMachine.ts',
                 "            START_PERMISSION_CHECK: [\n"
                 "              {\n"
                 "                cond: 'isFlowTypeDeepLink',\n"
                 "                target: '#scan.checkFaceAuthConsent',\n"
                 "              },",
                 "            START_PERMISSION_CHECK: [\n"
                 "              {\n"
                 "                // SIG Identity: online sharing only, no Bluetooth permissions needed.\n"
                 "                target: '#scan.checkFaceAuthConsent',\n"
                 "              },")
    settings = root / 'screens/Settings/SettingScreen.tsx'
    # The "Receive card" (Bluetooth) section: hidden on every platform.
    replace_once(settings, "          style={{display: Platform.OS !== 'ios' ? 'flex' : 'none'}}",
                 "          style={{display: 'none'}}")

    # 4. No cloud backup or restore: the setting and the banner are removed, so no Google
    # Drive or iCloud account can be linked.
    replace_once(settings, '          <DataBackupAndRestore />\n', '')
    replace_once(root / 'components/BannerNotificationContainer.tsx',
                 '      <BackupAndRestoreBannerNotification />\n', '')

    # 5. No editable servers, and no telemetry (upstream has the calls commented out; the
    # build stops if a later upstream turns them on).
    env_file = root / '.env'
    env_text = env_file.read_text()
    for key, value in (('CREDENTIAL_REGISTRY_EDIT', 'false'), ('OBSRV_HOST', host)):
        env_text, n = re.subn(rf'^{key}\s*=.*$', f'{key}={value}', env_text, flags=re.M)
        if n != 1:
            raise SystemExit(f'{env_file}: {key} not found')
    env_file.write_text(env_text)
    telemetry = (root / 'shared/telemetry/TelemetryUtils.js').read_text()
    if re.search(r'^\s*telemetry\.\w+\(', telemetry, re.M):
        raise SystemExit('Inji telemetry is switched on upstream: switch it off for SIG Identity')
    return verifiers


def main(root: Path, brand: Path):
    if (root / '.git').exists() and 'upstream' in root.parts:
        raise SystemExit('Refusing to modify the pinned upstream checkout')

    # Wallet settings server: our own host, not MOSIP's QA servers (one of them stopped
    # answering, and then "+" (add card) never opened). eSignet flows are not used.
    host = settings_host()
    env_file = root / '.env'
    env_text, count = re.subn(r'^MIMOTO_HOST=.*$', f'MIMOTO_HOST={host}', env_file.read_text(), flags=re.M)
    env_text, count2 = re.subn(r'^ESIGNET_HOST=.*$', f'ESIGNET_HOST={host}', env_text, flags=re.M)
    if count != 1 or count2 != 1:
        raise SystemExit(f'{env_file}: MIMOTO_HOST/ESIGNET_HOST not found')
    env_file.write_text(env_text)

    # Sharing (OpenID4VP): SD-JWT fields start unticked upstream, so "Share" without opening
    # the card sends no fields and the kiosk cannot identify the officer. Pre-tick the fields
    # the attendance kiosk uses; the holder can still untick them or add others.
    replace_once(root / 'components/VC/Views/VCCardViewContent.tsx',
                 '  const toggleExpand = () => {\n',
                 '''  useEffect(() => {
    const SIG_PRESELECTED_CLAIMS = ['employee_id', 'full_name'];
    if (
      flow === VCItemContainerFlowType.VP_SHARE &&
      selected &&
      credential?.disclosedKeys?.length > 0 &&
      Object.keys(selectedFields).length === 0
    ) {
      const preset: Record<string, boolean> = {};
      credential.disclosedKeys.forEach(key => {
        preset[key] = SIG_PRESELECTED_CLAIMS.includes(key);
      });
      setSelectedFields(preset);
      onDisclosuresChange?.(Object.keys(preset).filter(key => preset[key]));
    }
  }, [selected]);

  const toggleExpand = () => {\n''')

    # One-tap attendance: for the SIG attendance verifier only, scanning the kiosk QR shares
    # the officer's card straight away. No verifier-trust prompt, no card list, no field
    # ticks, no "are you sure" popup. The kiosk's request decides which fields are shared
    # (an admin setting in the attendance app). Any other verifier keeps the full upstream
    # consent flow, so a QR from an unknown party can never take data silently.
    verifiers = sig_auto_share_verifiers()
    machine = root / 'machines/openID4VP/openID4VPMachine.ts'
    replace_once(machine,
                 "import {OVP_ERROR_MESSAGES} from '../../shared/constants';\n",
                 "import {OVP_ERROR_MESSAGES} from '../../shared/constants';\n"
                 "import {sigAutoShareSelection} from '../../shared/sigAutoShare';\n")
    replace_once(machine,
                 """      checkIfAnyMatchingVCs: {
        always: [
          {
            cond: 'hasNoMatchingVCsAndIsAuthorizationFlow',
            target: 'noMatchingVCs',
          },
""",
                 """      checkIfAnyMatchingVCs: {
        always: [
          {
            cond: 'hasNoMatchingVCsAndIsAuthorizationFlow',
            target: 'noMatchingVCs',
          },
          {
            cond: (context: any) => sigAutoShareSelection(context) !== null,
            actions: model.assign((context: any) => ({
              ...sigAutoShareSelection(context),
              isShareWithSelfie: false,
            })),
            target: 'sendingVP',
          },
""")
    replace_once(root / 'machines/openID4VP/openID4VPServices.ts',
                 """      if (context.flowType === VCShareFlowType.OPENID4VP_AUTHORIZATION)
        return true;
""",
                 """      if (context.flowType === VCShareFlowType.OPENID4VP_AUTHORIZATION)
        return true;
      if (isSigAutoShareVerifier(context.authenticationResponse?.client_id))
        return true;
""")
    replace_once(root / 'machines/openID4VP/openID4VPServices.ts',
                 "import {NativeModules} from 'react-native';\n",
                 "import {NativeModules} from 'react-native';\n"
                 "import {isSigAutoShareVerifier} from '../../shared/sigAutoShare';\n")
    (root / 'shared/sigAutoShare.ts').write_text(SIG_AUTO_SHARE_TS.replace(
        '__VERIFIERS__', json.dumps(verifiers)))

    # "Add card": show the credential offer scanner even when the issuer list is empty
    # (upstream hides the whole screen body, scanner included, when there are no issuers).
    replace_once(root / 'screens/Issuers/IssuersScreen.tsx',
                 '      {controller.issuers.length > 0 && (\n        <Column style={Theme.IssuersScreenStyles.issuerListOuterContainer}>',
                 '      {(\n        <Column style={Theme.IssuersScreenStyles.issuerListOuterContainer}>')

    lock_down(root, host)

    # Android flavor, app name and output file name
    gradle = root / 'android/app/build.gradle'
    replace_once(gradle, '    productFlavors {\n', f'''    productFlavors {{
        sig {{
            applicationId "{APP_ID}"
            versionCode {VERSION_CODE}
            versionName "{VERSION}"
            dimension "inji"
            resValue "string", "app_name", "{APP_NAME}"
        }}
''')
    replace_once(gradle, 'outputFileName = "Inji_${architecture}.apk"',
                 'outputFileName = "SIG-Identity_${architecture}.apk"')
    app_json = root / 'app.json'
    data = json.loads(app_json.read_text())
    data['displayName'] = APP_NAME
    app_json.write_text(json.dumps(data, indent=2) + '\n')
    replace_once(root / 'app.config.ts', "name: 'Inji',", f"name: '{APP_NAME}',")

    # Build fix, not branding: Maven Central's soloader metadata now lists only 0.13.0,
    # so the upstream dynamic versions (0.9.0+, 0.10.1+) no longer resolve. Pin the
    # version React Native 0.74.5 declares.
    replace_once(gradle, "implementation 'com.facebook.soloader:soloader:0.10.1+'",
                 "implementation 'com.facebook.soloader:soloader:0.10.5'")
    replace_once(root / 'android/build.gradle', 'force "com.facebook.soloader:soloader:0.9.0+"',
                 'force "com.facebook.soloader:soloader:0.10.5"')

    # Launcher icons, splash and logos
    for src in (brand / 'res').rglob('*.webp'):
        shutil.copyfile(src, root / 'android/app/src/main/res' / src.relative_to(brand / 'res'))
    for splash in ('SplashScreen.png', 'purpleSplashScreen.png'):
        target = root / 'assets/images/png' / splash
        if target.exists():
            shutil.copyfile(brand / 'splash.png', target)
    # The SIG Identity logo is square: the header, welcome and intro logos use its own size
    # (it scales to fit each box), and the home header shows it as a 48 dp square.
    home_w, home_h = png_size(brand / 'home-logo.png')
    (root / 'assets/InjiHomeLogo.svg').write_text(embedded_svg(brand / 'home-logo.png', home_w, home_h))
    (root / 'assets/InjiLogo.svg').write_text(embedded_svg(brand / 'small-logo.png', 64, 55, (4.5, 0, 55, 55)))
    (root / 'assets/Inji_Home_Logo.svg').write_text(embedded_svg(brand / 'home-logo.png', home_w, home_h))
    theme = root / 'components/ui/themes/DefaultTheme.ts'
    replace_once(theme, '''    injiLogo: {
      width: 191.58,
      height: 84,
    },
    injiHomeLogo: {
      marginLeft: -30,
      marginTop: -12,
      marginBottom: isAndroid() ? -30 : 0,
    },''', '''    injiLogo: {
      width: 48,
      height: 48,
    },
    injiHomeLogo: {
      marginLeft: 4,
      marginTop: 0,
      marginBottom: 0,
    },''')
    (root / 'assets/Inji_Logo.svg').write_text(embedded_svg(brand / 'small-logo.png', 42, 42))
    shutil.copyfile(brand / 'icon-1024.png', root / 'android/app/src/main/ic_launcher-playstore.png')

    # Palette
    replace_once(root / "android/app/src/main/res/values/colors.xml",
                 '<color name="colorPrimary">#023c69</color>', '<color name="colorPrimary">#016CCB</color>')
    pattern = re.compile('#(' + '|'.join(PALETTE) + ')', re.IGNORECASE)
    changed = 0
    for folder in ('assets', 'components', 'screens'):
        for path in (root / folder).rglob('*'):
            if path.suffix not in ('.svg', '.ts', '.tsx') or not path.is_file():
                continue
            text = path.read_text(errors='ignore')
            new = pattern.sub(lambda m: '#' + PALETTE[m.group(1).upper()], text)
            if new != text:
                path.write_text(new)
                changed += 1

    # English UI strings (values only; keys untouched)
    def rename(value):
        if isinstance(value, dict):
            return {k: rename(v) for k, v in value.items()}
        if isinstance(value, list):
            return [rename(v) for v in value]
        if isinstance(value, str):
            return re.sub(r'\bInji\b', BRAND, value.replace('Inji Wallet', BRAND))
        return value
    locale = root / 'locales/en.json'
    locale.write_text(json.dumps(rename(json.loads(locale.read_text())), indent=2, ensure_ascii=False) + '\n')
    texts = json.loads(locale.read_text())
    about = texts['AboutInji']
    about['aboutDetails'] = (f'{BRAND} holds your Solomon Islands Government staff credential on this phone. '
                             'Use it to clock in and out at SIG kiosks and to show who you are to SIG services. '
                             'It only accepts credentials from the Solomon Islands Government and only shares them '
                             f'with SIG services. {TAGLINE}.')
    about['poweredBy'] = 'Built on Inji Wallet, a MOSIP product'
    texts['IssuersScreen']['errors']['sigIssuerNotAllowed'] = {
        'title': 'Not a SIG credential',
        'message': f'{BRAND} only accepts credentials from the Solomon Islands Government. '
                   'Ask HR for a new SIG credential QR code.',
    }
    texts['IssuersScreen']['errors']['sigCredentialNotAllowed'] = {
        'title': 'Not the SIG Employee Credential',
        'message': f'{BRAND} only holds the SIG Employee Credential. This card was not added.',
    }
    refused = {
        'title': 'Not a SIG service',
        'message': f'{BRAND} only shares your credential with Solomon Islands Government services. '
                   'Nothing was shared.',
    }
    for ns in ('SendVPScreen', 'ScanScreen'):
        texts[ns].setdefault('errors', {})['sigVerifierNotAllowed'] = refused
    locale.write_text(json.dumps(texts, indent=2, ensure_ascii=False) + '\n')
    print(f'Branded {root}: flavor sig ({APP_ID}) {VERSION}, settings server {host}, {changed} files recoloured, '
          f'locked to issuer {issuer_origin(host)}, verifiers {sig_verifiers()} and card {CREDENTIAL_TYPE}')


if __name__ == '__main__':
    main(Path(sys.argv[1]).resolve(), Path(sys.argv[2]).resolve())
