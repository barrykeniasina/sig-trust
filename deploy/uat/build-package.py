#!/usr/bin/env python3
"""Build the offline UAT server package: deploy/uat/dist/sig-trust-uat-<version>-offline.tar

    python3 deploy/uat/build-package.py --folder   # make dist/sig-trust-uat/ with the images, to test it
    python3 deploy/uat/build-package.py --pack     # pack the tested folder into one file
    python3 deploy/uat/build-package.py            # both
    python3 deploy/uat/build-package.py --update-from 1.1.1
                                                   # a smaller -update package: only the application images
                                                   # that changed since 1.1.1, no Docker. The server re-tags
                                                   # the images it has (images/IMAGES lists every image ID)
    python3 deploy/uat/build-package.py --no-images   # settings and scripts only, without images and Docker
    python3 deploy/uat/build-package.py --update-from 1.1.22 --wallet
                                                   # with the SIG Identity APK (dist/SIG-Identity-<version>-uat.apk)
                                                   # for the "Get SIG Identity" page. Only when the wallet changed:
                                                   # the server keeps the APK of an earlier update. A full package
                                                   # always has it, when it is built.

The package has everything: the settings, uat.sh, the guide, all Docker images (images/), and Docker for
Ubuntu 24.04 with its dependencies (docker/, a small apt repository). The server needs no internet access.
Change deploy/uat/VERSION for every release: the application images are tagged with it.
No password, key or .env file of this computer goes into the package; the build stops if it finds one.
"""
import base64
import datetime
import gzip
import hashlib
import json
from pathlib import Path
import re
import shutil
import subprocess
import sys
import os
import tarfile

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
DIST = HERE / 'dist'
VERSION = (HERE / 'VERSION').read_text().strip()
NAME = 'sig-trust-uat'
OUT = DIST / NAME
DEBS = DIST / 'docker-files'  # cache: download Docker only once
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
    'sig-backup-upload': ('deploy/uat/backup-upload', []),
}


def run(*args, **kw):
    kw.setdefault('cwd', ROOT)
    return subprocess.run(args, check=True, **kw)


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
    for name in ('compose.yaml', 'uat.sh', 'install-server.sh', 'uat.env.example', 'SIG-TRUST-UAT.md', 'VERSION', 'templates'):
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
    # Credential type: the development definition under UAT names (shown to officers as
    # "SIG Employee Credential", without an environment), with its template inside.
    definition = json.loads(mark((CONFIG / 'credentials/sig-employee-sd-jwt.json').read_text())
                            .replace('sd_jwt_dev', 'sd_jwt_uat').replace(':dev:1', ':uat:1').replace(' (Development)', ''))
    template = CONFIG / 'credentials' / definition.pop('vcTemplateFile')
    definition['vcTemplate'] = base64.b64encode(template.read_bytes()).decode()
    write(OUT / 'templates/config/credentials/sig-employee-sd-jwt.json', json.dumps(definition, indent=2) + '\n')


def wallet(include, required):
    """app/wallet/ for the "Get SIG Identity" page: always the folder (so it belongs to the server
    user, not to Docker), and the SIG Identity APK with wallet.json when include."""
    folder = OUT / 'app/wallet'
    write(folder / 'README.txt', 'The SIG Identity APK for https://<SIG Workforce host>/get, from a SIG Workforce update '
          '(build-package.py --wallet).\nThe page and its download read this folder: no restart is needed.\n')
    if not include:
        return
    branding = (ROOT / 'scripts/wallet/apply-sig-branding.py').read_text()
    version = re.search(r"^VERSION = '(.+?)'", branding, re.M).group(1)
    source = ROOT / f'dist/SIG-Identity-{version}-uat.apk'
    if not source.exists():
        if required:
            sys.exit(f'{source.relative_to(ROOT)} is missing. Build it: WALLET_ENV=uat ... scripts/build-wallet-apk.sh')
        return print(f'   no SIG Identity APK in the package ({source.relative_to(ROOT)} is missing)')
    copy(source, folder / 'SIG-Identity.apk')
    (folder / 'SIG-Identity.apk').chmod(0o644)
    info = {'version': version, 'size': source.stat().st_size, 'sha256': sha256(source),
            'date': datetime.date.fromtimestamp(source.stat().st_mtime).isoformat()}
    write(folder / 'wallet.json', json.dumps(info, indent=2) + '\n')
    print(f"   SIG Identity {version}: {info['size'] / 1e6:.0f} MB, sha256 {info['sha256']}")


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
        # Markers are filled in in text files only; an APK's compressed bytes can look like one.
        unknown = set() if path.suffix == '.apk' else set(re.findall(r'@@([A-Z_]+)@@', text)) - {'NAME', 'ATTENDANCE_HOST', 'OLD_ATTENDANCE_HOSTS', 'ISSUER_HOST', 'VERIFY_HOST'}
        if unknown:
            sys.exit(f'Unknown marker {unknown} in {path}')


