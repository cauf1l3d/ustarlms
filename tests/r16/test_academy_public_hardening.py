"""Moodle profile preservation and transactional security rollback."""

import copy
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
from unittest import mock


ROOT = Path(__file__).resolve().parents[2]
SPEC = importlib.util.spec_from_file_location('hardening', ROOT / 'scripts/infra/academy_public_hardening.py')
security = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(security)


def settings(**overrides):
    result = {key: {'stored': None, 'effective': None, 'forced': False} for key in security.SETTINGS}
    for key, value in overrides.items():
        result[key].update(stored=str(value), effective=value)
    return result


class HardeningTests(unittest.TestCase):
    def test_baseline_sets_bounded_lockout_and_cli_cron(self):
        changes, warnings = security.policy(settings())
        self.assertEqual(warnings, [])
        self.assertEqual({name: row['value'] for name, row in changes.items()},
                         {'lockoutthreshold': '10', 'lockoutwindow': '900', 'lockoutduration': '900', 'cronclionly': '1'})

    def test_stricter_settings_are_kept_and_php_overrides_are_reported(self):
        existing = settings(lockoutthreshold=5, lockoutwindow=1800, lockoutduration=1800, cronclionly=1)
        self.assertEqual(security.policy(existing), ({}, []))
        forced = settings(cronclionly=1)
        forced['lockoutwindow']['forced'] = True
        self.assertEqual(security.policy(forced), ({}, ['login_lockout_forced_in_config_php']))
        self.assertEqual(set(security.policy(settings(lockoutthreshold=20, cronclionly=1))[0]), {'lockoutthreshold'})

    def test_moodle_failure_removes_apache_files_and_rolls_back_settings(self):
        base = Path(self.enterContext(tempfile.TemporaryDirectory()))
        for name in ('STATE', 'AVAILABLE', 'ENABLED', 'HOOK'):
            self.enterContext(mock.patch.object(security, name, base / name))
        live = settings(cronclionly=1)
        baseline = copy.deepcopy(live)
        manual_error = True

        def db(changes=None):
            nonlocal manual_error
            if changes:
                for key, row in changes.items():
                    self.assertEqual(live[key]['stored'], row['expected'])
                    live[key].update(stored=row['value'], effective=row['value'])
                if manual_error:
                    manual_error = False
                    raise security.Refusal('unexpected_moodle_exit_after_commit')
            return {'settings': live}

        headers = {name.lower(): [value] for name, value in security.HEADERS.items()}
        with mock.patch.object(security, 'trusted_parents'), mock.patch.object(security, 'reload_apache'), \
                mock.patch.object(security, 'moodle', side_effect=db), \
                mock.patch.object(security, 'read', side_effect=Path.read_bytes), \
                mock.patch.object(security, 'https_headers', return_value=headers):
            changes, warnings = security.policy(live)
            with self.assertRaisesRegex(security.Refusal, 'unexpected_moodle_exit_after_commit'):
                security.apply(changes, warnings, list(security.HEADERS))
        self.assertEqual(live, baseline)
        for name in ('AVAILABLE', 'ENABLED', 'HOOK'):
            self.assertFalse((base / name).exists())
        self.assertEqual(json.loads(security.STATE.read_text())['phase'], 'rolled_back')


if __name__ == '__main__':
    unittest.main()
