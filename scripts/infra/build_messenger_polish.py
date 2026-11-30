#!/usr/bin/env python3
"""Assemble the Messenger updates over the issued Workplace calendar archive."""

import argparse
import json
from pathlib import Path
import re
import subprocess
import tarfile

from build_connect_broadcast_release import assemble, git_file
import connect_team_release as engine

CALENDAR = 'd52d23503b748ee438b7ffe6a074b333e512cf52'
CALENDAR_SHA256 = 'a63e981c9a02722a1121cdb728a1a328520c98a2f9bfbd888e185094110f3157'
PREVIOUS_MESSENGER_REFS = (
    '9b749c0eee3f4a097c1869773e14826a05e582d1',
    '72171266b8a5c92e32504c53d140ead25ed7d4bf',
    '9e9dad2809272f3203ebb75443a763a6d854cb87',
)
VERSION = 2026113002
PREFIX = 'moodle/local/ustar/'
NEW = {'classes/chat_lists.php', 'classes/chat_receipt_view.php'}
MOBILE = {'classes/communication.php', 'messages.js', 'styles/workchat.css', 'templates/messages.mustache'}


def build(repo, output, previous, ref, baseline, application=None):
    target = subprocess.check_output(['git', '-C', repo, 'rev-parse', '--verify', ref + '^{commit}']).decode().strip()
    application = application or target
    engine.require(re.fullmatch('[a-f0-9]{40}', application) is not None, 'invalid_application_commit')
    engine.require(engine.sha(previous.read_bytes()) == CALENDAR_SHA256, 'unexpected_calendar_archive')
    with tarfile.open(previous) as archive:
        raw_manifest = archive.extractfile('INSTALL.json').read()
        operator = archive.extractfile('update.py').read()
    issued = json.loads(raw_manifest)
    engine.require(issued['target'] == CALENDAR and issued['local_ustar'] == 2026113001, 'unexpected_calendar_release')

    paths = subprocess.check_output(['git', '-C', repo, 'diff', '--name-only', baseline, target, '--', PREFIX]).decode().splitlines()
    names = sorted(path.removeprefix(PREFIX) for path in paths if not path.startswith(PREFIX + 'tests/'))
    engine.require(set(names) >= NEW | MOBILE | {'version.php'} and not any(name.startswith('db/') for name in names),
                   'unexpected_messenger_delta')
    before, after, payload = {}, {}, {}
    for name in names:
        engine.require(engine.path_name(name), 'unsafe_messenger_path')
        path = PREFIX + name
        if name not in NEW:
            before[name] = engine.sha(git_file(repo, baseline, path))
            if name in issued['after']:
                engine.require(before[name] == issued['after'][name], 'calendar_file_drift_in_baseline')
        raw = git_file(repo, target, path)
        if name.endswith('.php'):
            subprocess.run(['php', '-l'], input=raw, stdout=subprocess.DEVNULL, check=True)
        after[name] = engine.sha(raw)
        payload['payload/' + name] = raw
    engine.require(f'= {VERSION};'.encode() in payload['payload/version.php'], 'version_mismatch')
    variants = {}
    for source in PREVIOUS_MESSENGER_REFS:
        sha = subprocess.check_output(['git', '-C', repo, 'rev-parse', '--verify', source + '^{commit}']).decode().strip()
        other = {name: engine.sha(git_file(repo, sha, PREFIX + name)) for name in MOBILE}
        variants[sha] = before | other
    manifest = {key: issued[key] for key in ('schema', 'theme', 'theme_ustar', 'worker_before', 'worker_identity')}
    manifest.update(target=application, before={issued['worker_before']: before}, after=after, local_ustar=VERSION)
    profile = git_file(repo, target, 'scripts/infra/messenger_polish_profile.py')
    for marker, value in {
        '@PREDECESSOR_MANIFEST@': engine.sha(raw_manifest),
        '@MESSENGER_TARGET@': application,
        '@MESSENGER_BASES@': repr(variants),
    }.items():
        profile = profile.replace(marker.encode(), value.encode())

    entry = b"\nif __name__ == '__main__':"
    for old, new in (
        (b"'supported_versions': sorted(WORKPLACE_BASE_VERSIONS.values()),", b"'baseline_commit': CALENDAR_TARGET,"),
        (b"result.update(schema_changed=result.get('baseline_version', 2026112901) == 2026112901, worker_changed=False)",
         b"result.update(schema_changed=False, worker_changed=False)"),
        (entry, b'\n' + profile + b'\n' + entry),
    ):
        engine.require(operator.count(old) == 1, 'unexpected_calendar_operator')
        operator = operator.replace(old, new)
    compile(operator, '<messenger-polish>', 'exec')
    files = {'INSTALL.json': engine.canonical(manifest), 'update.py': operator, **payload}
    files['SHA256SUMS'] = ''.join(f'{engine.sha(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    output.mkdir(parents=True, exist_ok=True)
    archive = output / f'ustar-messenger-polish-{application[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': engine.sha(archive.read_bytes()), 'target': application, 'payload_files': len(payload)}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', required=True, type=Path)
    parser.add_argument('--previous', required=True, type=Path)
    parser.add_argument('--baseline', default=CALENDAR)
    parser.add_argument('--ref', default='HEAD')
    parser.add_argument('--application')
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], args.output, args.previous, args.ref, args.baseline, args.application)))
