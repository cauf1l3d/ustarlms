#!/usr/bin/env python3
"""Reproduce the Workplace review package from immutable Git sources."""

import argparse
import json
from pathlib import Path
import subprocess

from build_connect_broadcast_release import assemble, git_file
import workplace_review_delivery as delivery


INFRA = 'scripts/infra/'
BASELINE_RECEIPT = INFRA + 'workplace_review_43ae851d_baseline.json'
README = 'docs/WORKPLACE_REVIEW_20261207_INSTALL_RU.md'


def build(repo, ref, out, php):
    commit = subprocess.check_output(
        ['git', '-C', str(repo), 'rev-parse', '--verify', ref + '^{commit}'], text=True).strip()
    subprocess.run(['git', '-C', str(repo), 'diff', '--quiet', delivery.APPLICATION, commit, '--', 'moodle'],
                   check=True)
    if git_file(repo, commit, INFRA + 'workplace_review_delivery.py') != Path(delivery.__file__).read_bytes():
        raise ValueError('builder_installer_mismatch')
    baseline = json.loads(git_file(repo, commit, BASELINE_RECEIPT))
    if baseline['baseline_commit'] != delivery.BASELINE:
        raise ValueError('unexpected_baseline_commit')
    files = {
        'update.py': git_file(repo, commit, INFRA + 'workplace_review_delivery.py'),
        'README.md': git_file(repo, commit, README),
        delivery.RUNNER: git_file(repo, commit, INFRA + delivery.RUNNER),
        delivery.UNIT: git_file(repo, commit, INFRA + delivery.UNIT),
        delivery.ENGINE: git_file(repo, delivery.APPLICATION, INFRA + delivery.ENGINE),
    }

    before = baseline['images']
    manifest = {
        'schema': 1, 'baseline_commit': delivery.BASELINE, 'application_commit': delivery.APPLICATION,
        'tool_commit': commit, 'before': before, 'after': before.copy(),
    }
    engine = delivery.runtime(manifest, files)[0]
    for member, path in delivery.SOURCE.items():
        raw = files[member] = git_file(repo, delivery.APPLICATION, 'moodle/' + path)
        manifest['after'][path] = engine.Patch.image(raw)
        if path.endswith(('.php', '.js')):
            command = [php, '-n', '-l'] if path.endswith('.php') else ['node', '--check']
            subprocess.run(command, input=raw, stdout=subprocess.DEVNULL, check=True, timeout=30)
    for path in delivery.PRESERVED:
        if path != 'local/ustar/webpush-runtime.phar':
            engine.require(engine.Patch.image(git_file(repo, delivery.APPLICATION, 'moodle/' + path)) == before[path],
                           'preserved_git_source_changed:' + path)
    for member in ('update.py', delivery.RUNNER, delivery.ENGINE):
        compile(files[member], member, 'exec')
    delivery.runtime(manifest, files)[2](Path('/'), None)
    files['INSTALL.json'] = (json.dumps(manifest, sort_keys=True, indent=2) + '\n').encode()
    files['SHA256SUMS'] = ''.join(f'{engine.digest(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    out.mkdir(parents=True, exist_ok=True)
    archive = out / f'ustar-workplace-review-{delivery.APPLICATION[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': engine.digest(archive.read_bytes()),
            'application_commit': delivery.APPLICATION, 'tool_commit': commit}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--out', required=True, type=Path)
    parser.add_argument('--ref', default='HEAD')
    parser.add_argument('--php', default='php')
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).absolute().parents[2], args.ref, args.out.absolute(), args.php), sort_keys=True))


if __name__ == '__main__':
    main()
