#!/usr/bin/env python3
"""Build the Messenger search and composer update over the issued 3003 archive."""

import argparse
import json
from pathlib import Path
import subprocess
import tarfile

from build_connect_broadcast_release import assemble, git_file
from build_messenger_polish import PREFIX, engine

PREVIOUS = 'fe04384ed77be380bff1cf68f3e6bf3ca66ec596'
PREVIOUS_SHA256 = 'bfe57ed18710b387221d9f3d0d1949d9ecd4d2608f1c4fe6cb2ef0ea389b9cb0'
VERSION = 2026120100
NEW = 'templates/chat_search_results.mustache'
PATHS = {
    'classes/chat_history.php', 'classes/communication.php', 'messages.js', 'messages.php', 'styles/workchat.css',
    'templates/chat_inbox.mustache', 'templates/messages.mustache', 'templates/messages_thread.mustache', 'version.php', NEW,
}


def build(repo, output, previous, ref):
    target = subprocess.check_output(['git', '-C', repo, 'rev-parse', '--verify', ref + '^{commit}']).decode().strip()
    subprocess.run(['git', '-C', repo, 'merge-base', '--is-ancestor', PREVIOUS, target], check=True)
    engine.require(engine.sha(previous.read_bytes()) == PREVIOUS_SHA256, 'unexpected_messenger_3003_archive')
    with tarfile.open(previous) as archive:
        raw_manifest = archive.extractfile('INSTALL.json').read()
        operator = archive.extractfile('update.py').read()
    issued = json.loads(raw_manifest)
    engine.require(issued['target'] == PREVIOUS and issued['local_ustar'] == 2026113003, 'unexpected_messenger_3003_manifest')
    paths = subprocess.check_output(['git', '-C', repo, 'diff', '--name-only', PREVIOUS, target, '--', PREFIX]).decode().splitlines()
    delta = {path.removeprefix(PREFIX) for path in paths if not path.startswith(PREFIX + 'tests/')}
    before = issued['after']
    engine.require(delta == PATHS and delta - set(before) == {NEW}, 'unexpected_search_delta')
    after, payload = dict(before), {}
    for name in sorted(delta):
        raw = git_file(repo, target, PREFIX + name)
        if name.endswith('.php'):
            subprocess.run(['php', '-l'], input=raw, stdout=subprocess.DEVNULL, check=True)
        after[name] = engine.sha(raw)
        payload['payload/' + name] = raw
    engine.require(set(engine.changes(before, after)) == delta and f'= {VERSION};'.encode() in payload['payload/version.php'],
                   'search_source_mismatch')

    manifest = {key: issued[key] for key in ('schema', 'theme', 'theme_ustar', 'worker_before', 'worker_identity')}
    manifest.update(target=target, before={issued['worker_before']: before}, after=after, local_ustar=VERSION)
    profile = git_file(repo, target, 'scripts/infra/messenger_search_profile.py')
    profile = profile.replace(b'@QUALIFIED_MANIFEST@', engine.sha(raw_manifest).encode())
    profile = profile.replace(b'@SEARCH_TARGET@', target.encode())
    entry = b"\nif __name__ == '__main__':"
    for old, new in (
        (b"'supported_versions': [2026113001, 2026113002],", b"'supported_versions': [2026113003],"),
        (entry, b'\n' + profile + b'\n' + entry),
    ):
        engine.require(operator.count(old) == 1, 'unexpected_messenger_3003_operator')
        operator = operator.replace(old, new)
    compile(operator, '<messenger-search>', 'exec')
    files = {'INSTALL.json': engine.canonical(manifest), 'update.py': operator, **payload}
    files['SHA256SUMS'] = ''.join(f'{engine.sha(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    output.mkdir(parents=True, exist_ok=True)
    archive = output / f'ustar-messenger-search-{target[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': engine.sha(archive.read_bytes()), 'target': target, 'payload_files': len(payload)}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--previous', type=Path, required=True)
    parser.add_argument('--ref', default='HEAD')
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], args.output, args.previous, args.ref)))
