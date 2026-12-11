from pathlib import Path
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'scripts/infra'))
import feed_ux_update as overlay
from route_scorm_patch import Patch, digest


class FeedOverlayTest(unittest.TestCase):
    def setUp(self):
        fixture = tempfile.TemporaryDirectory()
        self.addCleanup(fixture.cleanup)
        self.root = Path(fixture.name)
        self.changed = 'local/ustar/feed.php'
        self.added = 'local/ustar/classes/feed_input_error.php'
        self.original = {name: b'preserved' for name in overlay.PRESERVED} | {self.changed: b'old'}
        payload = {self.changed: b'new', self.added: b'added'}
        self.manifest = {
            'schema': 1, 'baseline_commit': overlay.BASELINE, 'application_commit': 'a' * 40,
            'before': {name: Patch.image(raw) for name, raw in self.original.items()},
            'after': {name: Patch.image(raw) for name, raw in (self.original | payload).items()},
            'content': {name: f'source-{index}.php' for index, name in enumerate(payload)},
        }
        files = {overlay.ENGINE: (ROOT / 'scripts/infra' / overlay.ENGINE).read_bytes(),
                 **{self.manifest['content'][name]: raw for name, raw in payload.items()}}
        self.engine, Host, Operator = overlay.runtime(self.manifest, files)
        self.engine.LOCKS = ()
        web = self.root / self.engine.WEB
        for name, raw in self.original.items():
            path = web / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(raw)
        (web / self.added).parent.mkdir()
        (self.root / 'var/lib').mkdir(parents=True)
        engine = self.engine

        class FixtureHost(Host):
            running = True
            starts = 0
            fail_start = False
            mounted = True

            def identity(self):
                return {'Id': 'fixture', 'State': {'Running': self.running}}

            def status(self, paths):
                if self.fail_start and (web / self_changed).read_bytes() == b'new':
                    raise engine.Refusal('php_failed_after_start')
                hashes = [digest((web / path).read_bytes()) if (web / path).exists() else None for path in paths]
                return overlay.VERSIONS, 'https://ustart.ru', False, hashes if self.mounted else []

            def lint(self, raw):
                pass

            def stop(self):
                self.running = False

            def start(self):
                self.starts += 1
                self.running = True
                if self.fail_start and self.starts == 1:
                    raise engine.Refusal('cache_purge_failed')

        self_changed = self.changed
        self.host = FixtureHost()
        self.operator = Operator(self.root, self.host)
        self.web = web

    def test_apply_repeat_and_restore_source(self):
        self.assertEqual(self.operator.check()['phase'], 'ready')
        self.assertEqual(self.operator.apply()['phase'], 'active')
        self.assertEqual((self.web / self.added).read_bytes(), b'added')
        self.assertTrue(self.operator.apply()['already_applied'])
        self.assertEqual(self.host.starts, 1)
        self.assertEqual(self.operator.recover()['phase'], 'rolled_back')
        self.assertEqual((self.web / self.changed).read_bytes(), b'old')
        self.assertFalse((self.web / self.added).exists())
        self.assertEqual(self.operator.check()['phase'], 'rolled_back')

    def test_failed_new_runtime_rolls_back_even_if_php_is_broken(self):
        self.host.fail_start = True
        with self.assertRaisesRegex(self.engine.Refusal, 'cache_purge_failed'):
            self.operator.apply()
        self.assertEqual(self.operator.check()['phase'], 'rolled_back')
        self.assertTrue(self.host.running)
        self.assertEqual((self.web / self.changed).read_bytes(), b'old')
        self.assertFalse((self.web / self.added).exists())

    def test_foreign_mount_or_source_refuses_before_outage(self):
        self.host.mounted = False
        with self.assertRaisesRegex(self.engine.Refusal, 'web_mount_source_mismatch'):
            self.operator.apply()
        self.host.mounted = True
        (self.web / self.changed).write_bytes(b'foreign')
        with self.assertRaisesRegex(self.engine.Refusal, 'source_changed'):
            self.operator.apply()
        self.assertEqual(self.host.starts, 0)
        self.assertTrue(self.host.running)
