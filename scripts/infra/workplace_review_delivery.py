#!/usr/bin/env python3
"""Install the qualified Workplace review and activate the Web Push runner."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import stat
import subprocess
import types


BASELINE = '43ae851d317692443d5682f431dbccca098aff5d'
APPLICATION = '463b72a482aebdf90416e481f4024bc5502e809b'
VERSIONS = [2026120300, 2026110200]
STATE_DIR = 'var/lib/ustar-workplace-review-463b72a4'
CHANGED = tuple('local/ustar/' + path for path in (
    'classes/communication.php',
    'classes/task_files.php',
    'classes/task_workspace/discussion.php',
    'classes/task_workspace/page.php',
    'classes/task_workspace/service.php',
    'lang/en/local_ustar.php',
    'lang/ru/local_ustar.php',
    'messages.js',
    'messages.php',
    'styles/task_workspace.css',
    'styles/workchat.css',
    'task_workspace.js',
    'task_workspace.php',
    'templates/messages_thread.mustache',
))
PRESERVED = ('theme/ustar/version.php',) + tuple('local/ustar/' + path for path in (
    'app_manifest.php',
    'app_worker.js',
    'app_worker.php',
    'classes/mobile_app.php',
    'classes/privacy/provider.php',
    'classes/task/send_webpush.php',
    'classes/webpush.php',
    'cli/webpush.php',
    'db/events.php',
    'db/install.xml',
    'db/upgrade.php',
    'templates/messages.mustache',
    'version.php',
    'webpush.php',
    'webpush.js',
    'webpush-runtime.phar',
))
ENGINE = 'route_scorm_patch.py'
UNIT = 'ustar-webpush-runner.service'
RUNNER = 'webpush_runner.py'
SOURCE = {'source/' + name: name for name in CHANGED}
FILES = {'INSTALL.json', 'README.md', 'update.py', ENGINE, UNIT, RUNNER, *SOURCE}
OLD_LOCKS = (
    'var/lib/ustar-web-push-20261204/lock',
    'var/lib/ustar-web-push-activation-20261204/lock',
    'var/lib/ustar-web-push-topic-20261204/lock',
    'var/lib/ustar-web-push-rollout-20261204/lock',
)
BACKUP_DIR = 'run/ustar-backup'
DOCKER = ('/usr/bin/docker', '--host', 'unix:///var/run/docker.sock')
PHP = "define('CLI_SCRIPT', true); require '/var/www/html/public/config.php';\n"
VERSIONS_QUERY = PHP + """echo json_encode([
    [(int)get_config('local_ustar', 'version'), (int)get_config('theme_ustar', 'version')],
    array_map(static fn($file) => hash_file('sha256', $CFG->dirroot . '/' . $file), array_slice($argv, 1)),
], JSON_THROW_ON_ERROR);"""
QUEUE_QUERY = PHP + """echo json_encode([
    ...\\local_ustar\\webpush::status(),
    'adhoc_limit' => (int)get_config('core', 'task_adhoc_concurrency_limit'),
    'moodle_ready' => !CLI_MAINTENANCE && !moodle_needs_upgrading(),
], JSON_THROW_ON_ERROR);"""


def load(folder):
    files = {}
    for line in (folder / 'SHA256SUMS').read_text().splitlines():
        expected, name = line.split('  ', 1)
        path = folder / name
        if (name not in FILES or name in files or not path.is_file()
                or any(item.is_symlink() for item in (path, *path.parents))):
            raise ValueError('unexpected_archive_members')
        files[name] = path.read_bytes()
        if hashlib.sha256(files[name]).hexdigest() != expected:
            raise ValueError('archive_checksum_mismatch')
    if set(files) != FILES:
        raise ValueError('incomplete_archive')
    return json.loads(files['INSTALL.json']), files


def runtime(manifest, files):
    engine = types.ModuleType('_ustar_workplace_review_transaction')
    exec(compile(files[ENGINE], '<frozen-source-transaction>', 'exec'), engine.__dict__)
    engine.BASELINE, engine.APPLICATION = BASELINE, APPLICATION
    engine.ADDED = ()
    engine.CHANGED = engine.FILES = CHANGED
    locks = (*engine.LOCKS, *OLD_LOCKS)
    engine.require(set(manifest['before']) == set(CHANGED) | set(PRESERVED), 'unexpected_source_scope')

    class Host(engine.Host):
        def run(self, args, *, raw=None, timeout=120):
            if args[0] == 'docker':
                args = [*DOCKER, *args[1:]]
            result = subprocess.run(args, input=raw, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                                    timeout=timeout, check=False,
                                    env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL': 'C.UTF-8'})
            engine.require(result.returncode == 0 and len(result.stdout) <= 1024**2,
                           'host_command_failed:' + (args[1] if args[0].endswith('systemctl') else args[0]))
            return result.stdout

        def query(self, source, *paths):
            return json.loads(self.run(['docker', 'exec', '-u', 'www-data', self.container_id,
                                        'php', '-r', source, '--', *paths], timeout=30))

        def lint(self, raw):
            if raw.startswith(b'<?php'):
                super().lint(raw)

    class Patch(engine.Patch):
        def __init__(self, root, host):
            super().__init__(root, manifest, {name: files[member] for member, name in SOURCE.items()}, host)
            self.base = self.root / STATE_DIR
            engine.LOCKS = tuple(path for path in locks if os.path.lexists(self.root / path))

        def identity(self, state=None):
            row = super().identity(state)
            if row['State']['Running']:
                paths = (*CHANGED, *PRESERVED)
                versions, hashes = self.host.query(VERSIONS_QUERY, *paths)
                engine.require(versions == VERSIONS, 'unsupported_academy_versions')
                expected = [engine.digest(engine.read(self.web / name)[0]) for name in paths]
                engine.require(hashes == expected, 'web_mount_source_mismatch')
            return row

    return engine, Host, Patch


class Runner:
    def __init__(self, root, host, engine, files):
        self.root, self.host, self.engine = root, host, engine
        self.files = {
            root / 'usr/local/sbin/ustar-webpush-runner.py': (files[RUNNER], 0o600),
            root / 'etc/systemd/system' / UNIT: (files[UNIT], 0o644),
        }

    def control(self, *args):
        return self.host.run(['/usr/bin/systemctl', *args], timeout=45).decode()

    def state(self):
        # A filtered list-unit-files exits 1 on a clean host with no such unit.
        listed = self.control('list-unit-files', '--type=service', '--no-legend', '--no-pager')
        if not any(line.split()[:1] == [UNIT] for line in listed.splitlines()):
            return {'runner_enabled': False, 'runner_active': False}
        fields = ('ActiveState', 'SubState', 'UnitFileState', 'FragmentPath', 'DropInPaths')
        raw = self.control('show', UNIT, *(f'--property={name}' for name in fields))
        properties = dict(line.split('=', 1) for line in raw.splitlines() if '=' in line)
        self.engine.require(not properties.get('DropInPaths') and properties.get('FragmentPath', '') in (
            '', '/etc/systemd/system/' + UNIT), 'webpush_unit_override')
        return {
            'runner_enabled': properties.get('UnitFileState') == 'enabled',
            'runner_active': properties.get('ActiveState') == 'active' and properties.get('SubState') == 'running',
        }

    def verify_paths(self):
        for path, (raw, mode) in self.files.items():
            for parent in path.parents:
                if not parent.is_relative_to(self.root):
                    break
                info = parent.lstat()
                self.engine.require(stat.S_ISDIR(info.st_mode) and info.st_uid == os.geteuid()
                                    and not info.st_mode & 0o022, 'untrusted_service_directory')
            if os.path.lexists(path):
                current, metadata = self.engine.read(path)
                self.engine.require(current == raw and metadata['uid'] == os.geteuid()
                                    and metadata['mode'] == mode, 'existing_webpush_service_file_changed')

    def queue(self):
        return self.host.query(QUEUE_QUERY)

    def install(self):
        self.verify_paths()
        status = self.state()
        queue = self.queue()
        self.engine.require(all(queue[k] is True for k in ('enabled', 'https', 'runtime', 'cron_enabled', 'moodle_ready'))
                            and queue['pilot_userid'] == 0, 'global_webpush_or_moodle_not_ready')
        self.engine.require(queue['adhoc_limit'] >= 2, 'moodle_needs_at_least_two_adhoc_slots')
        self.host.run(['docker', 'exec', '-u', 'www-data', self.host.container_id,
                       '/usr/bin/timeout', '--version'], timeout=15)
        folder = self.root / BACKUP_DIR
        if os.path.lexists(folder):
            info = folder.lstat()
            self.engine.require(stat.S_ISDIR(info.st_mode) and info.st_uid == os.geteuid()
                                and stat.S_IMODE(info.st_mode) == 0o700, 'unsafe_backup_lock_directory')
        for path, (raw, mode) in self.files.items():
            if not os.path.lexists(path):
                self.engine.atomic(path, raw, {'uid': os.geteuid(), 'gid': os.getegid(), 'mode': mode})
                status['runner_enabled'] = False
        if not (status['runner_enabled'] and status['runner_active']):
            self.control('daemon-reload')
            self.control('enable', '--now', UNIT)
        return {**self.state(), **queue}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    for action in ('verify', 'check', 'upgrade', 'recover', 'install-runner', 'runner-status'):
        mode.add_argument('--' + action, dest='action', action='store_const', const=action)
    parser.add_argument('--acknowledge-outage', action='store_true')
    args = parser.parse_args()
    folder = Path(__file__).absolute().parent
    try:
        if args.action != 'verify':
            info = folder.lstat()
            if (os.geteuid() != 0 or any(p.is_symlink() for p in (folder, *folder.parents))
                    or info.st_uid != 0 or stat.S_IMODE(info.st_mode) != 0o700):
                raise ValueError('private_root_archive_required')
            os.umask(0o077)
        if args.action in {'upgrade', 'recover'} and not args.acknowledge_outage:
            raise ValueError('outage_acknowledgement_required')
        manifest, files = load(folder)
        engine, Host, Patch = runtime(manifest, files)
        host = Host()
        patch = Patch(Path('/'), host)
        if args.action == 'verify':
            result = {'phase': 'package_verified'}
        elif args.action in {'install-runner', 'runner-status'}:
            runner = Runner(Path('/'), host, engine, files)
            if args.action == 'install-runner':
                with patch.locks():
                    state = patch.saved()
                    engine.require(state and state['phase'] == 'active', 'workplace_source_update_required')
                    patch.verify(True)
                    engine.require(patch.identity(state)['State']['Running'], 'web_not_running')
                    result = runner.install()
            else:
                runner.verify_paths()
                engine.require(host.identity()['State']['Running'], 'web_not_running')
                result = {**runner.state(), **runner.queue()}
            result['phase'] = 'runner_active' if result['runner_active'] and result['runner_enabled'] else 'runner_inactive'
        else:
            command = 'apply' if args.action == 'upgrade' else args.action
            result = getattr(patch, command)()
        print(json.dumps({**result, 'application_commit': APPLICATION, 'baseline_commit': BASELINE,
                          'tool_commit': manifest['tool_commit'], 'local_ustar': VERSIONS[0],
                          'theme_ustar': VERSIONS[1]}, sort_keys=True))
        return 2 if result['phase'] in {'recovery_required', 'runner_inactive'} else 0
    except (OSError, ValueError, KeyError, subprocess.SubprocessError) as error:
        reason = str(error) if isinstance(error, ValueError) else 'host_or_archive_unavailable'
        print(json.dumps({'phase': 'refused', 'reason': reason}, sort_keys=True))
        return 2


if __name__ == '__main__':
    raise SystemExit(main())
