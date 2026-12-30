#!/usr/bin/env python3
"""Build the Messenger follow-up from exact source and the frozen 3002 package."""

import argparse
import json
from pathlib import Path
import subprocess
import tarfile

from build_connect_broadcast_release import assemble, git_file
from build_messenger_polish import CALENDAR, PREFIX, engine

POLISH = 'db182c2c8a5fc2733080235eead430289e41531d'
POLISH_SHA256 = 'b294f93b48e77975e7924db1596ffdb8e31b255133431942383edbdb07e1ea6f'
VERSION = 2026113003
LEARNING_TASKS = 'classes/learning_tasks.php'


def build(repo, output, predecessor, ref):
    target = subprocess.check_output(['git', '-C', repo, 'rev-parse', '--verify', ref + '^{commit}']).decode().strip()
    subprocess.run(['git', '-C', repo, 'merge-base', '--is-ancestor', POLISH, target], check=True)
    engine.require(engine.sha(predecessor.read_bytes()) == POLISH_SHA256, 'unexpected_messenger_archive')
    with tarfile.open(predecessor) as archive:
        raw_manifest = archive.extractfile('INSTALL.json').read()
        operator = archive.extractfile('update.py').read()
    issued = json.loads(raw_manifest)
    engine.require(issued['target'] == POLISH and issued['local_ustar'] == 2026113002, 'unexpected_messenger_version')
    paths = subprocess.check_output(['git', '-C', repo, 'diff', '--name-only', POLISH, target, '--', PREFIX]).decode().splitlines()
    delta = {path.removeprefix(PREFIX) for path in paths if not path.startswith(PREFIX + 'tests/')}
    engine.require(delta == {LEARNING_TASKS, 'messages.php', 'version.php'}, 'unexpected_qualification_delta')

    learning = engine.sha(git_file(repo, CALENDAR, PREFIX + LEARNING_TASKS))
    engine.require(learning == engine.sha(git_file(repo, POLISH, PREFIX + LEARNING_TASKS)), 'learning_baseline_mismatch')
    previous = issued['after'] | {LEARNING_TASKS: learning}
    before = issued['before'][issued['worker_before']] | {LEARNING_TASKS: learning}
    after, payload = {}, {}
    for name in sorted(previous):
        raw = git_file(repo, target, PREFIX + name)
        if name.endswith('.php'):
            subprocess.run(['php', '-l'], input=raw, stdout=subprocess.DEVNULL, check=True)
        after[name] = engine.sha(raw)
        payload['payload/' + name] = raw
    engine.require({name for name in previous if previous[name] != after[name]} == delta
                   and f'= {VERSION};'.encode() in payload['payload/version.php'], 'qualified_source_mismatch')

    manifest = {key: issued[key] for key in ('schema', 'theme', 'theme_ustar', 'worker_before', 'worker_identity')}
    manifest.update(target=target, before={issued['worker_before']: before}, after=after, local_ustar=VERSION)
    profile = git_file(repo, target, 'scripts/infra/messenger_qualified_profile.py')
    replacements = {'@POLISH_MANIFEST@': engine.sha(raw_manifest), '@POLISH_INDEX@': repr(previous),
                    '@LEARNING_BASELINE@': learning, '@QUALIFIED_TARGET@': target}
    for marker, value in replacements.items():
        profile = profile.replace(marker.encode(), value.encode())
    entry = b"\nif __name__ == '__main__':"
    for old, new in (
        (b"'baseline_commit': CALENDAR_TARGET,", b"'supported_versions': [2026113001, 2026113002],"),
        (entry, b'\n' + profile + b'\n' + entry),
    ):
        engine.require(operator.count(old) == 1, 'unexpected_messenger_operator')
        operator = operator.replace(old, new)
    compile(operator, '<messenger-qualified>', 'exec')
    files = {'INSTALL.json': engine.canonical(manifest), 'update.py': operator, **payload}
    files['SHA256SUMS'] = ''.join(f'{engine.sha(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    output.mkdir(parents=True, exist_ok=True)
    archive = output / f'ustar-messenger-qualified-{target[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': engine.sha(archive.read_bytes()), 'target': target, 'payload_files': len(payload)}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--previous', type=Path, required=True)
    parser.add_argument('--ref', default='HEAD')
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], args.output, args.previous, args.ref)))
