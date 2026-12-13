#!/usr/bin/env python3
"""Install the three-file briefing presentation overlay."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import stat
import types


CONTENT = {
    'briefing-page.php': 'local/ustar/classes/briefing/page.php',
    'task-workspace.css': 'local/ustar/styles/task_workspace.css',
    'task-workspace.php': 'local/ustar/task_workspace.php',
}
BASELINE = 'a185b4098bcebb58646bbed2c96ea1f737d14ce1'
VERSIONS = [2026120100, 2026110200]
STATE_DIR = 'var/lib/ustar-briefing-report-layout-20261201'
FILES = {'INSTALL.json', 'update.py', 'route_scorm_patch.py', *CONTENT}
LIVE_QUERY = """define('CLI_SCRIPT', true); require 'config.php';
echo json_encode([
    [(int)get_config('local_ustar', 'version'), (int)get_config('theme_ustar', 'version')],
    array_map(static fn($file) => hash_file('sha256', $CFG->dirroot . '/' . $file), array_slice($argv, 1)),
], JSON_THROW_ON_ERROR);"""


def load(folder):
    files = {}
    for line in (folder / 'SHA256SUMS').read_text().splitlines():
        expected, name = line.split('  ', 1)
        path = folder / name
        if name not in FILES or name in files or path.is_symlink() or not path.is_file():
            raise ValueError('unexpected_archive_members')
        files[name] = path.read_bytes()
        if hashlib.sha256(files[name]).hexdigest() != expected:
            raise ValueError('archive_checksum_mismatch')
    if set(files) != FILES:
        raise ValueError('incomplete_archive')
    return json.loads(files['INSTALL.json']), files


def runtime(manifest, files):
    engine = types.ModuleType('_ustar_briefing_source_transaction')
    exec(compile(files['route_scorm_patch.py'], '<frozen-source-transaction>', 'exec'), engine.__dict__)
    engine.BASELINE, engine.APPLICATION = BASELINE, manifest['application_commit']
    engine.ADDED = ()
    engine.CHANGED = engine.FILES = tuple(CONTENT.values())
    engine.require(set(manifest['before']) == set(engine.FILES), 'unexpected_source_scope')

    class Host(engine.Host):
        def versions_and_hashes(self):
            return json.loads(self.run(['docker', 'exec', '-u', 'www-data', '-w', '/var/www/html/public',
                                        self.container_id, 'php', '-r', LIVE_QUERY, '--', *engine.FILES]))

        def lint(self, raw):
            # The builder lints both PHP files. Only PHP has a live syntax checker here.
            if raw.startswith(b'<?php'):
                super().lint(raw)

    class Patch(engine.Patch):
        def __init__(self, root, host):
            super().__init__(root, manifest, {name: files[member] for member, name in CONTENT.items()}, host)
            self.base = self.root / STATE_DIR

        def identity(self, state=None):
            row = super().identity(state)
            if row['State']['Running']:
                versions, hashes = self.host.versions_and_hashes()
                engine.require(versions == VERSIONS, 'unsupported_academy_versions')
                expected = [engine.digest(engine.read(self.web / name)[0]) for name in engine.FILES]
                engine.require(hashes == expected, 'web_mount_source_mismatch')
            return row

    return engine, Host, Patch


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
            if (os.geteuid() != 0 or any(p.is_symlink() for p in (folder, *folder.parents))
                    or folder.stat().st_uid != 0 or stat.S_IMODE(folder.stat().st_mode) != 0o700):
                raise ValueError('private_root_archive_required')
            if args.action != 'check' and not args.acknowledge_outage:
                raise ValueError('outage_acknowledgement_required')
        manifest, files = load(folder)
        engine, Host, Patch = runtime(manifest, files)
        if args.action == 'verify':
            Patch(Path('/'), None)
            result = {'phase': 'package_verified'}
        else:
            locks = (*engine.LOCKS, 'var/lib/ustar-manager-home-20261201/lock')
            engine.LOCKS = tuple(path for path in locks if os.path.lexists('/' + path))
            patch = Patch(Path('/'), Host())
            command = 'apply' if args.action == 'upgrade' else args.action
            result = getattr(patch, command)()
        print(json.dumps({**result, 'application_commit': manifest['application_commit'],
                          'local_ustar': VERSIONS[0], 'theme_ustar': VERSIONS[1]}, sort_keys=True))
        return 2 if result['phase'] == 'recovery_required' else 0
    except Exception as error:
        print(json.dumps({'phase': 'refused', 'reason': str(error)}, sort_keys=True))
        return 2


if __name__ == '__main__':
    raise SystemExit(main())
