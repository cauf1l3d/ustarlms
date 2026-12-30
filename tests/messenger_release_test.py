"""Exercise the delivered Messenger archive with real files and a simulated host."""

import json
import unittest

import workplace_release_test as installer_fixture


class MessengerReleaseTest(installer_fixture.WorkplaceReleaseTest):
    def setUp(self):
        super().setUp()
        release = self.release
        self.addCleanup(setattr, release, 'PROFILES_STATE', release.PROFILES_STATE)
        release.PROFILES_STATE = self.lab / 'profiles-journal'
        release.PROFILES_STATE.mkdir(mode=0o700)
        self.journal = release.PROFILES_STATE / 'state.json'
        self.write_predecessor('active')
        self.host.core.archive(installer_fixture.REPO, release.PROFILES, self.lab)
        self.baseline = self.host.manifest['before'][release.PROFILES]
        self.chat_table = None
        self.profiles_tables = ['present', 'present']
        test_php = self.host.php

        def php(args, reason, **kwargs):
            if args == ['-r', release.PROFILE_SCHEMA_CHECK]:
                return json.dumps(self.profiles_tables).encode()
            if args == ['-r', release.CHAT_SCHEMA_CHECK]:
                actual = 'present' if self.runtime['version'] == release.AFTER else 'absent'
                return json.dumps(self.chat_table or actual).encode()
            return test_php(args, reason, **kwargs)

        self.host.php = php

    def write_predecessor(self, step):
        release = self.release
        self.journal.write_text(json.dumps({'package': release.PROFILES_MANIFEST,
                                            'baseline': release.ASSIGNMENT, 'step': step}))
        self.journal.chmod(0o600)

    def test_previous_release_must_be_active(self):
        self.write_predecessor('migration')
        with self.assertRaisesRegex(self.engine.Refused, 'profiles_installation_not_confirmed'):
            self.transaction.upgrade()
        self.assertEqual(self.runtime['copies'], 0)

    def test_missing_personal_models_fail_before_backup(self):
        self.profiles_tables = ['present', 'absent']
        with self.assertRaisesRegex(self.engine.Refused, 'position_profile_schema_missing'):
            self.transaction.upgrade()
        self.assertEqual(self.runtime['copies'], 0)

    def test_existing_chat_table_is_refused_at_preflight(self):
        self.chat_table = 'present'
        with self.assertRaisesRegex(self.engine.Refused, 'unexpected_messenger_schema'):
            self.transaction.upgrade()
        self.assertEqual(self.runtime['copies'], 0)

    def test_recover_if_schema_exists_before_moodle_savepoint(self):
        upgrade = self.host.upgrade_database

        def interrupt():
            self.chat_table = 'present'
            raise self.engine.Refused('fixture_interrupted_before_savepoint')

        self.host.upgrade_database = interrupt
        with self.assertRaisesRegex(self.engine.Refused, 'fixture_interrupted_before_savepoint'):
            self.transaction.upgrade()
        self.assertEqual(self.transaction.check()['step'], 'migration')
        self.host.upgrade_database = upgrade
        self.assertEqual(self.transaction.recover()['phase'], 'active')
        self.assertEqual(self.runtime['copies'], 1)

    def test_active_release_requires_chat_indexes(self):
        self.assertEqual(self.transaction.upgrade()['phase'], 'active')
        self.chat_table = 'invalid'
        with self.assertRaisesRegex(self.engine.Refused, 'messenger_schema_missing'):
            self.transaction.check()


if __name__ == '__main__':
    unittest.main()
