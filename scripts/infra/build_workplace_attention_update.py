#!/usr/bin/env python3
"""Build the Workplace navigation archive from two supported Git baselines."""

import argparse
import json
from pathlib import Path
import subprocess

from build_connect_broadcast_release import assemble, git_file
from route_scorm_patch import Patch, digest, require
from workplace_attention_update import BASELINES, ENGINE, PRESERVED, runtime


def build(repo, ref, out, php):
    target = subprocess.check_output(['git', 'rev-parse', '--verify', ref + '^{commit}'],
                                     cwd=repo, text=True).strip()
    new = {}
    added = {}
    for base in BASELINES:
        subprocess.run(['git', 'merge-base', '--is-ancestor', base, target], cwd=repo, check=True)
        diff = subprocess.check_output(['git', 'diff', '--name-status', '--no-renames', base, target,
                                       '--', 'moodle'], cwd=repo, text=True).splitlines()
        added[base] = set()
        for line in diff:
            status, source = line.split('\t', 1)
            path = source.removeprefix('moodle/')
            if path.startswith('local/ustar/tests/'):
                continue
            suffix = Path(path).suffix
            require(status in {'M', 'A'} and path.startswith(('local/ustar/', 'theme/ustar/'))
                    and suffix in {'.php', '.js', '.css', '.scss', '.mustache'}
                    and path not in PRESERVED and '/db/' not in path, 'unexpected_runtime_source_delta')
            if status == 'A':
                added[base].add(path)
            new[path] = git_file(repo, target, source)
    require(new, 'empty_source_delta')

    content, files = {}, {}
    for index, (path, raw) in enumerate(sorted(new.items()), start=1):
        suffix = Path(path).suffix
        if suffix in {'.php', '.js'}:
            command = [php, '-n', '-l'] if suffix == '.php' else ['node', '--check']
            subprocess.run(command, input=raw, stdout=subprocess.DEVNULL, check=True, timeout=30)
        content[path] = member = f'source-{index:02d}{suffix}'
        files[member] = raw

    after = {path: Patch.image(raw) for path, raw in new.items()}
    after.update({path: Patch.image(git_file(repo, target, 'moodle/' + path)) for path in PRESERVED})
    before = {base: {path: Patch.image(git_file(repo, base, 'moodle/' + path))
                    for path in after if path not in added[base]} for base in BASELINES}
    files.update({'update.py': git_file(repo, target, 'scripts/infra/workplace_attention_update.py'),
                  ENGINE: git_file(repo, target, 'scripts/infra/' + ENGINE),
                  'README.md': git_file(repo, target, 'docs/WORKPLACE_ATTENTION_INSTALL_RU.md')})
    require(files['update.py'] == Path(__file__).with_name('workplace_attention_update.py').read_bytes(), 'operator_not_committed')

    manifest = {'schema': 1, 'application_commit': target, 'baselines': before, 'after': after, 'content': content}
    for base in BASELINES:
        engine, _, operator = runtime(manifest, files, base)
        operator(Path('/'), None)
    files['INSTALL.json'] = (json.dumps(manifest, sort_keys=True, indent=2) + '\n').encode()
    files['SHA256SUMS'] = ''.join(f'{digest(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    out.mkdir(parents=True, exist_ok=True)
    archive = out / f'ustar-workplace-attention-{target[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': digest(archive.read_bytes()), 'target': target, 'files': len(content)}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--ref', default='HEAD')
    parser.add_argument('--output', required=True, type=Path)
    parser.add_argument('--php', default='php')
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], args.ref, args.output, args.php), sort_keys=True))
