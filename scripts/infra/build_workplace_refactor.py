#!/usr/bin/env python3
"""Build the scoped Workplace schema update from an immutable application commit."""

import argparse
import json
from pathlib import Path
import subprocess
import tarfile
import tempfile

from build_connect_broadcast_release import assemble, git_file
from build_messenger_layout import build as build_messenger
import connect_team_release as engine

BASE = '9b749c0eee3f4a097c1869773e14826a05e582d1'
RAIL = 'e477cf761e6c98f0182d974f0f6418f6b74b7c79'


def build(repo, output, ref):
    target = subprocess.check_output(['git', '-C', repo, 'rev-parse', '--verify', ref + '^{commit}']).decode().strip()
    subprocess.run(['git', '-C', repo, 'merge-base', '--is-ancestor', RAIL, target], check=True)
    prefix = 'moodle/local/ustar/'
    paths = subprocess.check_output(['git', '-C', repo, 'diff', '--name-only', RAIL, target, '--', prefix]).decode().splitlines()
    paths = [path for path in paths if not path.startswith(prefix + 'tests/')]
    engine.require(all(path.startswith(prefix) for path in paths) and prefix + 'db/upgrade.php' in paths,
                   'unexpected_package_scope')
    with tempfile.TemporaryDirectory(prefix='ustar-workplace-predecessor-') as directory:
        previous = build_messenger(repo, Path(directory), target_override=BASE)
        with tarfile.open(previous['archive']) as archive:
            previous_manifest = archive.extractfile('INSTALL.json').read()
            operator = archive.extractfile('update.py').read()
    old = json.loads(previous_manifest)
    before = {}
    after = {}
    payload = {}
    for path in paths:
        name = path.removeprefix(prefix)
        engine.require(engine.path_name(name), 'unsafe_payload_path')
        raw = git_file(repo, target, path)
        if name.endswith('.php'):
            subprocess.run(['php', '-l'], input=raw, stdout=subprocess.DEVNULL, check=True)
        if name in old['after']:
            engine.require(engine.sha(git_file(repo, RAIL, path)) == old['after'][name], 'file_touched_by_messenger_hotfix')
            before[name] = old['after'][name]
        after[name] = engine.sha(raw)
        payload['payload/' + name] = raw
    engine.require(b'= 2026113000;' in payload['payload/version.php'], 'version_mismatch')
    manifest = {name: old[name] for name in ('schema', 'theme', 'theme_ustar', 'worker_before', 'worker_identity')}
    manifest.update(target=target, before={old['worker_before']: before}, after=after, local_ustar=2026113000)
    profile = git_file(repo, target, 'scripts/infra/workplace_refactor_profile.py')
    profile = profile.replace(b'@APPLICATION@', target.encode()).replace(b'@PREDECESSOR_MANIFEST@', engine.sha(previous_manifest).encode())
    replacements = {
        b'\nif __name__ == \'__main__\':': b'\n' + profile + b'\nif __name__ == \'__main__\':',
        b'result.update(schema_changed=False, worker_changed=False)': b'result.update(schema_changed=True, worker_changed=False)',
        b"'baseline_commit': MESSENGER,": b"'baseline_commit': REVIEWED_MESSENGER,",
    }
    for original, new in replacements.items():
        engine.require(operator.count(original) == 1, 'unexpected_predecessor_operator')
        operator = operator.replace(original, new)
    compile(operator, '<workplace-refactor>', 'exec')
    files = {'INSTALL.json': engine.canonical(manifest), 'update.py': operator, **payload}
    files['SHA256SUMS'] = ''.join(f'{engine.sha(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    output.mkdir(parents=True, exist_ok=True)
    archive = output / f'ustar-workplace-refactor-{target[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': engine.sha(archive.read_bytes()), 'application_commit': target,
            'baseline_commit': BASE, 'payload_files': len(payload)}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--ref', default='HEAD')
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], args.output, args.ref), sort_keys=True))
