#!/usr/bin/env python3
"""Build a Workplace planning upgrade over the issued Messenger 0100 package."""

import argparse
import json
from pathlib import Path
import subprocess
import tarfile

from build_connect_broadcast_release import assemble, git_file
import connect_team_release as engine

PREVIOUS = '5f268e673077a4ebefc9de9dc38fde23bfee6848'
PREVIOUS_SHA256 = '98cc0f1fc8bd36a4ff646e56effa08ab49a1e3f96b5f5f97f1555b53498333d9'
BRIEFING = '8ecae8b65c077100199e6e67c2fc450d5e0eaaec'
BRIEFING_PATHS = {'classes/briefing/page.php', 'styles/task_workspace.css', 'task_workspace.php'}
BEFORE, AFTER = 2026120100, 2026120300
PREFIX = 'moodle/local/ustar/'


def build(repo, output, previous, ref):
    target = subprocess.check_output(['git', '-C', repo, 'rev-parse', '--verify', ref + '^{commit}']).decode().strip()
    subprocess.run(['git', '-C', repo, 'merge-base', '--is-ancestor', BRIEFING, target], check=True)
    engine.require(engine.sha(previous.read_bytes()) == PREVIOUS_SHA256, 'unexpected_messenger_0100_archive')
    with tarfile.open(previous) as archive:
        raw_manifest = archive.extractfile('INSTALL.json').read()
        operator = archive.extractfile('update.py').read()
    issued = json.loads(raw_manifest)
    engine.require(issued['target'] == PREVIOUS and issued['local_ustar'] == BEFORE, 'unexpected_messenger_0100_manifest')
    flags = ['git', '-C', repo, 'diff', '--name-status', '--no-renames', PREVIOUS, target, '--', PREFIX]
    changes = [row.split('\t', 1) for row in subprocess.check_output(flags).decode().splitlines()]
    before = dict(issued['after'])
    for name, digest in before.items():
        engine.require(engine.sha(git_file(repo, PREVIOUS, PREFIX + name)) == digest, 'messenger_0100_source_drift')
    after, payload = dict(before), {}
    for status, path in changes:
        name = path.removeprefix(PREFIX)
        if name.startswith('tests/'):
            continue
        engine.require(status in {'A', 'M'} and engine.path_name(name), 'unsupported_planning_change')
        if status == 'M':
            before[name] = engine.sha(git_file(repo, PREVIOUS, path))
        raw = git_file(repo, target, path)
        if name.endswith('.php'):
            subprocess.run(['php', '-l'], input=raw, stdout=subprocess.DEVNULL, check=True)
        after[name] = engine.sha(raw)
        payload['payload/' + name] = raw
    engine.require(set('payload/' + name for name in engine.changes(before, after)) == payload.keys()
                   and f'= {AFTER};'.encode() in payload['payload/version.php'], 'planning_source_mismatch')
    briefing = {name: engine.sha(git_file(repo, BRIEFING, PREFIX + name)) for name in sorted(BRIEFING_PATHS)}
    engine.require(all(name in before and briefing[name] not in {before[name], after[name]} for name in briefing)
                   and set(engine.changes(before | briefing, after)) == set(engine.changes(before, after)), 'unexpected_briefing_delta')

    manifest = {key: issued[key] for key in ('schema', 'theme', 'theme_ustar', 'worker_before', 'worker_identity')}
    manifest.update(target=target, before={issued['worker_before']: before}, after=after, local_ustar=AFTER)
    profile = git_file(repo, target, 'scripts/infra/workplace_planning_profile.py')
    for marker, value in {
        '@PREVIOUS_MANIFEST@': engine.sha(raw_manifest), '@BRIEFING_TARGET@': BRIEFING,
        '@BRIEFING_DELTA@': json.dumps(briefing, sort_keys=True), '@PLANNING_TARGET@': target,
    }.items():
        engine.require(profile.count(marker.encode()) == 1, 'unexpected_planning_profile')
        profile = profile.replace(marker.encode(), value.encode())

    entry = b"\nif __name__ == '__main__':"
    for old, new in (
        (b"'supported_versions': [2026113003],", b"'supported_versions': [2026120100],"),
        (b'result.update(schema_changed=False, worker_changed=False)', b'result.update(schema_changed=True, worker_changed=False)'),
        (entry, b'\n' + profile + b'\n' + entry),
    ):
        engine.require(operator.count(old) == 1, 'unexpected_messenger_0100_operator')
        operator = operator.replace(old, new)
    compile(operator, '<workplace-planning>', 'exec')
    files = {'INSTALL.json': engine.canonical(manifest), 'update.py': operator, **payload}
    files['SHA256SUMS'] = ''.join(f'{engine.sha(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    output.mkdir(parents=True, exist_ok=True)
    archive = output / f'ustar-workplace-planning-{target[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': engine.sha(archive.read_bytes()), 'target': target, 'payload_files': len(payload)}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--previous', type=Path, required=True)
    parser.add_argument('--ref', default='HEAD')
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], args.output, args.previous, args.ref)))
