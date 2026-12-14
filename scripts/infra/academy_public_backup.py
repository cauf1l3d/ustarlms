#!/usr/bin/env python3
"""Run the installed HDD backup operators with the public HTTPS readiness check."""

import argparse
from contextlib import contextmanager
import hashlib
import http.client
import os
from pathlib import Path
import re
import socket
import ssl
import stat
import sys
import time
from types import ModuleType
from urllib.parse import urljoin, urlsplit


HOST = 'ustart.ru'
ORIGIN = 'https://' + HOST
CERTIFICATE = Path('/etc/letsencrypt/live/ustart.ru/cert.pem')
CERT_ARCHIVE = Path('/etc/letsencrypt/archive/ustart.ru')
CA_BUNDLE = '/etc/ssl/certs/ca-certificates.crt'
PRODUCER = Path('/usr/local/sbin/USTAR_HDD_BACKUP_20261006.py')
PRODUCER_SHA = 'a604fbcd6a0733d29142bb3130dc4bea2e7da1797c6995699d9d5516f21b05c3'
SCHEDULER = Path('/usr/local/sbin/USTAR_HDD_SCHEDULE_20261006.py')
SCHEDULER_SHA = 'a97039a8111dfa4d68fa0a851e17dec9a82d8f1096b7b61b8a71609859134e8c'


class Refusal(RuntimeError):
    pass


def require(condition, reason):
    if not condition:
        raise Refusal(reason)


def trusted_parents(path):
    for parent in path.parents:
        info = parent.lstat()
        require(stat.S_ISDIR(info.st_mode) and info.st_uid == 0 and not info.st_mode & 0o022,
                'Untrusted readiness directory')


def trusted_read(path, limit):
    trusted_parents(path)
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as stream:
        info = os.fstat(stream.fileno())
        require(stat.S_ISREG(info.st_mode) and info.st_uid == 0 and info.st_nlink == 1
                and not info.st_mode & 0o022 and info.st_size <= limit, 'Untrusted readiness file')
        data = stream.read(limit + 1)
    require(len(data) <= limit, 'Readiness file exceeds size limit')
    return data


def certbot_leaf():
    trusted_parents(CERTIFICATE)
    info = CERTIFICATE.lstat()
    require(stat.S_ISLNK(info.st_mode) and info.st_uid == 0, 'Untrusted Certbot certificate link')
    target = Path(os.path.normpath(CERTIFICATE.parent / CERTIFICATE.readlink()))
    require(target.parent == CERT_ARCHIVE and re.fullmatch(r'cert[1-9][0-9]*\.pem', target.name),
            'Unexpected Certbot certificate lineage')
    return ssl.PEM_cert_to_DER_cert(trusted_read(target, 65536).decode('ascii'))


def https_ready():
    leaf = certbot_leaf()
    ctx = ssl.create_default_context(cafile=CA_BUNDLE)
    path = '/login/index.php'
    for _ in range(4):
        with socket.create_connection(('127.0.0.1', 443), timeout=4) as sock:
            with ctx.wrap_socket(sock, server_hostname=HOST) as stream:
                require(stream.getpeercert(binary_form=True) == leaf, 'Unexpected live Certbot certificate')
                stream.sendall(f'GET {path} HTTP/1.1\r\nHost: {HOST}\r\nConnection: close\r\n\r\n'.encode('ascii'))
                with http.client.HTTPResponse(stream) as response:
                    response.begin()
                    if response.status == 200:
                        cookies = [value for name, value in response.getheaders()
                                   if name.lower() == 'set-cookie' and value.lower().startswith('moodlesession')]
                        require(cookies and all(re.search(r';\s*secure(?:;|$)', value, re.I) for value in cookies),
                                'HTTPS session cookie is not Secure')
                        require(len(response.read(2 * 1024 * 1024 + 1)) <= 2 * 1024 * 1024,
                                'HTTPS readiness response too large')
                        return {'login_http': 200, 'transport': 'https', 'TLS_leaf_verified': True,
                                'secure_session_cookie': True, 'authenticated_business_acceptance': False}
                    require(response.status in (301, 302, 303) and response.getheader('Location'),
                            'HTTPS login readiness failed')
                    dest = urlsplit(urljoin(ORIGIN + path, response.getheader('Location')))
                    require(dest.scheme == 'https' and dest.netloc == HOST, 'Unexpected HTTPS redirect')
                    path = (dest.path or '/') + ('?' + dest.query if dest.query else '')
                    require(all(32 < ord(char) < 127 for char in path), 'Invalid redirect request target')
    raise Refusal('HTTPS readiness redirect loop')


def wait_for_https():
    for attempt in range(15):
        try:
            return https_ready()
        except (Refusal, OSError, ValueError, http.client.HTTPException) as exc:
            if attempt == 14:
                reason = str(exc) if isinstance(exc, Refusal) else type(exc).__name__
                raise Refusal('Public HTTPS login readiness failed: ' + reason) from None
            time.sleep(1)


def load_operator(path, digest):
    raw = trusted_read(path, 256 * 1024)
    require(hashlib.sha256(raw).hexdigest() == digest, 'Installed backup operator SHA mismatch')
    module = ModuleType(path.stem)
    module.__file__ = str(path)
    exec(compile(raw, str(path), 'exec'), module.__dict__)
    return module


def schedule_lock(producer, scheduler):
    """Adapt only the scheduler's private producer instance, before capture."""
    original = producer.backup_lock

    @contextmanager
    def acquire():
        start = time.monotonic()
        entered = False
        try:
            with original(wait=180):
                entered = True
                require(scheduler.in_window(scheduler.now()), 'scheduled_window_closed_before_preflight')
                print(f'HDD_SCHEDULE_LOCK_ACQUIRED_SECONDS={time.monotonic() - start:.2f}', flush=True)
                yield
        except producer.Refusal as exc:
            if not entered and str(exc) == 'Backup/cron lock busy; no container was stopped':
                raise Refusal('scheduled_backup_lock_timeout_before_preflight') from None
            raise

    return acquire


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=('probe', 'run', 'after-service', 'recover-if-needed', 'backup', 'recover'))
    parser.add_argument('--acknowledge-outage', action='store_true')
    args = parser.parse_args()
    if os.geteuid() != 0:
        parser.error('Run with sudo')
    if args.acknowledge_outage != (args.action == 'backup'):
        parser.error('Use --acknowledge-outage with backup')
    os.umask(0o077)
    if args.action == 'probe':
        https_ready()
        print('USTART_HTTPS_READY=PASS')
        return

    if args.action in ('backup', 'recover'):
        producer = load_operator(PRODUCER, PRODUCER_SHA)
        producer.http_ready = wait_for_https
        sys.argv = [str(PRODUCER), '--' + args.action]
        if args.acknowledge_outage:
            sys.argv.append('--acknowledge-outage')
        producer.main()
        return

    scheduler = load_operator(SCHEDULER, SCHEDULER_SHA)
    producer = scheduler.load_producer()
    producer.http_ready = wait_for_https
    if args.action == 'run':
        producer.backup_lock = schedule_lock(producer, scheduler)
    handlers = {'run': scheduler.run, 'after-service': scheduler.after_service,
                'recover-if-needed': scheduler.resume_if_needed}
    handlers[args.action](producer)


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        reason = str(error) if isinstance(error, Refusal) else type(error).__name__
        print('USTART_PUBLIC_BACKUP_FAILED=' + reason, file=sys.stderr, flush=True)
        sys.exit(1)
