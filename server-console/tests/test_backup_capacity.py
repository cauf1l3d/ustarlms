"""Backup receipts and managed quota on a synthetic disk, without Docker or systemd."""
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch
import os
import json
from ustar_console import collector as c


class BackupCapacity(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.name = 'ustar-recovery-20261213T154118Z-a0827d24.tar.gz.age'
        self.folder = self.root/'backups/managed'
        self.folder.mkdir(parents=True)
        self.archive = self.folder/self.name
        self.archive.write_bytes(bytes(20))
        (self.folder/(self.name+'.json')).write_bytes(bytes(5))

    def test_quota(self):
        self.assertEqual(c.backup_capacity(self.folder, 100, 20),
                         dict(quota_bytes=100, quota_free_bytes=75, archive_count=1, quota_low=False))
        self.assertTrue(c.backup_capacity(self.folder, 30, 1)['quota_low'])
        self.assertTrue(c.backup_capacity(self.folder, 45, 20)['quota_low'])
        self.assertEqual(c.backup_capacity(self.folder, None, 20), {})
        (self.folder/self.name.replace('a0827d24','11111111')).symlink_to(self.archive)
        self.assertEqual(c.backup_capacity(self.folder, 100, 20), {})

    def test_failed_phase_and_running(self):
        now = self.archive.stat().st_mtime
        saved = dict(success=True, phase='complete', finished_utc=c.stamp(now),
                     budget=dict(managed_export_quota_bytes=100),
                     manifest=dict(file=self.name, bytes=20, sha256='a'*64,
                                   hdd_uuid=c.HDD_UUID, readback_verified=True))
        attempt = dict(success=False, phase='encrypt')
        info = list(self.archive.stat())
        info[4] = 0
        with patch.object(c, 'HDD', self.root), patch.object(c, 'BACKUP', self.root), \
             patch.object(c, 'open_regular', side_effect=lambda *a, **k: (os.open(self.archive, os.O_RDONLY), os.stat_result(info))), \
             patch.object(c, 'safe_json', side_effect=lambda p, owner: saved if 'success' in p.name else attempt):
            self.assertEqual(c.backup(now)['status'], 'ok')
            attempt.update(error_type='PRIVATE', finished_utc=c.stamp(now))
            result = c.backup(now)
            self.assertEqual(result['attempt_phase'], 'encrypt')
            self.assertTrue(result['attempt_failed'])
            self.assertEqual(result['status'], 'warning')
            self.assertNotIn('PRIVATE', json.dumps(result))
            self.assertEqual(c.backup(now+180000)['status'], 'critical')
            attempt.update(success=True, phase='complete')
            saved['budget']['managed_export_quota_bytes'] = 30
            self.assertEqual(c.backup(now)['status'], 'warning')
