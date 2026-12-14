"""The cutover readiness check against a real loopback TLS listener."""

import http.server
import importlib.util
from pathlib import Path
import socket
import ssl
import subprocess
import tempfile
import threading
from types import SimpleNamespace
import unittest
from unittest import mock


ROOT = Path(__file__).resolve().parents[2]
SPEC = importlib.util.spec_from_file_location('public_backup', ROOT / 'scripts/infra/academy_public_backup.py')
backup = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(backup)


class Login(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        self.server.requests.append((self.path, self.headers['Host']))
        if self.path == '/login/index.php':
            self.send_response(302)
            self.send_header('Location', self.server.redirect)
        else:
            self.send_response(200)
            self.send_header('Set-Cookie', self.server.cookie)
        self.end_headers()

    def log_message(self, *_):
        pass


class PublicBackupTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        directory = Path(cls.enterClassContext(tempfile.TemporaryDirectory()))
        cls.cert, key = directory / 'cert.pem', directory / 'key.pem'
        subprocess.run(['openssl', 'req', '-new', '-newkey', 'rsa:2048', '-nodes', '-x509', '-days', '1',
                        '-subj', '/CN=ustart.ru', '-addext', 'subjectAltName=DNS:ustart.ru',
                        '-out', cls.cert, '-keyout', key], check=True, capture_output=True)
        cls.leaf = ssl.PEM_cert_to_DER_cert(cls.cert.read_text())
        cls.server = cls.enterClassContext(http.server.ThreadingHTTPServer(('127.0.0.1', 0), Login))
        tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        tls.num_tickets = 0
        tls.load_cert_chain(cls.cert, key)
        cls.server.socket = tls.wrap_socket(cls.server.socket, server_side=True)
        thread = threading.Thread(target=cls.server.serve_forever, daemon=True)
        thread.start()
        cls.addClassCleanup(thread.join, 3)
        cls.addClassCleanup(cls.server.shutdown)

    def setUp(self):
        self.server.requests = []
        self.server.redirect = '/login/check.php?lang=ru'
        self.server.cookie = 'MoodleSession=test; Path=/; Secure; HttpOnly'
        connect = socket.create_connection

        def loopback(address, timeout):
            self.assertEqual(address, ('127.0.0.1', 443))
            return connect(self.server.server_address, timeout)

        self.enterContext(mock.patch.object(backup.socket, 'create_connection', side_effect=loopback))
        self.enterContext(mock.patch.object(backup, 'CA_BUNDLE', str(self.cert)))
        self.leaf_mock = self.enterContext(mock.patch.object(backup, 'certbot_leaf', return_value=self.leaf))

    def test_https_login_and_canonical_redirect(self):
        self.assertEqual(backup.https_ready()['login_http'], 200)
        self.assertEqual(self.server.requests, [('/login/index.php', 'ustart.ru'),
                                               ('/login/check.php?lang=ru', 'ustart.ru')])

    def test_rejects_cross_origin_redirect_and_insecure_cookie(self):
        self.server.redirect = 'https://ustar.local/login/index.php'
        with self.assertRaisesRegex(backup.Refusal, 'Unexpected HTTPS redirect'):
            backup.https_ready()
        self.assertEqual(len(self.server.requests), 1)
        self.server.redirect = '/login/check.php'
        self.server.cookie = 'MoodleSession=test; Path=/'
        with self.assertRaisesRegex(backup.Refusal, 'cookie is not Secure'):
            backup.https_ready()

    def test_rejects_certificate_not_matching_lineage(self):
        self.leaf_mock.return_value = b'other certificate'
        with self.assertRaisesRegex(backup.Refusal, 'Unexpected live Certbot certificate'):
            backup.https_ready()
        self.assertEqual(self.server.requests, [])

    def test_scheduled_run_reuses_pinned_producer_with_new_readiness(self):
        producer = SimpleNamespace(backup_lock=mock.Mock())
        scheduler = mock.Mock()
        scheduler.load_producer.return_value = producer
        with mock.patch.object(backup, 'load_operator', return_value=scheduler) as load, \
                mock.patch.object(backup.os, 'geteuid', return_value=0), \
                mock.patch.object(backup.os, 'umask'), mock.patch.object(backup.sys, 'argv', ['backup', 'run']):
            backup.main()
        load.assert_called_once_with(backup.SCHEDULER, backup.SCHEDULER_SHA)
        scheduler.run.assert_called_once_with(producer)
        self.assertIs(producer.http_ready, backup.wait_for_https)
        self.assertEqual(producer.backup_lock.__name__, 'acquire')


class ScheduleLockTest(unittest.TestCase):
    def setUp(self):
        self.err = type('Refusal', (RuntimeError,), {})
        self.lock = mock.MagicMock()
        self.scheduler = mock.Mock()
        self.producer = SimpleNamespace(backup_lock=self.lock, Refusal=self.err)
        self.acquire = backup.schedule_lock(self.producer, self.scheduler)

    def test_one_capture_inside_original_lock(self):
        with self.acquire():
            self.lock.assert_called_once_with(wait=180)
            self.lock.return_value.__exit__.assert_not_called()
        self.lock.return_value.__exit__.assert_called_once()

    def test_reject_expired_window_and_release(self):
        self.scheduler.in_window.return_value = False
        with self.assertRaisesRegex(backup.Refusal, 'scheduled_window_closed'):
            with self.acquire():
                self.fail('out of window')
        self.lock.return_value.__exit__.assert_called_once()

    def test_distinguish_lock_timeout(self):
        self.lock.return_value.__enter__.side_effect = self.err('Backup/cron lock busy; no container was stopped')
        with self.assertRaisesRegex(backup.Refusal, 'scheduled_backup_lock_timeout'):
            with self.acquire():
                self.fail('busy')
        self.lock.assert_called_once()

    def test_never_retry_capture_or_relabel_other_errors(self):
        with self.assertRaises(self.err):
            with self.acquire():
                raise self.err('Backup/cron lock busy; no container was stopped')
        self.lock.assert_called_once()
        self.lock.return_value.__enter__.side_effect = self.err('untrusted lock')
        with self.assertRaisesRegex(self.err, 'untrusted lock'):
            with self.acquire():
                self.fail('unsafe')

    def test_other_modes_keep_original_lock(self):
        self.scheduler.load_producer.return_value = self.producer
        self.producer.main = mock.Mock()
        for mode in ('after-service', 'recover-if-needed', 'recover', 'backup'):
            argv = ['backup', mode] + (['--acknowledge-outage'] if mode == 'backup' else [])
            operator = self.producer if mode in ('backup', 'recover') else self.scheduler
            with mock.patch.object(backup, 'load_operator', return_value=operator), \
                    mock.patch.object(backup.os, 'geteuid', return_value=0), \
                    mock.patch.object(backup.os, 'umask'), mock.patch.object(backup.sys, 'argv', argv):
                backup.main()
            self.assertIs(self.producer.backup_lock, self.lock)


if __name__ == '__main__':
    unittest.main()
