#!/usr/bin/env python3
"""Apply SIG Trust Wallet branding to a *copy* of Inji Wallet v0.22.1.

Usage: apply-sig-branding.py <wallet-copy-dir> <branding-dir>
Never run against upstream/inji-wallet (the pinned checkout stays unmodified).
Changes: Android flavor `sig` (app name "SIG Trust Wallet", own application ID),
launcher icons, splash, in-app logos, orange/purple palette -> SIG blue/green,
and "Inji" in English UI text. Upstream licence and notice files are kept.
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
APP_NAME = 'SIG Trust Wallet' + ('' if WALLET_ENV == 'dev' else f' {WALLET_ENV.upper()}')
APP_ID = f'sb.gov.sig.trustwallet.{WALLET_ENV}'
VERSION = '0.22.1-sig.5'
PALETTE = {  # upstream colour -> SIG colour (case-insensitive)
    'FF5300': '005CB9', 'FB5103': '005CB9', 'EE8123': '005CB9',
    '5B03AD': '188434', '951F6F': '0B2A5E',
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


SIG_AUTO_SHARE_TS = """// SIG Trust Wallet: one-tap attendance sharing (added by apply-sig-branding.py).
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

    # Android flavor, app name and output file name
    gradle = root / 'android/app/build.gradle'
    replace_once(gradle, '    productFlavors {\n', f'''    productFlavors {{
        sig {{
            applicationId "{APP_ID}"
            versionCode 5
            versionName "{VERSION}"
            dimension "inji"
            resValue "string", "app_name", "{APP_NAME}"
        }}
''')
    replace_once(gradle, 'outputFileName = "Inji_${architecture}.apk"',
                 'outputFileName = "SIG-Trust-Wallet_${architecture}.apk"')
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
    (root / 'assets/InjiHomeLogo.svg').write_text(embedded_svg(brand / 'home-logo.png', 1243, 628))
    (root / 'assets/InjiLogo.svg').write_text(embedded_svg(brand / 'small-logo.png', 64, 55, (4.5, 0, 55, 55)))
    (root / 'assets/Inji_Home_Logo.svg').write_text(embedded_svg(brand / 'home-logo.png', 105.65, 40.549))
    (root / 'assets/Inji_Logo.svg').write_text(embedded_svg(brand / 'small-logo.png', 42, 42))
    shutil.copyfile(brand / 'icon-1024.png', root / 'android/app/src/main/ic_launcher-playstore.png')

    # Palette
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
            return re.sub(r'\bInji\b', APP_NAME, value.replace('Inji Wallet', APP_NAME))
        return value
    locale = root / 'locales/en.json'
    locale.write_text(json.dumps(rename(json.loads(locale.read_text())), indent=2, ensure_ascii=False) + '\n')
    print(f'Branded {root}: flavor sig ({APP_ID}) {VERSION}, settings server {host}, {changed} files recoloured')


if __name__ == '__main__':
    main(Path(sys.argv[1]).resolve(), Path(sys.argv[2]).resolve())
