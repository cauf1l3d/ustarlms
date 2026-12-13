"""Verify the frozen application scope and backup coordination of the Web Push runner."""

import fcntl
import hashlib
import importlib.util
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch


ROOT = Path(__file__).resolve().parents[2]
INFRA = ROOT / 'scripts/infra'


def load(name):
    spec = importlib.util.spec_from_file_location(name, INFRA / (name + '.py'))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


delivery = load('workplace_review_delivery')
runner = load('webpush_runner')


class FixtureHost:
    def __init__(self):
        self.container_id = 'moodle-test'
        self.running = True
        self.commands = []
        self.unit_state = False
        self.queue_state = {'enabled': True, 'https': True, 'runtime': True, 'cron_enabled': True,
                            'moodle_ready': True, 'pilot_userid': 0, 'adhoc_limit': 3}

    def identity(self):
        return {'Id': self.container_id, 'State': {'Running': self.running}}

    def run(self, args, **_):
        self.commands.append(args)
        if args[1] == 'enable':
            self.unit_state = True
        if args[1] == 'list-unit-files':
            assert delivery.UNIT not in args
            existing = b'docker.service enabled enabled\n'
            return existing + (delivery.UNIT + ' enabled enabled\n').encode() if self.unit_state else existing
        if args[1] == 'show':
            return b'ActiveState=active\nSubState=running\nUnitFileState=enabled\n'
        return b''

    def query(self, source, *files):
        if source == delivery.VERSIONS_QUERY:
            return [delivery.VERSIONS, [self.image(self.web / file)['sha256'] for file in files]]
        return self.queue_state

    def lint(self, raw):
        pass

    def start(self):
        self.running = True

    def stop(self):
        self.running = False
        self.commands.append(['stop'])


class WorkplaceInstall(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        web = self.root / 'opt/ustar/data/moodle/public/public'
        self.host = FixtureHost()
        files = {delivery.ENGINE: (INFRA / delivery.ENGINE).read_bytes(),
                 delivery.UNIT: (INFRA / delivery.UNIT).read_bytes(),
                 delivery.RUNNER: (INFRA / delivery.RUNNER).read_bytes()}
        def image(raw):
            return {'bytes': len(raw), 'sha256': hashlib.sha256(raw).hexdigest()}

        self.host.web = web
        self.host.image = lambda path: image(path.read_bytes())
        before = {}
        self.old = {}
        for name in (*delivery.CHANGED, *delivery.PRESERVED):
            self.old[name] = ('original ' + name).encode()
            path = web / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(self.old[name])
            before[name] = image(self.old[name])
        after = before.copy()
        for member, name in delivery.SOURCE.items():
            files[member] = ('updated ' + name).encode()
            after[name] = image(files[member])
        manifest = {'schema': 1, 'baseline_commit': delivery.BASELINE, 'application_commit': delivery.APPLICATION,
                    'before': before, 'after': after}
        self.engine, _, installer = delivery.runtime(manifest, files)
        for parent in ('etc/systemd/system', 'usr/local/sbin', 'var/lib'):
            (self.root / parent).mkdir(parents=True)
        self.tx = installer(self.root, self.host)
        self.service = delivery.Runner(self.root, self.host, self.engine, files)

    def test_apply_and_recover_leave_push_and_original_modes_intact(self):
        self.assertEqual(self.tx.check()['phase'], 'ready')
        self.assertEqual(self.tx.apply()['phase'], 'active')
        self.assertTrue(self.tx.apply()['already_applied'])
        self.assertEqual(self.tx.recover()['phase'], 'rolled_back')
        for name, old in self.old.items():
            self.assertEqual((self.host.web / name).read_bytes(), old)
        self.assertEqual(self.host.commands.count(['stop']), 2)

    def test_changed_push_runtime_refuses_to_mutate_app_or_roll_back(self):
        self.tx.apply()
        path = self.host.web / 'local/ustar/webpush-runtime.phar'
        path.write_bytes(b'other runtime')
        with self.assertRaises(self.engine.Refusal):
            self.tx.recover()
        self.assertTrue(self.host.running)
        self.assertEqual(self.host.commands.count(['stop']), 1)

    def test_active_runner_install_is_idempotent_and_preserves_settings(self):
        original = self.host.queue_state.copy()
        self.assertTrue(self.service.install()['runner_active'])
        self.assertTrue(self.service.install()['runner_enabled'])
        self.assertEqual(self.host.queue_state, original)
        self.assertEqual(sum(cmd[1] == 'enable' for cmd in self.host.commands), 1)

    def test_one_slot_or_pilot_refuses_to_install(self):
        self.host.queue_state['adhoc_limit'] = 1
        with self.assertRaisesRegex(self.engine.Refusal, 'at_least_two'):
            self.service.install()
        self.host.queue_state.update(adhoc_limit=3, pilot_userid=2)
        with self.assertRaisesRegex(self.engine.Refusal, 'global_webpush'):
            self.service.install()
        self.assertFalse(any(path.exists() for path in self.service.files))

    def test_same_service_name_with_different_contents_refuses_to_replace(self):
        unit = self.root / 'etc/systemd/system' / delivery.UNIT
        unit.write_text('existing unit')
        with self.assertRaises(self.engine.Refusal):
            self.service.install()
        self.assertEqual(unit.read_text(), 'existing unit')


class WorkerPass(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.folder = Path(tmp.name)

    def test_skip_exclusive_backup_and_release_lock_after_cli(self):
        file = self.folder / 'lock'
        file.touch(mode=0o600)
        with file.open('rb') as handle:
            fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
            self.assertEqual(runner.run_pass(self.folder, ()), 'backup_lock_busy')
            fcntl.flock(handle, fcntl.LOCK_UN)
            command = (sys.executable, '-c', "print('Adhoc task complete: test')")
            self.assertEqual(runner.run_pass(self.folder, command), 'task_complete')
            fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)

    def test_no_follow_for_backup_lock(self):
        target = self.folder / 'unrelated'
        target.touch(mode=0o600)
        (self.folder / 'lock').symlink_to(target)
        with self.assertRaises(OSError):
            runner.run_pass(self.folder, ())

    def test_filtered_single_job_and_sanitized_provider_error(self):
        self.assertIn(r'--classname=\local_ustar\task\send_webpush', runner.COMMAND)
        self.assertIn('--taskslimit=1', runner.COMMAND)
        self.assertNotIn('--ignorelimits', runner.COMMAND)
        output = subprocess.CompletedProcess(args=[], returncode=0,
            stdout=b'Adhoc task failed: send (HTTP 400)\nprivate provider or task details')
        with patch.object(runner.subprocess, 'run', return_value=output):
            self.assertEqual(runner.run_pass(self.folder), 'task_failed_http_400')

    def test_shutdown_skips_new_cli_and_deadline_releases_lock(self):
        self.assertEqual(runner.run_pass(self.folder, (), stopping=lambda: True), 'stopping')
        with patch.object(runner.subprocess, 'run', return_value=subprocess.CompletedProcess([], 124, b'')):
            self.assertEqual(runner.run_pass(self.folder), 'pass_deadline')
        with (self.folder / 'lock').open('rb') as fd:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)


if __name__ == '__main__':
    unittest.main()
