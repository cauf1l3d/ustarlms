#!/usr/bin/env python3
"""Build the Feed UX release from exact Git objects."""

import argparse
import json
from pathlib import Path
import subprocess

from build_connect_broadcast_release import assemble, git_file
from feed_ux_update import BASELINE, ENGINE, PRESERVED, runtime
from route_scorm_patch import Patch, digest, require


def build(repo, ref, out, php):
    target = subprocess.check_output(['git', 'rev-parse', '--verify', ref + '^{commit}'],
                                     cwd=repo, text=True).strip()
    subprocess.run(['git', 'merge-base', '--is-ancestor', BASELINE, target], cwd=repo, check=True)
    changes = subprocess.check_output(['git', 'diff', '--name-status', '--no-renames', BASELINE, target,
                                      '--', 'moodle'], cwd=repo, text=True).splitlines()
    payload, content = {}, {}
    before = {path: Patch.image(git_file(repo, BASELINE, 'moodle/' + path)) for path in PRESERVED}
    after = {path: Patch.image(git_file(repo, target, 'moodle/' + path)) for path in PRESERVED}
    for line in changes:
        status, source = line.split('\t', 1)
        path = source.removeprefix('moodle/')
        if path.startswith('local/ustar/tests/'):
            continue
        suffix = Path(path).suffix
        require(status in {'M', 'A'} and path.startswith(('local/ustar/', 'theme/ustar/'))
                and suffix in {'.php', '.js', '.css', '.scss', '.mustache'}
                and path not in PRESERVED and '/db/' not in path, 'unexpected_runtime_source_delta')
        raw = git_file(repo, target, source)
        if suffix in {'.php', '.js'}:
            command = [php, '-n', '-l'] if suffix == '.php' else ['node', '--check']
            subprocess.run(command, input=raw, stdout=subprocess.DEVNULL, check=True, timeout=30)
        if status == 'M':
            before[path] = Patch.image(git_file(repo, BASELINE, source))
        member = content[path] = f'source-{len(content) + 1:02d}{suffix}'
        payload[member] = raw
        after[path] = Patch.image(raw)
    files = {'update.py': git_file(repo, target, 'scripts/infra/feed_ux_update.py'),
             ENGINE: git_file(repo, target, 'scripts/infra/' + ENGINE),
             'README.md': git_file(repo, target, 'docs/FEED_UX_INSTALL_RU.md'), **payload}
    require(files['update.py'] == Path(__file__).with_name('feed_ux_update.py').read_bytes(), 'operator_not_committed')
    manifest = {'schema': 1, 'baseline_commit': BASELINE, 'application_commit': target,
                'before': before, 'after': after, 'content': content}
    engine, _, operator = runtime(manifest, files)
    operator(Path('/'), None)
    files['INSTALL.json'] = (json.dumps(manifest, sort_keys=True, indent=2) + '\n').encode()
    files['SHA256SUMS'] = ''.join(f'{digest(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    out.mkdir(parents=True, exist_ok=True)
    archive = out / f'ustar-feed-ux-{target[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': digest(archive.read_bytes()), 'target': target, 'files': len(content)}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--ref', default='HEAD')
    parser.add_argument('--output', required=True, type=Path)
    parser.add_argument('--php', default='php')
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], args.ref, args.output, args.php), sort_keys=True))
