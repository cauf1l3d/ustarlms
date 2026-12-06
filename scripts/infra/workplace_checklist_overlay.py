#!/usr/bin/env python3
"""Install the checklist update on either published Workplace 0300 source tree."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import types


STATE_DIR = 'var/lib/ustar-workplace-checklist-20261204'
VERSIONS = [2026120300, 2026110200]
TOOLS = {'INSTALL.json', 'update.py', 'route_scorm_patch.py', 'briefing_report_overlay.py'}


def load(folder):
    files = {}
    for line in (folder / 'SHA256SUMS').read_text().splitlines():
        expected, name = line.split('  ', 1)
        if (not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]*', name) or name in files
                or not re.fullmatch(r'[0-9a-f]{64}', expected)):
            raise ValueError('invalid_archive_member')
        path = folder / name
        if path.is_symlink() or not path.is_file():
            raise ValueError('invalid_archive_file')
        files[name] = path.read_bytes()
        if hashlib.sha256(files[name]).hexdigest() != expected:
            raise ValueError('archive_checksum_mismatch')
    bundle = json.loads(files['INSTALL.json'])
    if set(files) != TOOLS | set(bundle['content'].values()):
        raise ValueError('unexpected_archive_members')
    return bundle, files


def runtime(bundle, files, baseline):
    profile = types.ModuleType('_ustar_checklist_source_profile')
    exec(compile(files['briefing_report_overlay.py'], '<frozen-source-profile>', 'exec'), profile.__dict__)
    before = bundle['before'][baseline]
    after = bundle['after']
    if set(before) != set(after) or set(after) != set(bundle['content']):
        raise ValueError('incomplete_source_profile')
    changed = {path for path in after if before[path] != after[path]}
    profile.CONTENT = {bundle['content'][path]: path for path in sorted(changed)}
    profile.BASELINE, profile.VERSIONS, profile.STATE_DIR = baseline, VERSIONS, STATE_DIR
    manifest = {'schema': 1, 'baseline_commit': baseline, 'application_commit': bundle['application_commit'],
                'before': {path: before[path] for path in changed}, 'after': {path: after[path] for path in changed}}
    engine, Host, Patch = profile.runtime(manifest, files)
    return engine, Host, Patch


def select_baseline(root, bundle, engine):
    statepath = root / STATE_DIR / 'state.json'
    if os.path.lexists(statepath):
        data, mode = engine.read(statepath)
        engine.require(mode['uid'] == os.geteuid() and mode['mode'] == 0o600, 'unsafe_journal')
        baseline = json.loads(data)['manifest']['baseline_commit']
        engine.require(baseline in bundle['before'], 'unexpected_journal_baseline')
        return baseline
    web = root / engine.WEB
    current = {path: engine.Patch.image(engine.read(web / path)[0]) for path in bundle['content']}
    matches = [baseline for baseline, images in bundle['before'].items() if current == images]
    engine.require(len(matches) == 1, 'unsupported_workplace_source')
    return matches[0]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    for action in ('verify', 'check', 'upgrade', 'recover'):
        mode.add_argument('--' + action, dest='action', action='store_const', const=action)
    parser.add_argument('--acknowledge-outage', action='store_true')
    args = parser.parse_args()
    folder = Path(__file__).absolute().parent
    try:
        if args.action != 'verify':
            if (os.geteuid() != 0 or any(path.is_symlink() for path in (folder, *folder.parents))
                    or folder.stat().st_uid != 0 or stat.S_IMODE(folder.stat().st_mode) != 0o700):
                raise ValueError('private_root_archive_required')
            if args.action != 'check' and not args.acknowledge_outage:
                raise ValueError('outage_acknowledgement_required')
        bundle, files = load(folder)
        root = Path('/')
        if args.action == 'verify':
            for baseline in bundle['before']:
                _, _, Patch = runtime(bundle, files, baseline)
                Patch(root, None)
            result = {'phase': 'package_verified', 'supported_baselines': list(bundle['before'])}
        else:
            engine, _, _ = runtime(bundle, files, next(iter(bundle['before'])))
            baseline = select_baseline(root, bundle, engine)
            engine, Host, Patch = runtime(bundle, files, baseline)
            locks = (*engine.LOCKS, 'var/lib/ustar-manager-home-20261201/lock',
                     'var/lib/ustar-briefing-report-layout-20261201/lock', 'var/lib/ustar-briefing-editor-20261203/lock')
            engine.LOCKS = tuple(path for path in locks if os.path.lexists(root / path))
            patch = Patch(root, Host())
            result = getattr(patch, 'apply' if args.action == 'upgrade' else args.action)()
            result['baseline_commit'] = baseline
        print(json.dumps({**result, 'application_commit': bundle['application_commit'], 'schema_changed': False,
                          'local_ustar': VERSIONS[0], 'theme_ustar': VERSIONS[1]}, sort_keys=True))
        return 2 if result['phase'] == 'recovery_required' else 0
    except Exception as error:
        print(json.dumps({'phase': 'refused', 'reason': str(error)}, sort_keys=True))
        return 2


if __name__ == '__main__':
    raise SystemExit(main())
