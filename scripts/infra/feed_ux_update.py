#!/usr/bin/env python3
"""Apply the Feed UX source overlay to the installed Workplace Communications release."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import signal
import stat
import subprocess
import types


BASELINE = '9556eca0d45b79619e8391794ef1c73a309fc32e'
VERSIONS = [2026121000, 2026110200]
PRESERVED = ('local/ustar/version.php', 'theme/ustar/version.php',
             'local/ustar/db/install.xml', 'local/ustar/db/upgrade.php')
ENGINE = 'route_scorm_patch.py'
REQUIRED_LOCKS = ('run/ustar-cron/lock', 'run/ustar-backup/lock')
PREVIOUS_LOCKS = ('var/lib/ustar-workplace-communications-20261210/lock',
                  'var/lib/ustar-workplace-review-463b72a4/lock')
DOCKER = ('/usr/bin/docker', '--host', 'unix:///var/run/docker.sock')
CLI = '/var/www/html/admin/cli/'
STATUS_PHP = """define('CLI_SCRIPT', true); require '/var/www/html/public/config.php';
echo json_encode([
    [(int)get_config('local_ustar', 'version'), (int)get_config('theme_ustar', 'version')],
    $CFG->wwwroot,
    CLI_MAINTENANCE || !empty($CFG->maintenance_enabled) || !empty($CFG->maintenance_later),
    array_map(static fn($file) => is_file($CFG->dirroot . '/' . $file)
        ? hash_file('sha256', $CFG->dirroot . '/' . $file) : null, array_slice($argv, 1)),
], JSON_THROW_ON_ERROR);"""


def load(folder):
    files = {}
    for line in (folder / 'SHA256SUMS').read_text().splitlines():
        expected, name = line.split('  ', 1)
        if not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]*', name) or name in files:
            raise ValueError('unexpected_archive_members')
        path = folder / name
        if path.is_symlink() or not path.is_file():
            raise ValueError('invalid_archive_file')
        files[name] = path.read_bytes()
        if hashlib.sha256(files[name]).hexdigest() != expected:
            raise ValueError('archive_checksum_mismatch')
    manifest = json.loads(files['INSTALL.json'])
    content = manifest['content']
    expected = {'INSTALL.json', 'README.md', 'update.py', ENGINE, *content.values()}
    if (set(files) != expected or len(expected) != len(content) + 4
            or {path.name for path in folder.iterdir()} != expected | {'SHA256SUMS'}):
        raise ValueError('unexpected_archive_members')
    return manifest, files


def runtime(manifest, files):
    engine = types.ModuleType('_ustar_feed_ux_transaction')
    exec(compile(files[ENGINE], '<frozen-source-transaction>', 'exec'), engine.__dict__)
    before, after = manifest['before'], manifest['after']
    target = manifest['application_commit']
    must = engine.require
    must(re.fullmatch('[0-9a-f]{40}', target), 'exact_application_commit_required')
    must(all(path in before and before[path] == after.get(path) for path in PRESERVED),
         'preserved_source_changed')
    engine.BASELINE, engine.APPLICATION = BASELINE, target
    engine.CHANGED = tuple(sorted(path for path in before if before[path] != after[path]))
    engine.ADDED = tuple(sorted(set(after) - set(before)))
    engine.FILES = engine.CHANGED + engine.ADDED
    must(engine.ADDED == ('local/ustar/classes/feed_input_error.php',)
         and set(engine.FILES) == set(manifest['content'])
         and set(after) == set(engine.FILES) | set(PRESERVED), 'unexpected_source_scope')
    payload = {path: files[manifest['content'][path]] for path in engine.FILES}
    transaction = {key: manifest[key] for key in ('schema', 'baseline_commit', 'application_commit', 'before', 'after')}

    class Host(engine.Host):
        def run(self, args, *, raw=None, timeout=120):
            command = [*DOCKER, *args[1:]] if args[0] == 'docker' else args
            result = subprocess.run(command, input=raw, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                                    timeout=timeout, check=False,
                                    env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL': 'C.UTF-8'})
            must(result.returncode == 0 and len(result.stdout) <= 1024**2, 'host_command_failed')
            return result.stdout

        def php(self, *args):
            return self.run(['docker', 'exec', '-u', 'www-data', self.container_id, 'php', *args])

        def lint(self, raw):
            if raw.startswith(b'<?php'):
                super().lint(raw)

        def status(self, paths):
            return json.loads(self.php('-r', STATUS_PHP, '--', *paths))

        def start(self):
            super().start()
            self.php(CLI + 'purge_caches.php')
            response = self.run(['/usr/bin/curl', '-q', '--noproxy', '*', '--silent', '--show-error',
                                 '--location', '--max-redirs', '4', '--proto-redir', '=https',
                                 '--connect-timeout', '5', '--max-time', '20', '--output', '/dev/null',
                                 '--write-out', '%{http_code}', '--resolve', 'ustart.ru:443:127.0.0.1',
                                 'https://ustart.ru/login/index.php'], timeout=25)
            must(response == b'200', 'academy_login_probe_failed')

    class Patch(engine.Patch):
        def __init__(self, root, host):
            super().__init__(root, transaction, payload, host)
            self.base = self.root / ('var/lib/ustar-feed-ux-' + target[:12])

        def verify(self, target):
            super().verify(target)
            if self.identity()['State']['Running']:
                paths = sorted(after)
                versions, origin, maintenance, hashes = self.host.status(paths)
                must(versions == VERSIONS and origin == 'https://ustart.ru', 'unsupported_academy_installation')
                must(not maintenance, 'existing_maintenance')
                images = after if target else before
                expected = [images.get(path, {}).get('sha256') for path in paths]
                must(hashes == expected, 'web_mount_source_mismatch')

    return engine, Host, Patch


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    for action in ('verify', 'check', 'upgrade', 'recover'):
        mode.add_argument('--' + action, dest='action', action='store_const', const=action)
    parser.add_argument('--acknowledge-outage', action='store_true')
    args = parser.parse_args()
    os.umask(0o077)
    folder = Path(__file__).absolute().parent
    patch = None

    def interrupted(_signum, _frame):
        raise ValueError('operator_interrupted')

    for signum in (signal.SIGTERM, signal.SIGINT, signal.SIGHUP):
        signal.signal(signum, interrupted)

    try:
        if args.action != 'verify':
            if (os.geteuid() != 0 or any(path.is_symlink() for path in (folder, *folder.parents))
                    or folder.stat().st_uid != 0 or stat.S_IMODE(folder.stat().st_mode) != 0o700):
                raise ValueError('private_root_archive_required')
            if args.action != 'check' and not args.acknowledge_outage:
                raise ValueError('outage_acknowledgement_required')
        manifest, files = load(folder)
        engine, Host, Patch = runtime(manifest, files)
        root = Path('/')
        patch = Patch(root, Host())
        if args.action == 'verify':
            result = {'phase': 'package_verified'}
        else:
            optional = (path for path in (*engine.LOCKS, *PREVIOUS_LOCKS) if os.path.lexists(root / path))
            engine.LOCKS = tuple(dict.fromkeys((*REQUIRED_LOCKS, *optional)))
            result = getattr(patch, 'apply' if args.action == 'upgrade' else args.action)()
        print(json.dumps({**result, 'baseline_commit': BASELINE, 'application_commit': engine.APPLICATION,
                          'local_ustar': VERSIONS[0], 'theme_ustar': VERSIONS[1], 'schema_changed': False},
                         sort_keys=True))
        return 2 if result['phase'] == 'recovery_required' else 0
    except (ValueError, KeyError, OSError, subprocess.SubprocessError) as error:
        phase = 'refused'
        if patch:
            try:
                state = patch.saved()
                if state and state['phase'] not in ('active', 'rolled_back'):
                    phase = 'recovery_required'
            except (OSError, ValueError, KeyError):
                pass
        reason = str(error) if isinstance(error, ValueError) else type(error).__name__
        print(json.dumps({'phase': phase, 'reason': reason}, sort_keys=True))
        return 2


if __name__ == '__main__':
    raise SystemExit(main())
