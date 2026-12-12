from pathlib import Path
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'scripts/infra'))
import workplace_attention_update as overlay
from route_scorm_patch import Patch, digest


class WorkplaceAttentionOverlayTest(unittest.TestCase):
    def test_apply_and_restore_from_both_baselines(self):
        feed = 'local/ustar/feed.php'
        feature = 'local/ustar/workplace_attention.php'
        originals = {path: b'preserved' for path in overlay.PRESERVED}
        payload = {feed: b'feed with inline actions', feature: b'new feature'}
        baselines = (originals | {feed: b'earlier feed'}, originals | {feed: payload[feed]})
        manifest = {
            'schema': 1, 'application_commit': 'a' * 40,
            'baselines': {ref: {path: Patch.image(raw) for path, raw in data.items()}
                          for ref, data in zip(overlay.BASELINES, baselines)},
            'after': {path: Patch.image(raw) for path, raw in (originals | payload).items()},
            'content': {path: f'source-{index}.php' for index, path in enumerate(payload)},
        }
        files = {overlay.ENGINE: (ROOT / 'scripts/infra' / overlay.ENGINE).read_bytes(),
                 **{manifest['content'][path]: raw for path, raw in payload.items()}}
        for baseline, original in zip(overlay.BASELINES, baselines):
            with self.subTest(baseline=baseline), tempfile.TemporaryDirectory() as folder:
                root = Path(folder)
                engine, Host, Operator = overlay.runtime(manifest, files, baseline)
                engine.LOCKS = ()
                web = root / engine.WEB
                for path, raw in original.items():
                    target = web / path
                    target.parent.mkdir(parents=True, exist_ok=True)
                    target.write_bytes(raw)
                (root / 'var/lib').mkdir(parents=True)

                class FixtureHost(Host):
                    running = True
                    fail_restart = False

                    def identity(self):
                        return {'Id': 'fixture', 'State': {'Running': self.running}}

                    def status(self, paths):
                        return overlay.VERSIONS, 'https://ustart.ru', False, [
                            digest((web / path).read_bytes()) if (web / path).exists() else None for path in paths]

                    def lint(self, raw):
                        pass

                    def stop(self):
                        self.running = False

                    def start(self):
                        self.running = True
                        if self.fail_restart:
                            self.fail_restart = False
                            raise ValueError('failed_restart')

                host = FixtureHost()
                operator = Operator(root, host)
                self.assertEqual(overlay.baseline_on_host(root, engine, manifest), baseline)
                self.assertEqual(operator.check()['phase'], 'ready')
                host.fail_restart = True
                with self.assertRaisesRegex(ValueError, 'failed_restart'):
                    operator.apply()
                self.assertEqual(operator.check()['phase'], 'rolled_back')
                self.assertEqual(operator.apply()['phase'], 'active')
                self.assertTrue(operator.apply()['already_applied'])
                self.assertEqual(overlay.baseline_on_host(root, engine, manifest), baseline)
                self.assertEqual(operator.recover()['phase'], 'rolled_back')
                self.assertEqual((web / feed).read_bytes(), original[feed])
                self.assertFalse((web / feature).exists())
                self.assertTrue(host.running)
