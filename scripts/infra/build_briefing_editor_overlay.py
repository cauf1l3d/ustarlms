#!/usr/bin/env python3
"""Build the briefing editor patch for the issued Workplace planning release."""

import argparse
import json
from pathlib import Path
import subprocess
import types

from build_connect_broadcast_release import assemble, git_file
from route_scorm_patch import Patch as SourcePatch


BASELINE = '0eb23c089252bb78c95e8e169282745cdb90bfb4'
PROFILE = 'scripts/infra/briefing_report_overlay.py'
TRANSACTION = 'scripts/infra/route_scorm_patch.py'


def installer(repo):
    source = git_file(repo, BASELINE, PROFILE)
    for old, new in (
        (b'Install the three-file briefing presentation overlay.', b'Install the briefing editor patch over planning 0300.'),
        (b"    'task-workspace.php': 'local/ustar/task_workspace.php',",
         b"    'task-workspace.php': 'local/ustar/task_workspace.php',\n"
         b"    'task-workspace.js': 'local/ustar/task_workspace.js',"),
        (b'a185b4098bcebb58646bbed2c96ea1f737d14ce1', BASELINE.encode()),
        (b'VERSIONS = [2026120100, 2026110200]', b'VERSIONS = [2026120300, 2026110200]'),
        (b'var/lib/ustar-briefing-report-layout-20261201', b'var/lib/ustar-briefing-editor-20261203'),
    ):
        if source.count(old) != 1:
            raise ValueError('unexpected_frozen_briefing_operator')
        source = source.replace(old, new)
    module = types.ModuleType('_ustar_briefing_editor_operator')
    exec(compile(source, '<briefing-editor-operator>', 'exec'), module.__dict__)
    return source, module


def build(repo, ref, out):
    target = subprocess.check_output(['git', 'rev-parse', '--verify', ref + '^{commit}'], cwd=repo, text=True).strip()
    subprocess.run(['git', 'merge-base', '--is-ancestor', BASELINE, target], cwd=repo, check=True)
    source, profile = installer(repo)
    changed = subprocess.check_output(['git', 'diff', '--name-only', BASELINE, target, '--', 'moodle'],
                                      cwd=repo, text=True).splitlines()
    if set(changed) != {'moodle/' + name for name in profile.CONTENT.values()}:
        raise ValueError('unexpected_briefing_editor_delta')

    files = {'update.py': source, 'route_scorm_patch.py': git_file(repo, BASELINE, TRANSACTION)}
    manifest = {'schema': 1, 'baseline_commit': BASELINE, 'application_commit': target, 'before': {}, 'after': {}}
    for member, name in profile.CONTENT.items():
        raw = files[member] = git_file(repo, target, 'moodle/' + name)
        manifest['before'][name] = SourcePatch.image(git_file(repo, BASELINE, 'moodle/' + name))
        manifest['after'][name] = SourcePatch.image(raw)
        if name.endswith('.php'):
            subprocess.run(['php', '-n', '-l'], input=raw, stdout=subprocess.DEVNULL, check=True)
        if name.endswith('.js'):
            subprocess.run(['node', '--check'], input=raw, stdout=subprocess.DEVNULL, check=True)
    engine, _, Patch = profile.runtime(manifest, files)
    Patch(Path('/'), None)
    files['INSTALL.json'] = (json.dumps(manifest, sort_keys=True, indent=2) + '\n').encode()
    files['SHA256SUMS'] = ''.join(f'{engine.digest(raw)}  {name}\n' for name, raw in sorted(files.items())).encode()
    out.mkdir(parents=True, exist_ok=True)
    archive = out / f'ustar-briefing-editor-{target[:8]}.tar.gz'
    assemble(archive, files, engine)
    return {'archive': str(archive), 'sha256': engine.digest(archive.read_bytes()), 'target': target}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--ref', default='HEAD')
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], args.ref, args.output), sort_keys=True))
