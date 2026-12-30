#!/usr/bin/env python3
"""Build the briefing display overlay from an exact Git commit."""

import argparse
import json
from pathlib import Path
import subprocess

from briefing_report_overlay import BASELINE, CONTENT, runtime
from build_connect_broadcast_release import assemble, git_file
from route_scorm_patch import Patch as SourcePatch


def build(repo, ref, out):
    target = subprocess.check_output(['git', 'rev-parse', '--verify', ref + '^{commit}'], cwd=repo, text=True).strip()
    subprocess.run(['git', 'merge-base', '--is-ancestor', BASELINE, target], cwd=repo, check=True)
    changed = subprocess.check_output(['git', 'diff', '--name-only', BASELINE, target, '--', 'moodle'],
                                      cwd=repo, text=True).splitlines()
    if set(changed) != {'moodle/' + name for name in CONTENT.values()}:
        raise ValueError('unexpected_moodle_source_delta')

    files = {
        'update.py': git_file(repo, target, 'scripts/infra/briefing_report_overlay.py'),
        'route_scorm_patch.py': git_file(repo, BASELINE, 'scripts/infra/route_scorm_patch.py'),
    }
    manifest = {'schema': 1, 'baseline_commit': BASELINE, 'application_commit': target, 'before': {}, 'after': {}}
    for member, name in CONTENT.items():
        raw = files[member] = git_file(repo, target, 'moodle/' + name)
        manifest['before'][name] = SourcePatch.image(git_file(repo, BASELINE, 'moodle/' + name))
        manifest['after'][name] = SourcePatch.image(raw)
        if name.endswith('.php'):
            subprocess.run(['php', '-n', '-l'], input=raw, stdout=subprocess.DEVNULL, check=True)
    engine, _, Patch = runtime(manifest, files)
    Patch(Path('/'), None)
    files['INSTALL.json'] = (json.dumps(manifest, sort_keys=True, indent=2) + '\n').encode()
    files['SHA256SUMS'] = ''.join(f'{engine.digest(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    out.mkdir(parents=True, exist_ok=True)
    archive = out / f'ustar-briefing-report-{target[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': engine.digest(archive.read_bytes()), 'target': target}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--ref', default='HEAD')
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], args.ref, args.output), sort_keys=True))
