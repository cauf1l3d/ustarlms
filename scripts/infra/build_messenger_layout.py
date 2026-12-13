#!/usr/bin/env python3
"""Build the Messenger layout archive over the verified Messenger source."""

import argparse
import ast
import json
from pathlib import Path
import subprocess
import tarfile
import tempfile

from build_connect_broadcast_release import assemble, git_file
from build_messenger import build as build_messenger
import connect_team_release as engine


def build(repo, output, *, target_override=None):
    version = 2026112901 if target_override else 2026112900
    label = 'messenger-review' if target_override else 'messenger-layout'
    profile = (repo / 'scripts/infra/messenger_layout_profile.py').read_bytes()
    if target_override:
        for original, replacement in (
            (b"TARGET = 'ba8b217caa36e74c6ae7879450ad26f4d7f22581'", f"TARGET = '{target_override}'".encode()),
            (b'BEFORE, AFTER = 2026112800, 2026112900', f'BEFORE, AFTER = 2026112800, {version}'.encode()),
            (b'/var/lib/ustar-messenger-layout-20261129', b'/var/lib/ustar-messenger-review-20261129'),
        ):
            engine.require(profile.count(original) == 1, 'unexpected_layout_profile')
            profile = profile.replace(original, replacement)
    settings = {node.targets[0].id: node.value for node in ast.parse(profile).body
                if isinstance(node, ast.Assign) and isinstance(node.targets[0], ast.Name)}
    target = ast.literal_eval(settings['TARGET'])
    previous_manifest_hash = ast.literal_eval(settings['MESSENGER_MANIFEST'])
    with tempfile.TemporaryDirectory(prefix='ustar-messenger-layout-') as directory:
        previous = build_messenger(repo, Path(directory))
        engine.require(previous['sha256'] == '893c1c9c9c26c569e8a63a29d2f566864ca8c00768811b7acc63c7578e3fe046',
                       'frozen_messenger_archive_changed')
        with tarfile.open(previous['archive']) as archive:
            previous_manifest = archive.extractfile('INSTALL.json').read()
            engine.require(engine.sha(previous_manifest) == previous_manifest_hash, 'frozen_messenger_manifest_changed')
            original = json.loads(previous_manifest)
            operator = archive.extractfile('update.py').read()

    prior = original['target']
    subprocess.run(['git', '-C', repo, 'merge-base', '--is-ancestor', prior, target], check=True)
    subprocess.run(['git', '-C', repo, 'diff', '--quiet', prior, target, '--', 'moodle/theme', 'connect-worker'], check=True)
    prefix = 'moodle/local/ustar/'
    schema = prefix + 'db/install.xml'
    engine.require(git_file(repo, prior, schema) == git_file(repo, target, schema), 'unexpected_schema_change')
    engine.require(f'= {version};'.encode() in git_file(repo, target, prefix + 'version.php'), 'version_mismatch')
    before = original['after']
    after = dict(before)
    payload = {}
    paths = subprocess.check_output(['git', '-C', repo, 'diff', '--name-only', prior, target, '--', prefix]).decode().splitlines()
    for path in paths:
        name = path.removeprefix(prefix)
        engine.require(name in before or (target_override and name in {
            'classes/chat_access_exception.php', 'templates/chat_inbox.mustache'}), 'unexpected_messenger_file')
        raw = git_file(repo, target, path)
        if name.endswith('.php'):
            subprocess.run(['php', '-l'], input=raw, stdout=subprocess.DEVNULL, check=True)
        after[name] = engine.sha(raw)
        payload['payload/' + name] = raw

    manifest = {key: original[key] for key in ('schema', 'theme', 'theme_ustar', 'worker_before', 'worker_identity')}
    manifest.update(target=target, before={original['worker_before']: before}, after=after, local_ustar=version)
    marker = b"\nif __name__ == '__main__':"
    for old, new in (
        (b"'baseline_commit': PROFILES,", b"'baseline_commit': MESSENGER,"),
        (b'result.update(schema_changed=True, worker_changed=False)', b'result.update(schema_changed=False, worker_changed=False)'),
        (marker, b'\n' + profile + b'\n' + marker),
    ):
        engine.require(operator.count(old) == 1, 'invalid_frozen_messenger_entrypoint')
        operator = operator.replace(old, new)
    compile(operator, '<messenger-layout>', 'exec')

    files = {'INSTALL.json': engine.canonical(manifest), 'update.py': operator, **payload}
    files['SHA256SUMS'] = ''.join(f'{engine.sha(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    output.mkdir(parents=True, exist_ok=True)
    archive = output / f'ustar-{label}-{target[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': engine.sha(archive.read_bytes()),
            'application_commit': target, 'baseline_commit': prior, 'payload_files': len(payload)}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], args.output), sort_keys=True))