def sha256(path):
    digest = hashlib.sha256()
    with path.open('rb') as handle:
        while block := handle.read(1 << 20):
            digest.update(block)
    return digest.hexdigest()


# The content of an image: its layers and its creation time. Not the image ID: a build record
# with its own time stamp changes the ID of a rebuild that has the same content. uat.sh uses the
# same template, so the server finds an image it has already.
FINGERPRINT = '{{json .RootFS.Layers}} {{.Created}}'


def image_id(ref):
    found = subprocess.run(['docker', 'image', 'inspect', '-f', FINGERPRINT, ref], capture_output=True, text=True)
    return hashlib.sha256(found.stdout.encode()).hexdigest() if found.returncode == 0 else None


def images(update_from=None):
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
    (OUT / 'images').mkdir()
    ids = {name: image_id(name) for name in names}
    # Every image and its content fingerprint: the server re-tags an image it has already.
    (OUT / 'images/IMAGES').write_text(''.join(f'{name} {ids[name]}\n' for name in names))
    save_names = names
    if update_from:
        # Third-party images are pinned (images.lock.yaml): the server has them from the full package.
        save_names = [n for n in names if n.split(':')[0] in IMAGES and image_id(f"{n.split(':')[0]}:uat-{update_from}") != ids[n]]
        for name in names:
            print(f"   {'in package' if name in save_names else 'on the server already'}: {name}")
        if not save_names:
            return
    target = OUT / 'images/images.tar.gz'
    print(f'== saving {len(save_names)} images (some minutes)', flush=True)
    with subprocess.Popen(['docker', 'save', *save_names], stdout=subprocess.PIPE) as save, gzip.open(target, 'wb', compresslevel=1) as out:
        shutil.copyfileobj(save.stdout, out, 1 << 20)
    if save.returncode:
        sys.exit('docker save failed')
    target.chmod(0o644)


def docker_files():
    if not (DEBS / 'Packages').exists():
        shutil.rmtree(DEBS, ignore_errors=True)
        DEBS.mkdir(parents=True)
        run('docker', 'run', '--rm', '-e', f'OWNER={os.getuid()}:{os.getgid()}', '-v', f'{DEBS}:/out',
            '-v', f'{HERE / "docker-files.sh"}:/docker-files.sh:ro', 'ubuntu:24.04', 'bash', '/docker-files.sh')
    shutil.copytree(DEBS, OUT / 'docker')


def pack():
    # The full package has Docker (docker/): for a new server. Without it: an update.
    target = DIST / f"{NAME}-{VERSION}-{'offline' if (OUT / 'docker').exists() else 'update'}.tar"

    def owner(info):  # not the user of this computer
        info.uid = info.gid = 0
        info.uname = info.gname = 'root'
        return info
    with tarfile.open(target, 'w') as tar:  # no compression: the images are compressed already
        tar.add(OUT, NAME, filter=owner)
    digest = sha256(target)
    Path(f'{target}.sha256').write_text(f'{digest}  {target.name}\n')
    print(f'{target.relative_to(ROOT)}  {target.stat().st_size / 1e9:.2f} GB\nsha256 {digest}')


def main():
    if '--pack' in sys.argv[1:]:
        run('sh', '-c', 'sha256sum -c --quiet SHA256SUMS', cwd=OUT)
        if (OUT / 'VERSION').read_text().strip() != VERSION:
            sys.exit('dist/sig-trust-uat/ is from another version. Make it again with --folder.')
        return pack()
    images_too = '--no-images' not in sys.argv[1:]
    update_from = sys.argv[sys.argv.index('--update-from') + 1] if '--update-from' in sys.argv[1:-1] else None
    files()
    wallet('--wallet' in sys.argv[1:] or not update_from, '--wallet' in sys.argv[1:])
    for name in ('uat.sh', 'install-server.sh'):
        (OUT / name).chmod(0o755)
    commit = subprocess.run(['git', 'describe', '--always', '--dirty'], cwd=ROOT, capture_output=True, text=True).stdout.strip()
    (OUT / 'SOURCE').write_text(f'{VERSION} (source {commit})\n')
    check()
    if images_too:
        images(update_from)
        if not update_from:
            docker_files()
    made = sorted(f for f in OUT.rglob('*') if f.is_file())
    (OUT / 'SHA256SUMS').write_text(''.join(f'{sha256(f)}  {f.relative_to(OUT)}\n' for f in made))
    if '--folder' in sys.argv[1:]:
        return print(f'{OUT.relative_to(ROOT)}  {len(made) + 1} files. Test it, then run this command with --pack')
    pack()


if __name__ == '__main__':
    main()
