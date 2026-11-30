#!/usr/bin/env python3
"""Assemble a cumulative calendar update from the issued Workplace archive and a source commit."""

import argparse
import json
from pathlib import Path
import re
import subprocess
import tarfile

from build_connect_broadcast_release import assemble, git_file
import connect_team_release as engine

ORIGINAL_SHA256 = '79c68dbe66518a5e7dd8e6845b82a24fb07251cb4ce4065438dde5ac2df15a72'
ORIGINAL = 'ae06ffa8a22e68ab00bc553193faa8f6cb27fa70'
BASES = (2026112901, 2026113000)
AFTER = 2026113001
PATHS = {
    'classes/briefing/meetings.php',
    'classes/task_workspace/agenda.php',
    'classes/task_workspace/page.php',
    'classes/task_workspace/service.php',
    'styles/task_workspace.css',
    'task_workspace.php',
    'version.php',
}


def build(repo, output, previous, ref, application=None):
    target = subprocess.check_output(['git', '-C', repo, 'rev-parse', '--verify', ref + '^{commit}']).decode().strip()
    application = application or target
    engine.require(re.fullmatch('[a-f0-9]{40}', application) is not None, 'invalid_application_commit')
    engine.require(engine.sha(previous.read_bytes()) == ORIGINAL_SHA256, 'unexpected_initial_archive')
    with tarfile.open(previous) as archive:
        original_manifest = archive.extractfile('INSTALL.json').read()
        operator = archive.extractfile('update.py').read()
    manifest = json.loads(original_manifest)
    engine.require(manifest['target'] == ORIGINAL and manifest['local_ustar'] == BASES[1], 'unexpected_initial_release')
    initial = manifest['after'].copy()
    payload = {}
    changed = set()
    for name in initial:
        raw = git_file(repo, target, 'moodle/local/ustar/' + name)
        actual = engine.sha(raw)
        if actual != initial[name]:
            changed.add(name)
        if name.endswith('.php'):
            subprocess.run(['php', '-l'], input=raw, stdout=subprocess.DEVNULL, check=True)
        payload['payload/' + name] = raw
        manifest['after'][name] = actual
    engine.require(changed == PATHS and f'= {AFTER};'.encode() in payload['payload/version.php'],
                   'unexpected_calendar_delta')
    manifest.update(target=application, local_ustar=AFTER)

    profile = git_file(repo, target, 'scripts/infra/workplace_calendar_revision.py')
    for mark, value in {
        '@WORKPLACE_TARGET@': ORIGINAL,
        '@WORKPLACE_MANIFEST@': engine.sha(original_manifest),
        '@WORKPLACE_INDEX@': repr(initial),
        '@CALENDAR_TARGET@': application,
    }.items():
        profile = profile.replace(mark.encode(), value.encode())

    entry = b"\nif __name__ == '__main__':"
    for old, new in (
        (b'BEFORE, AFTER = 2026112901, 2026113000', b'BEFORE, AFTER = 2026112901, 2026113001'),
        (b"status['local_ustar'] != AFTER or all(checks)", b"status['local_ustar'] not in (2026113000, AFTER) or all(checks)"),
        (b"status['local_ustar'] != BEFORE or not any(checks)", b"status['local_ustar'] != 2026112901 or not any(checks)"),
        (b"'baseline_commit': REVIEWED_MESSENGER,", b"'supported_versions': sorted(WORKPLACE_BASE_VERSIONS.values()),"),
        (b'result.update(schema_changed=True, worker_changed=False)',
         b"result.update(schema_changed=result.get('baseline_version', 2026112901) == 2026112901, worker_changed=False)"),
        (entry, b'\n' + profile + b'\n' + entry),
    ):
        engine.require(operator.count(old) == 1, 'unexpected_initial_operator')
        operator = operator.replace(old, new)
    old_owner_check = b"st_uid == 0 and"
    engine.require(operator.count(old_owner_check) == 2, 'unexpected_initial_owner_guard')
    operator = operator.replace(old_owner_check, b"st_uid == os.geteuid() and")
    compile(operator, '<workplace-calendar>', 'exec')
    files = {'INSTALL.json': engine.canonical(manifest), 'update.py': operator, **payload}
    files['SHA256SUMS'] = ''.join(f'{engine.sha(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    output.mkdir(parents=True, exist_ok=True)
    archive = output / f'ustar-workplace-calendar-{application[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': engine.sha(archive.read_bytes()), 'application_commit': application,
            'supported_versions': BASES, 'payload_files': len(payload)}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', required=True, type=Path)
    parser.add_argument('--previous', required=True, type=Path)
    parser.add_argument('--ref', default='HEAD')
    parser.add_argument('--application')
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], args.output, args.previous, args.ref, args.application)))
