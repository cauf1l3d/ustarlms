#!/usr/bin/env python3
"""Build a reproducible Messenger archive over the qualified position-model archive."""

import argparse
import ast
import hashlib
import json
from pathlib import Path
import subprocess
import tarfile
import tempfile
import xml.etree.ElementTree as ET

from build_connect_broadcast_release import assemble, git_file
from build_position_profiles import build as build_profiles
import connect_team_release as engine


def build(repo, output):
    profile = (repo / 'scripts/infra/messenger_profile.py').read_bytes()
    target = next(ast.literal_eval(node.value) for node in ast.parse(profile).body
                  if isinstance(node, ast.Assign) and isinstance(node.targets[0], ast.Name)
                  and node.targets[0].id == 'TARGET')
    with tempfile.TemporaryDirectory(prefix='ustar-messenger-') as directory:
        baseline = build_profiles(repo, Path(directory))
        engine.require(baseline['sha256'] == '6046f0f04bd2a29477aa5216f4ec488244bb78101a5d36297dd0032b17acc123',
                       'frozen_profiles_archive_changed')
        with tarfile.open(baseline['archive']) as archive:
            manifest = json.load(archive.extractfile('INSTALL.json'))
            operator = archive.extractfile('update.py').read()

    prior = manifest['target']
    subprocess.run(['git', '-C', repo, 'merge-base', '--is-ancestor', prior, target], check=True)
    subprocess.run(['git', '-C', repo, 'diff', '--quiet', prior, target, '--', 'moodle/theme', 'connect-worker'], check=True)
    prefix = 'moodle/local/ustar/'
    before = next(iter(manifest['before'].values()))
    after = dict(manifest['after'])
    paths = subprocess.check_output(['git', '-C', repo, 'diff', '--name-only', prior, target, '--', prefix]).decode().splitlines()
    for path in paths:
        after[path.removeprefix(prefix)] = engine.sha(git_file(repo, target, path))

    def tables(ref):
        indexes = {}
        for table in ET.fromstring(git_file(repo, ref, prefix + 'db/install.xml')).findall('.//TABLE'):
            table.tail = None
            indexes[table.get('NAME')] = ET.tostring(table)
        return indexes

    old, new = tables(prior), tables(target)
    engine.require(set(new) - set(old) == {'local_ustar_chat_message'}
                   and all(new.get(name) == old[name] for name in old), 'unexpected_schema_change')
    engine.require(b'= 2026112800;' in git_file(repo, target, prefix + 'version.php'), 'version_mismatch')
    manifest.update(target=target, profiles_source=manifest['after'], after=after, local_ustar=2026112800)
    marker = b"\nif __name__ == '__main__':"
    engine.require(operator.count(marker) == 1, 'invalid_frozen_entrypoint')
    baseline_marker = b"'baseline_commit': BASELINE,"
    engine.require(operator.count(baseline_marker) == 1, 'invalid_frozen_baseline_output')
    operator = operator.replace(baseline_marker, b"'baseline_commit': PROFILES,")
    operator = operator.replace(marker, b'\n' + profile + b'\n' + marker)
    compile(operator, '<messenger>', 'exec')
    files = {'INSTALL.json': engine.canonical(manifest), 'update.py': operator}
    existing_directories = {Path(name).parent for name in manifest['profiles_source']}
    for name in engine.changes(before, after):
        engine.require(Path(name).parent in existing_directories, 'new_directory_unsupported')
        raw = git_file(repo, target, prefix + name)
        if name.endswith('.php'):
            subprocess.run(['php', '-l'], input=raw, stdout=subprocess.DEVNULL, check=True)
        files['payload/' + name] = raw
    files['SHA256SUMS'] = ''.join(f'{engine.sha(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    output.mkdir(parents=True, exist_ok=True)
    archive = output / f'ustar-messenger-{target[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': hashlib.sha256(archive.read_bytes()).hexdigest(),
            'application_commit': target, 'baseline_commit': prior, 'payload_files': len(files) - 3}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], args.output), sort_keys=True))
