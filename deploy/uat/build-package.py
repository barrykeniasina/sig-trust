#!/usr/bin/env python3
"""Build the UAT server package in deploy/uat/dist/.

    python3 deploy/uat/build-package.py               # package and images
    python3 deploy/uat/build-package.py --no-images   # package only (images already on the server)

  sig-trust-uat-<version>.tar.gz          settings, script and guide (small)
  sig-trust-uat-images-<version>.tar.gz   all Docker images, so the server downloads nothing (large)

Change deploy/uat/VERSION for every release: the application images are tagged with it.
No password, key or .env file of this computer goes into the package; the build stops if it finds one.
"""
import base64
import gzip
import hashlib
import json
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tarfile

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
DIST = HERE / 'dist'
VERSION = (HERE / 'VERSION').read_text().strip()
NAME = 'sig-trust-uat'
OUT = DIST / NAME
CONFIG = ROOT / 'deploy/config'
MARKERS = {
    '${SIG_ISSUER_URL}': 'https://@@ISSUER_HOST@@', '${SIG_ISSUER_DID}': 'did:web:@@ISSUER_HOST@@',
    'trust-issuer.support-si.quest': '@@ISSUER_HOST@@', 'trust-verify.support-si.quest': '@@VERIFY_HOST@@',
}
IMAGES = {  # application images: name -> (context, extra arguments)
    'sig-issuer-portal': ('deploy/issuer-portal', []),
    'sig-attendance-api': ('apps/attendance-api', []),
    'sig-attendance-web': ('apps/attendance-web', ['--build-arg', 'ENV_NAME=UAT']),
    'sig-face-service': ('apps/face-service', ['--build-context', 'core=apps/kiosk-app/src',
                                               '--build-context', 'models=.local/face-models/out']),
}


def run(*args, **kw):
    return subprocess.run(args, check=True, cwd=ROOT, **kw)


def mark(text):
    for old, new in MARKERS.items():
        text = text.replace(old, new)
    return text


def write(path, text):
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(text)


def copy(source, target):
    target.parent.mkdir(parents=True, exist_ok=True)
    (shutil.copytree if source.is_dir() else shutil.copy2)(source, target)


def files():
    if OUT.exists():
        shutil.rmtree(OUT)
    OUT.mkdir(parents=True)
    for name in ('compose.yaml', 'uat.sh', 'uat.env.example', 'DEPLOY.md', 'VERSION', 'templates'):
        copy(HERE / name, OUT / name)
    app = OUT / 'app/config'
    for name in ('10-certify.sql', '20-verify.sql', 'verify-ui.json'):
        copy(CONFIG / name, app / name)
    copy(CONFIG / 'employees.csv', app / 'employees-test.csv')
    copy(HERE / 'config/30-service-roles.sh', app / '30-service-roles.sh')
    for source in (CONFIG / 'certify-default.properties', CONFIG / 'certify-sig-dev.properties', HERE / 'config/certify-sig-uat.properties'):
        copy(source, app / 'certify' / source.name)
    for name in ('web', 'issuer'):
        copy(ROOT / 'deploy/branding' / name, OUT / 'app/branding' / name)
    for source in (ROOT / 'deploy/wallet-config').glob('*.json'):
        write(OUT / 'templates/wallet-config' / source.name, mark(source.read_text()))
    # Credential type: the development definition under UAT names, with its template inside.
    definition = json.loads(mark((CONFIG / 'credentials/sig-employee-sd-jwt.json').read_text())
                            .replace('sd_jwt_dev', 'sd_jwt_uat').replace(':dev:1', ':uat:1').replace('(Development)', '(UAT)'))
    template = CONFIG / 'credentials' / definition.pop('vcTemplateFile')
    definition['vcTemplate'] = base64.b64encode(template.read_bytes()).decode()
    write(OUT / 'templates/config/credentials/sig-employee-sd-jwt.json', json.dumps(definition, indent=2) + '\n')


def check():
    """No secrets of this computer, no development addresses, and only known markers."""
    secrets = [line.split('=', 1)[1] for line in (ROOT / '.env').read_text().splitlines()
               if re.match(r'^[A-Z_]*(PASSWORD|SECRET|KEY|TOKEN)=.', line)] if (ROOT / '.env').exists() else []
    for path in OUT.rglob('*'):
        if not path.is_file():
            continue
        if path.suffix in ('.p12', '.key', '.pem') or path.name == '.env':
            sys.exit(f'Key or settings file in the package: {path}')
        text = path.read_bytes().decode(errors='ignore')
        if any(s in text for s in secrets):
            sys.exit(f'Secret of this computer in the package: {path}')
        if 'support-si.quest' in text:
            sys.exit(f'Development address in the package: {path}')
        unknown = set(re.findall(r'@@([A-Z_]+)@@', text)) - {'NAME', 'ATTENDANCE_HOST', 'ISSUER_HOST', 'VERIFY_HOST'}
        if unknown:
            sys.exit(f'Unknown marker {unknown} in {path}')


def sha256(path):
    digest = hashlib.sha256()
    with path.open('rb') as handle:
        while block := handle.read(1 << 20):
            digest.update(block)
    return digest.hexdigest()


def images():
    for name, (context, extra) in IMAGES.items():
        print(f'== {name}', flush=True)
        run('docker', 'build', '-q', '--platform', 'linux/amd64', *extra, '-t', f'{name}:uat-{VERSION}', context)
    text = (HERE / 'compose.yaml').read_text().replace('${VERSION:?}', VERSION)
    names = sorted(set(re.findall(r'^\s+image: (\S+)', text, re.M)))
    # Third-party images must be the exact builds that development was tested with.
    lock = dict(re.findall(r'image: (\S+)@(sha256:\w+)', (ROOT / 'deploy/compose/images.lock.yaml').read_text()))
    for name in names:
        info = json.loads(run('docker', 'image', 'inspect', name, capture_output=True).stdout)[0]
        if name in lock and not any(d.endswith(lock[name]) for d in info['RepoDigests']):
            sys.exit(f'{name} is not the version in images.lock.yaml ({lock[name]})')
    target = DIST / f'{NAME}-images-{VERSION}.tar.gz'
    print(f'== saving {len(names)} images (some minutes)', flush=True)
    with subprocess.Popen(['docker', 'save', *names], stdout=subprocess.PIPE) as save, gzip.open(target, 'wb', compresslevel=1) as out:
        shutil.copyfileobj(save.stdout, out, 1 << 20)
    if save.returncode:
        sys.exit('docker save failed')
    return target


def main():
    files()
    check()
    package = DIST / f'{NAME}-{VERSION}.tar.gz'
    with tarfile.open(package, 'w:gz') as tar:
        def owner(info):
            info.uid = info.gid = 0
            info.uname = info.gname = 'root'
            return info
        tar.add(OUT, NAME, filter=owner)
    made = [package] + ([] if '--no-images' in sys.argv else [images()])
    for path in made:
        Path(f'{path}.sha256').write_text(f'{sha256(path)}  {path.name}\n')
        print(f'{path.relative_to(ROOT)}  {path.stat().st_size / 1e6:.0f} MB')


if __name__ == '__main__':
    main()
