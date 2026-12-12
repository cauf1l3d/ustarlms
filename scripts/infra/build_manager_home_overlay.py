#!/usr/bin/env python3
"""Build the navigation patch and manager role audit from exact Git source."""

import argparse
import json
from pathlib import Path
import subprocess

from build_connect_broadcast_release import assemble, git_file
import connect_team_release as engine
from manager_home_overlay import LAYOUT


BASELINE = '5f268e673077a4ebefc9de9dc38fde23bfee6848'
FROZEN = 'scripts/infra/route_scorm_patch.py'


def build(repo, ref, out):
    target = subprocess.check_output(['git', 'rev-parse', '--verify', ref + '^{commit}'], cwd=repo, text=True).strip()
    subprocess.run(['git', 'merge-base', '--is-ancestor', BASELINE, target], cwd=repo, check=True)
    paths = subprocess.check_output(['git', 'diff', '--name-only', BASELINE, target, '--', 'moodle'], cwd=repo, text=True)
    engine.require(paths.splitlines() == ['moodle/' + LAYOUT], 'unexpected_moodle_source_delta')
    before = git_file(repo, BASELINE, 'moodle/' + LAYOUT)
    after = git_file(repo, target, 'moodle/' + LAYOUT)
    image = lambda raw: {'sha256': engine.sha(raw), 'bytes': len(raw)}
    manifest = {'schema': 1, 'baseline_commit': BASELINE, 'application_commit': target,
                'before': {LAYOUT: image(before)}, 'after': {LAYOUT: image(after)}}
    files = {'INSTALL.json': engine.canonical(manifest), 'ustar-layout.php': after}
    for archived, name in [('update.py', 'scripts/infra/manager_home_overlay.py'),
                           ('route_scorm_patch.py', FROZEN), ('manager_workspace.php', 'scripts/infra/manager_workspace.php')]:
        files[archived] = git_file(repo, BASELINE if name == FROZEN else target, name)
    for name in ('ustar-layout.php', 'manager_workspace.php'):
        subprocess.run(['php', '-n', '-l'], input=files[name], stdout=subprocess.DEVNULL, check=True)
    files['SHA256SUMS'] = ''.join(f'{engine.sha(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    out.mkdir(parents=True, exist_ok=True)
    archive = out / f'ustar-manager-home-{target[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': engine.sha(archive.read_bytes()), 'target': target}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--ref', default='HEAD')
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], args.ref, args.output), sort_keys=True))
