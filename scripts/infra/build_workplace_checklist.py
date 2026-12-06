#!/usr/bin/env python3
"""Build the source-only checklist release from a committed Workplace tree."""

import argparse
import json
from pathlib import Path
import subprocess

from build_connect_broadcast_release import assemble, git_file
from route_scorm_patch import Patch, digest
from workplace_checklist_overlay import runtime


BASELINES = ('0eb23c089252bb78c95e8e169282745cdb90bfb4', '1d472a74f6b61d98a6b899013b0cab1daa7f2112')


def build(repo, ref, out):
    target = subprocess.check_output(['git', 'rev-parse', '--verify', ref + '^{commit}'], cwd=repo, text=True).strip()
    subprocess.run(['git', 'merge-base', '--is-ancestor', BASELINES[-1], target], cwd=repo, check=True)
    paths = subprocess.check_output(['git', 'diff', '--name-only', BASELINES[0], target, '--', 'moodle'],
                                    cwd=repo, text=True).splitlines()
    if not paths or any(not path.startswith('moodle/local/ustar/') or Path(path).suffix not in {'.php', '.js', '.css'}
                        or path.endswith('/version.php') or '/db/' in path for path in paths):
        raise ValueError('unexpected_checklist_release_scope')
    # Ship runtime sources only. Tests stay in Git.
    paths = sorted(path.removeprefix('moodle/') for path in paths if '/tests/' not in path)
    tools = dict(update='workplace_checklist_overlay', route_scorm_patch='route_scorm_patch',
                 briefing_report_overlay='briefing_report_overlay')
    files = {f'{name}.py': git_file(repo, target, f'scripts/infra/{source}.py') for name, source in tools.items()}
    content = {path: f'source-{number:02d}{Path(path).suffix}' for number, path in enumerate(paths, 1)}
    before = {base: {path: Patch.image(git_file(repo, base, 'moodle/' + path)) for path in paths} for base in BASELINES}
    for path, member in content.items():
        raw = files[member] = git_file(repo, target, 'moodle/' + path)
        if path.endswith('.php'):
            subprocess.run(['php', '-n', '-l'], input=raw, stdout=subprocess.DEVNULL, check=True)
        if path.endswith('.js'):
            subprocess.run(['node', '--check'], input=raw, stdout=subprocess.DEVNULL, check=True)
    bundle = {'application_commit': target, 'content': content, 'before': before,
              'after': {path: Patch.image(files[member]) for path, member in content.items()}}
    for base in BASELINES:
        engine, _, patch = runtime(bundle, files, base)
        patch(Path('/'), None)
    files['INSTALL.json'] = (json.dumps(bundle, sort_keys=True, indent=2) + '\n').encode()
    files['SHA256SUMS'] = ''.join(f'{digest(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    out.mkdir(parents=True, exist_ok=True)
    archive = out / f'ustar-workplace-checklist-{target[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': digest(archive.read_bytes()), 'target': target, 'files': len(content)}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--ref', default='HEAD')
    parser.add_argument('--output', type=Path, required=True)
    arguments = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], arguments.ref, arguments.output), sort_keys=True))
