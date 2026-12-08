#!/usr/bin/env python3
"""Fetch immutable upstream commits without resetting existing checkouts."""
import json
from pathlib import Path
import subprocess

root = Path(__file__).resolve().parents[1]
for repo in json.loads((root / 'sources.lock.json').read_text())['repositories']:
    target = root / 'upstream' / repo['name']
    if not target.exists():
        target.mkdir(parents=True)
        subprocess.run(['git', 'init', str(target)], check=True)
        subprocess.run(['git', '-C', str(target), 'remote', 'add', 'origin', repo['url']], check=True)
        subprocess.run(['git', '-C', str(target), 'fetch', '--depth', '1', 'origin', repo['commit']], check=True)
        subprocess.run(['git', '-C', str(target), 'checkout', '--detach', 'FETCH_HEAD'], check=True)
    actual = subprocess.check_output(['git', '-C', str(target), 'rev-parse', 'HEAD'], text=True).strip()
    if actual != repo['commit']:
        raise SystemExit(f'{target}: unexpected commit; existing checkout left untouched')
    print(f"{repo['name']} {repo['tag']} {actual}")
