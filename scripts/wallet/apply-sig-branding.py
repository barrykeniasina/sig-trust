#!/usr/bin/env python3
"""Apply SIG Trust Wallet branding to a *copy* of Inji Wallet v0.22.1.

Usage: apply-sig-branding.py <wallet-copy-dir> <branding-dir>
Never run against upstream/inji-wallet (the pinned checkout stays unmodified).
Changes: Android flavor `sig` (app name "SIG Trust Wallet", own application ID),
launcher icons, splash, in-app logos, orange/purple palette -> SIG blue/green,
and "Inji" in English UI text. Upstream licence and notice files are kept.
"""
import base64
import json
import re
import shutil
import sys
from pathlib import Path

APP_NAME = 'SIG Trust Wallet'
APP_ID = 'sb.gov.sig.trustwallet.dev'
VERSION = '0.22.1-sig.2'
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


def main(root: Path, brand: Path):
    if (root / '.git').exists() and 'upstream' in root.parts:
        raise SystemExit('Refusing to modify the pinned upstream checkout')

    # Android flavor, app name and output file name
    gradle = root / 'android/app/build.gradle'
    replace_once(gradle, '    productFlavors {\n', f'''    productFlavors {{
        sig {{
            applicationId "{APP_ID}"
            versionCode 2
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
    print(f'Branded {root}: flavor sig ({APP_ID}), {changed} files recoloured')


if __name__ == '__main__':
    main(Path(sys.argv[1]).resolve(), Path(sys.argv[2]).resolve())
