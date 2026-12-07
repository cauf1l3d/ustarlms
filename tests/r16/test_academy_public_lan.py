"""Fail-closed LAN vhost and cutover rollback contract."""

import importlib.util
import json
from pathlib import Path
import socket
import tempfile
from types import SimpleNamespace
import unittest
from unittest import mock


ROOT = Path(__file__).resolve().parents[2]
SPEC = importlib.util.spec_from_file_location('public_lan', ROOT / 'scripts/infra/academy_public_lan.py')
lan = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(lan)


class CutoverTests(unittest.TestCase):
    def setUp(self):
        root = Path(self.enterContext(tempfile.TemporaryDirectory()))
        self.enterContext(mock.patch.object(lan, 'STATE', root / 'state'))
        self.enterContext(mock.patch.object(lan, 'SITE', root / 'public.conf'))
        self.enterContext(mock.patch.object(lan, 'ENABLED', root / 'public.enabled'))
        self.cutover = object.__new__(lan.Cutover)
        self.cutover.receipt = lan.STATE / 'transaction.json'
        self.cutover.paths = {'moodle': root / 'config.php', 'public_tls': lan.SITE,
                              'schedule': root / 'service.d' / 'cutover.conf'}
        self.base = {'moodle': b'local', 'public_tls': b'original'}
        for name, raw in self.base.items():
            self.cutover.paths[name].write_bytes(raw)
        self.changes = {'moodle': b'public', 'public_tls': b'LAN only', 'schedule': b'backup'}
        self.runtime = {'config': '/var/www/html/config.php', 'id': 'test'}
        self.cutover.checked_moodle_sha = lan.digest(self.base['moodle'])
        self.legacy_state = {'phase': 'active', 'files': {'config': {'after': self.cutover.checked_moodle_sha}}}

        def capture(name, path, folder):
            raw = path.read_bytes()
            (folder / (name + '.before')).write_bytes(raw)
            return {'before': lan.digest(raw)}

        self.cutover.manager = SimpleNamespace(read=lambda p, *_: p.read_bytes(), capture=capture,
                                               replace=lambda p, raw, _: p.write_bytes(raw),
                                               verify=mock.Mock(), load=lambda: self.legacy_state)
        self.cutover.lib = SimpleNamespace(directory=lambda p, *_: p.mkdir(parents=True, exist_ok=True),
                                           atomic=lambda p, raw: p.write_bytes(raw), sync_directory=mock.Mock())
        self.cutover.reload = mock.Mock()
        self.cutover.health = mock.Mock()

    def test_apply_and_rollback(self):
        self.cutover.apply(self.changes, [], None, self.runtime)
        self.assertEqual(lan.ENABLED.readlink(), lan.SITE)
        self.assertEqual(lan.SITE.read_bytes(), self.changes['public_tls'])
        record = json.loads(self.cutover.receipt.read_bytes())
        self.assertEqual(record['phase'], 'active')
        self.cutover.rollback(record, self.runtime)
        self.assert_restored()

    def test_failed_login_restores_previous_site(self):
        self.cutover.health.side_effect = lan.Refusal('login_failed')
        with self.assertRaisesRegex(lan.Refusal, 'login_failed'):
            self.cutover.apply(self.changes, [], None, self.runtime)
        self.assert_restored()

    def test_existing_settings_outside_managed_https_stanza_are_preserved(self):
        marker = b'// Managed Moodle HTTPS'
        self.cutover.legacy = SimpleNamespace(MARKER=marker)
        settings = b"$CFG->test_setting = 'already deployed';\n"
        current = settings + b'\n'.join((marker, lan.LOCAL_WWWROOT, b'$CFG->sslproxy = true;',
                                        b'$CFG->cookiesecure = true;', b''))
        original_digest = self.legacy_state['files']['config']['after']
        self.cutover.verify_local_configuration(self.legacy_state, current)
        checked = self.cutover.manager.verify.call_args.args[0]
        self.assertEqual(checked['files']['config']['after'], lan.digest(current))
        self.assertEqual(self.legacy_state['files']['config']['after'], original_digest)
        self.assertTrue(lan.change_once(current, lan.LOCAL_WWWROOT, lan.PUBLIC_WWWROOT, 'missing').startswith(settings))
        modified_stanza = current.replace(b'$CFG->sslproxy = true;', b'$CFG->sslproxy = false;')
        with self.assertRaisesRegex(lan.Refusal, 'managed_moodle_https_stanza_changed'):
            self.cutover.verify_local_configuration(self.legacy_state, modified_stanza)

    def test_moodle_change_between_prepare_and_snapshot_is_refused(self):
        self.cutover.paths['moodle'].write_bytes(b'changed after preflight')
        with self.assertRaisesRegex(lan.Refusal, 'moodle_config_changed_after_check'):
            self.cutover.apply(self.changes, [], None, self.runtime)
        self.assertFalse(lan.ENABLED.is_symlink())
        self.assertFalse(self.cutover.receipt.exists())
        self.assertEqual(self.cutover.paths['moodle'].read_bytes(), b'changed after preflight')

    def assert_restored(self):
        self.assertFalse(lan.ENABLED.is_symlink())
        self.assertFalse(self.cutover.paths['schedule'].exists())
        for name, raw in self.base.items():
            self.assertEqual(self.cutover.paths[name].read_bytes(), raw)
        self.assertEqual(json.loads(self.cutover.receipt.read_bytes())['phase'], 'rolled_back')

    def test_public_dns_refused_and_local_dns_accepted(self):
        def resolver(address):
            return [(socket.AF_INET, socket.SOCK_STREAM, 6, '', (address, 443))]

        with mock.patch.object(lan.socket, 'getaddrinfo', return_value=resolver('45.129.200.98')):
            with self.assertRaisesRegex(lan.Refusal, 'office_dns_does_not_point_to_server1'):
                self.cutover.check_dns()
        with mock.patch.object(lan.socket, 'getaddrinfo', return_value=resolver(lan.LAN_IP)):
            self.cutover.check_dns()

    def test_lan_policy_keeps_bridge_denied(self):
        raw = (ROOT / 'scripts/infra/apache/ustart.ru.conf').read_bytes()
        candidate = lan.restrict_site(raw)
        self.assertIn(b'<RequireAll>', candidate)
        self.assertIn(lan.LAN_RULE.strip(), candidate)
        self.assertIn(b'Require all denied', candidate)
        with self.assertRaisesRegex(lan.Refusal, 'prepared_vhost_changed'):
            lan.restrict_site(candidate)

    def test_public_site_is_canonical_and_legacy_site_stays_local(self):
        raw = (ROOT / 'scripts/infra/apache/ustart.ru.conf').read_bytes()
        self.assertEqual(lan.restrict_site(raw, 'public'), raw)
        inherited = lan.LEGACY_VHOST + b'</VirtualHost>\n' + lan.LEGACY_BRIDGE
        changed = lan.render_legacy(inherited, True, 'public')
        self.assertTrue(changed.startswith(lan.LEGACY_VHOST + lan.LEGACY_LAN_GUARD))
        self.assertIn(lan.PUBLIC_BRIDGE, changed)


if __name__ == '__main__':
    unittest.main()
