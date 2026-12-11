#!/usr/bin/env python3
"""Install the USTAR Workplace navigation and channel source overlay."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import signal
import stat
import subprocess
import time
import types


BASELINES = ('9556eca0d45b79619e8391794ef1c73a309fc32e', 'e29c44e2ae8f390e03cb1ec35e805bb608012b7f')
VERSIONS = [2026121000, 2026110200]
PRESERVED = ('local/ustar/version.php', 'theme/ustar/version.php',
             'local/ustar/db/install.xml', 'local/ustar/db/upgrade.php')
ENGINE = 'route_scorm_patch.py'
REQUIRED_LOCKS = ('run/ustar-cron/lock', 'run/ustar-backup/lock')
PRIOR_LOCKS = ('var/lib/ustar-workplace-communications-20261210/lock',
               'var/lib/ustar-workplace-review-463b72a4/lock',
               'var/lib/ustar-feed-ux-e29c44e2ae8f/lock')
DOCKER = ('/usr/bin/docker', '--host', 'unix:///var/run/docker.sock')
CLI = '/var/www/html/admin/cli/'
SOURCE_STATUS = """define('CLI_SCRIPT', true); require '/var/www/html/public/config.php';
echo json_encode([
    [(int)get_config('local_ustar', 'version'), (int)get_config('theme_ustar', 'version')],
    $CFG->wwwroot,
    CLI_MAINTENANCE || !empty($CFG->maintenance_enabled) || !empty($CFG->maintenance_later),
    array_map(static fn($file) => is_file($CFG->dirroot . '/' . $file)
        ? hash_file('sha256', $CFG->dirroot . '/' . $file) : null, array_slice($argv, 1)),
], JSON_THROW_ON_ERROR);"""


def require(condition, reason):
    if not condition:
        raise ValueError(reason)


def load(folder):
    files = {}
    for line in (folder / 'SHA256SUMS').read_text().splitlines():
        expected, name = line.split('  ', 1)
        require(re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]*', name) and name not in files, 'unexpected_archive_member')
        path = folder / name
        require(path.is_file() and not path.is_symlink(), 'invalid_archive_member')
        files[name] = path.read_bytes()
        require(hashlib.sha256(files[name]).hexdigest() == expected, 'archive_checksum_mismatch')
    manifest = json.loads(files['INSTALL.json'])
    content = manifest['content']
    expected = {'INSTALL.json', 'README.md', 'update.py', ENGINE, *content.values()}
    require(set(files) == expected and len(expected) == len(content) + 4
            and {item.name for item in folder.iterdir()} == expected | {'SHA256SUMS'}, 'unexpected_archive_members')
    return manifest, files


def runtime(manifest, files, baseline):
    engine = types.ModuleType('_ustar_workplace_source_transaction')
    exec(compile(files[ENGINE], '<frozen-source-transaction>', 'exec'), engine.__dict__)
    target, after, content = (manifest[key] for key in ('application_commit', 'after', 'content'))
    before = manifest['baselines'][baseline]
    require(manifest['schema'] == 1 and re.fullmatch('[0-9a-f]{40}', target)
            and set(manifest['baselines']) == set(BASELINES), 'unsupported_archive_source')
    require(set(after) == set(content) | set(PRESERVED)
            and all(path in before and before[path] == after[path] for path in PRESERVED), 'unexpected_runtime_scope')
    union = set()
    for images in manifest['baselines'].values():
        require(set(images) <= set(after), 'unsupported_source_removal')
        union.update(path for path in after if after[path] != images.get(path))
    require(union == set(content)
            and all('/db/' not in path and engine.Patch.image(files[name]) == after[path]
                    for path, name in content.items()), 'invalid_source_delta')
    engine.BASELINE, engine.APPLICATION = baseline, target
    engine.CHANGED = tuple(sorted(path for path in before if before[path] != after[path]))
    engine.ADDED = tuple(sorted(set(after) - set(before)))
    engine.FILES = engine.CHANGED + engine.ADDED
    payload = {path: files[content[path]] for path in engine.FILES}
    transaction = {'schema': 1, 'baseline_commit': baseline, 'application_commit': target, 'before': before, 'after': after}

    class Host(engine.Host):
        def run(self, args, *, raw=None, timeout=120):
            command = [*DOCKER, *args[1:]] if args[0] == 'docker' else args
            result = subprocess.run(command, input=raw, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                                    timeout=timeout, check=False,
                                    env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL': 'C.UTF-8'})
            require(result.returncode == 0 and len(result.stdout) <= 1024**2, 'host_command_failed')
            return result.stdout

        def php(self, *args):
            return self.run(['docker', 'exec', '-u', 'www-data', self.container_id, 'php', *args])

        def lint(self, raw):
            if raw.startswith(b'<?php'):
                super().lint(raw)

        def status(self, paths):
            return json.loads(self.php('-r', SOURCE_STATUS, '--', *paths))

        def start(self):
            super().start()
            self.php(CLI + 'purge_caches.php')
            response = self.run(['/usr/bin/curl', '-q', '--noproxy', '*', '--silent', '--show-error',
                                 '--location', '--max-redirs', '4', '--proto-redir', '=https',
                                 '--connect-timeout', '5', '--max-time', '20', '--output', '/dev/null',
                                 '--write-out', '%{http_code}', '--resolve', 'ustart.ru:443:127.0.0.1',
                                 'https://ustart.ru/login/index.php'], timeout=25)
            require(response == b'200', 'academy_login_probe_failed')

    class Patch(engine.Patch):
        def __init__(self, root, host):
            super().__init__(root, transaction, payload, host)
            self.base = journal(root, target)

        def verify(self, installed):
            super().verify(installed)
            if self.identity()['State']['Running']:
                paths = sorted(after)
                versions, origin, maintenance, hashes = self.host.status(paths)
                require(versions == VERSIONS and origin == 'https://ustart.ru', 'unsupported_academy_installation')
                require(not maintenance, 'existing_maintenance')
                expected = after if installed else before
                require(hashes == [expected.get(path, {}).get('sha256') for path in paths], 'web_mount_source_mismatch')

    return engine, Host, Patch


def journal(root, target):
    return root / ('var/lib/ustar-workplace-navigation-' + target[:12])


def baseline_on_host(root, engine, manifest):
    saved = journal(root, manifest['application_commit']) / 'state.json'
    if os.path.lexists(saved):
        raw, metadata = engine.read(saved)
        require(metadata['uid'] == os.geteuid() and metadata['mode'] == 0o600, 'unsafe_journal')
        baseline = json.loads(raw)['manifest']['baseline_commit']
        require(baseline in BASELINES, 'unsupported_journal_baseline')
        return baseline
    web = root / engine.WEB
    found = {}
    for name in manifest['after']:
        path = web / name
        if os.path.lexists(path):
            found[name] = engine.Patch.image(engine.read(path)[0])
    matching = [ref for ref in BASELINES if found == manifest['baselines'][ref]]
    require(len(matching) == 1, 'unsupported_installed_source')
    return matching[0]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    for action in ('verify', 'check', 'upgrade', 'recover'):
        mode.add_argument('--' + action, dest='action', action='store_const', const=action)
    parser.add_argument('--acknowledge-outage', action='store_true')
    parser.add_argument('--wait-seconds', type=int, choices=range(0, 121), default=0, metavar='[0..120]')
    args = parser.parse_args()
    os.umask(0o077)
    folder = Path(__file__).absolute().parent
    root = Path('/')
    patch = None

    def interrupted(_signum, _frame):
        raise ValueError('operator_interrupted')

    for signum in (signal.SIGTERM, signal.SIGINT, signal.SIGHUP):
        signal.signal(signum, interrupted)
    try:
        if args.action != 'verify':
            require(os.geteuid() == 0 and not any(path.is_symlink() for path in (folder, *folder.parents))
                    and folder.stat().st_uid == 0 and stat.S_IMODE(folder.stat().st_mode) == 0o700,
                    'private_root_archive_required')
            require(args.action == 'check' or args.acknowledge_outage, 'outage_acknowledgement_required')

        manifest, files = load(folder)
        commit = manifest['application_commit']
        for image in BASELINES:
            engine, Host, Patch = runtime(manifest, files, image)
            Patch(root, None)

        result = {'phase': 'package_verified'}
        if args.action != 'verify':
            deadline = time.monotonic() + args.wait_seconds
            while True:
                try:
                    baseline = baseline_on_host(root, engine, manifest)
                    engine, Host, Patch = runtime(manifest, files, baseline)
                    optional = (path for path in (*engine.LOCKS, *PRIOR_LOCKS) if os.path.lexists(root / path))
                    engine.LOCKS = tuple(dict.fromkeys((*REQUIRED_LOCKS, *optional)))
                    patch = Patch(root, Host())
                    result = getattr(patch, 'apply' if args.action == 'upgrade' else args.action)()
                    result['baseline_commit'] = baseline
                    break
                except ValueError as error:
                    if str(error) != 'managed_operation_busy_retry_later' or time.monotonic() >= deadline:
                        raise
                    time.sleep(0.25)
        print(json.dumps({**result, 'application_commit': commit, 'supported_baselines': BASELINES,
                          'local_ustar': VERSIONS[0], 'theme_ustar': VERSIONS[1], 'schema_changed': False}, sort_keys=True))
        return 2 if result['phase'] == 'recovery_required' else 0
    except (ValueError, KeyError, OSError, subprocess.SubprocessError) as error:
        phase = 'refused'
        if patch:
            try:
                saved = patch.saved()
                if saved and saved['phase'] not in ('active', 'rolled_back'):
                    phase = 'recovery_required'
            except (OSError, ValueError, KeyError):
                pass
        print(json.dumps({'phase': phase, 'reason': str(error) if isinstance(error, ValueError) else type(error).__name__},
                         sort_keys=True))
        return 2


if __name__ == '__main__':
    raise SystemExit(main())
