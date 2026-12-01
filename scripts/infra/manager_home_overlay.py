#!/usr/bin/env python3
"""Install the bounded Academy navigation overlay with the existing source transaction."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import stat
import types


FILES = {'INSTALL.json', 'update.py', 'route_scorm_patch.py', 'ustar-layout.php', 'manager_workspace.php'}
LAYOUT = 'theme/ustar/layout/ustar.php'
VERSIONS = {2026113001, 2026113002, 2026113003, 2026120100}
VERSION_QUERY = """define('CLI_SCRIPT', true); require 'config.php';
echo json_encode([(int)get_config('local_ustar', 'version'), (int)get_config('theme_ustar', 'version'),
    hash_file('sha256', $CFG->dirroot . '/theme/ustar/layout/ustar.php')]);"""


def load(folder):
    checksums = {}
    for line in (folder / 'SHA256SUMS').read_text().splitlines():
        expected, name = line.split('  ', 1)
        if name not in FILES or name in checksums or (folder / name).is_symlink():
            raise ValueError('unexpected_archive_members')
        raw = (folder / name).read_bytes()
        if hashlib.sha256(raw).hexdigest() != expected:
            raise ValueError('archive_checksum_mismatch')
        checksums[name] = raw
    if set(checksums) != FILES:
        raise ValueError('incomplete_archive')
    return json.loads(checksums['INSTALL.json']), checksums


def runtime(manifest, files):
    engine = types.ModuleType('_ustar_manager_home_patch')
    exec(compile(files['route_scorm_patch.py'], '<frozen-source-transaction>', 'exec'), engine.__dict__)
    engine.BASELINE, engine.APPLICATION = manifest['baseline_commit'], manifest['application_commit']
    engine.ADDED = ()
    engine.CHANGED = engine.FILES = (LAYOUT,)

    class Host(engine.Host):
        def versions(self):
            return json.loads(self.run(['docker', 'exec', '-u', 'www-data', '-w', '/var/www/html/public',
                                        self.container_id, 'php', '-r', VERSION_QUERY]))

    class Patch(engine.Patch):
        def __init__(self, root, host):
            super().__init__(root, manifest, {LAYOUT: files['ustar-layout.php']}, host)
            self.base = self.root / 'var/lib/ustar-manager-home-20261201'

        def identity(self, state=None):
            row = super().identity(state)
            if row['State']['Running']:
                local, theme, digest = self.host.versions()
                engine.require(local in VERSIONS and theme == 2026110200, 'unsupported_academy_versions')
                engine.require(digest == engine.digest(engine.read(self.web / LAYOUT)[0]), 'web_mount_source_mismatch')
                self.versions = [local, theme]
            return row

    return engine, Host, Patch


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    choices = parser.add_mutually_exclusive_group(required=True)
    for action in ('verify', 'check', 'upgrade', 'recover'):
        choices.add_argument('--' + action, dest='action', action='store_const', const=action)
    parser.add_argument('--acknowledge-outage', action='store_true')
    args = parser.parse_args()
    folder = Path(__file__).absolute().parent
    try:
        manifest, files = load(folder)
        engine, Host, Patch = runtime(manifest, files)
        if args.action == 'verify':
            Patch(Path('/'), None)
            result = {'phase': 'package_verified', 'supported_local_ustar': sorted(VERSIONS)}
        else:
            uid = os.geteuid()
            parents = (folder, *folder.parents)
            engine.require(uid == 0 and not any(p.is_symlink() for p in parents)
                           and folder.stat().st_uid == uid and stat.S_IMODE(folder.stat().st_mode) == 0o700,
                           'private_root_archive_required')
            engine.require(args.action == 'check' or args.acknowledge_outage, 'outage_acknowledgement_required')
            # Coordinate with currently installed Academy and cron/backup operators.
            engine.LOCKS = tuple(path for path in engine.LOCKS if os.path.lexists('/' + path))
            patch = Patch(Path('/'), Host())
            command = 'apply' if args.action == 'upgrade' else args.action
            result = getattr(patch, command)()
            if hasattr(patch, 'versions'):
                result.update(zip(('local_ustar', 'theme_ustar'), patch.versions))
        print(json.dumps({**result, 'application_commit': manifest['application_commit']}, sort_keys=True))
        return 2 if result['phase'] == 'recovery_required' else 0
    except Exception as error:
        print(json.dumps({'phase': 'refused', 'reason': str(error)}, sort_keys=True))
        return 2


if __name__ == '__main__':
    raise SystemExit(main())
