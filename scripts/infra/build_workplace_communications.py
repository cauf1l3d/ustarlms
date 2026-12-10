#!/usr/bin/env python3
"""Build the versioned Workplace installer from Git and the issued directory overlay."""

import argparse
import json
from pathlib import Path
import subprocess
import tarfile

from build_connect_broadcast_release import assemble, git_file
from route_scorm_patch import Patch, digest, require
from workplace_communications_update import AFTER, runtime


REVIEW = '463b72a482aebdf90416e481f4024bc5502e809b'
DIRECTORY = '0f41521e0d9583ffb89dafe1740aad4722e9d445'
DIRECTORY_SHA = '09a0fbe1262bfbf9c1f0f2310e9e62f6d262c2b4bc42fe293b74414702584fa8'
INFRA = 'scripts/infra/'
OPERATOR = 'workplace_communications_update.py'
RUNBOOK = 'docs/WORKPLACE_COMMUNICATIONS_INSTALL_RU.md'
PRESERVED = {'theme/ustar/version.php', 'local/ustar/db/events.php', 'local/ustar/app_worker.php',
             'local/ustar/app_worker.js', 'local/ustar/classes/task/send_webpush.php', 'local/ustar/webpush.php'}


def directory_images(archive):
    require(digest(archive.read_bytes()) == DIRECTORY_SHA, 'unexpected_directory_archive')
    with tarfile.open(archive, 'r:gz') as package:
        issued = json.load(package.extractfile('INSTALL.json'))
        require(issued['application_commit'] == DIRECTORY and REVIEW in issued['before'], 'unexpected_directory_baseline')
        require(set(issued['content']) == set(issued['after']) == set(issued['before'][REVIEW]), 'unexpected_directory_scope')
        for path, member in issued['content'].items():
            info = package.getmember(member)
            require(info.isfile() and Patch.image(package.extractfile(info).read()) == issued['after'][path],
                    'directory_payload_mismatch')
    return issued['before'][REVIEW], issued['after']


def build(repo, ref, out, directory, php):
    target = subprocess.check_output(['git', 'rev-parse', '--verify', ref + '^{commit}'], cwd=repo, text=True).strip()
    subprocess.run(['git', 'merge-base', '--is-ancestor', REVIEW, target], cwd=repo, check=True)
    changes = subprocess.check_output(['git', 'diff', '--name-status', '--no-renames', REVIEW, target, '--', 'moodle'],
                                      cwd=repo, text=True).splitlines()
    issued_before, issued_after = directory_images(directory)
    review_images = {path: Patch.image(git_file(repo, REVIEW, 'moodle/' + path))
                     for path in set(issued_before) | PRESERVED}
    require(all(review_images[path] == image for path, image in issued_before.items()), 'review_source_mismatch')
    after, content, payload = {}, {}, {}
    for number, line in enumerate(changes, 1):
        status, source = line.split('\t', 1)
        path = source.removeprefix('moodle/')
        if path.startswith('local/ustar/tests/'):
            continue
        require(status in {'A', 'M'} and path.startswith(('local/ustar/', 'theme/ustar/')),
                'unexpected_runtime_source_delta')
        if status == 'M':
            review_images[path] = Patch.image(git_file(repo, REVIEW, source))
        raw = git_file(repo, target, source)
        if path.endswith(('.php', '.js')):
            command = [php, '-n', '-l'] if path.endswith('.php') else ['node', '--check']
            subprocess.run(command, input=raw, stdout=subprocess.DEVNULL, check=True, timeout=30)
        member = content[path] = f'source-{number:02d}{Path(path).suffix}'
        payload[member] = raw
        after[path] = Patch.image(raw)
    for path in set(review_images) - set(after):
        raw = git_file(repo, target, 'moodle/' + path)
        require(Patch.image(raw) == review_images[path] == issued_after.get(path, review_images[path]),
                'changed_source_missing_from_overlay')
        after[path] = review_images[path]
    require(f'= {AFTER};'.encode() in payload[content['local/ustar/version.php']], 'unexpected_application_version')
    files = {'update.py': git_file(repo, target, INFRA + OPERATOR), 'README.md': git_file(repo, target, RUNBOOK),
             **{name: git_file(repo, target, INFRA + name)
                for name in ('route_scorm_patch.py', 'connect_team_release.py')}, **payload}
    require(files['update.py'] == Path(__file__).with_name(OPERATOR).read_bytes(), 'operator_not_committed')
    bundle = {'application_commit': target, 'before': {REVIEW: review_images, DIRECTORY: review_images | issued_after},
              'after': after, 'content': content}
    for baseline in bundle['before']:
        engine, _, Update = runtime(bundle, files, baseline)
        Update(Path('/'), None)
    files['INSTALL.json'] = (json.dumps(bundle, sort_keys=True, indent=2) + '\n').encode()
    files['SHA256SUMS'] = ''.join(f'{digest(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    out.mkdir(parents=True, exist_ok=True)
    archive = out / f'ustar-workplace-communications-{target[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': digest(archive.read_bytes()), 'target': target, 'files': len(content)}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--ref', default='HEAD')
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--directory-archive', type=Path, required=True)
    parser.add_argument('--php', default='php')
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], args.ref, args.output, args.directory_archive, args.php)))
