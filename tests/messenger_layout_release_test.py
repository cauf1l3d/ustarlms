"""Verify the Messenger layout payload, previous release guard and recovery."""

import json
import unittest

import workplace_release_test as installer_fixture


class MessengerLayoutReleaseTest(installer_fixture.WorkplaceReleaseTest):
    def setUp(self):
        super().setUp()
        release = self.release
        self.addCleanup(setattr, release, 'MESSENGER_STATE', release.MESSENGER_STATE)
        release.MESSENGER_STATE = self.lab / 'messenger-journal'
        release.MESSENGER_STATE.mkdir(mode=0o700)
        self.journal = release.MESSENGER_STATE / 'state.json'
        self.journal.write_text(json.dumps({'package': release.MESSENGER_MANIFEST,
                                            'baseline': release.PROFILES, 'step': 'active'}))
        self.journal.chmod(0o600)
        self.host.core.archive(installer_fixture.REPO, release.MESSENGER, self.lab)
        self.chat_table = 'present'
        previous_php = self.host.php

        def php(args, reason, **kwargs):
            if args == ['-r', release.PROFILE_SCHEMA_CHECK]:
                return b'["present", "present"]'
            if args == ['-r', release.CHAT_SCHEMA_CHECK]:
                return json.dumps(self.chat_table).encode()
            return previous_php(args, reason, **kwargs)

        self.host.php = php

    def test_previous_messenger_journal_is_required(self):
        self.journal.unlink()
        with self.assertRaisesRegex(self.engine.Refused, 'missing_messenger_journal'):
            self.transaction.upgrade()
        self.assertEqual(self.runtime['copies'], 0)

    def test_missing_chat_schema_refuses_upgrade(self):
        self.chat_table = 'absent'
        with self.assertRaisesRegex(self.engine.Refused, 'messenger_schema_missing'):
            self.transaction.upgrade()
        self.assertEqual(self.runtime['copies'], 0)


if __name__ == '__main__':
    unittest.main()
