#!/usr/bin/env python3
"""Drain Moodle's Web Push queue in short passes under the managed backup lock."""

import fcntl
import os
from pathlib import Path
import re
import signal
import stat
import subprocess
from time import monotonic, sleep


BACKUP_DIR = Path('/run/ustar-backup')
DOCKER = ('/usr/bin/docker', '--host', 'unix:///var/run/docker.sock')
COMMAND = (*DOCKER, 'exec', '-u', 'www-data', 'ustar_moodle',
           '/usr/bin/timeout', '--kill-after=1s', '14s', 'php',
           '/var/www/html/admin/cli/adhoc_task.php', '--execute',
           '--keep-alive=4', '--taskslimit=1', r'--classname=\local_ustar\task\send_webpush')


def trusted(info, uid, directory=False):
    if directory:
        correct_type = stat.S_ISDIR(info.st_mode)
        mode = 0o700
    else:
        correct_type = stat.S_ISREG(info.st_mode) and info.st_nlink == 1
        mode = 0o600
    if not (correct_type and info.st_uid == uid and stat.S_IMODE(info.st_mode) == mode):
        raise ValueError('unsafe_backup_lock_path')


def run_pass(folder=BACKUP_DIR, command=COMMAND, *, stopping=lambda: False):
    uid = os.geteuid()
    folder.mkdir(mode=0o700, exist_ok=True)
    trusted(folder.lstat(), uid, directory=True)
    fd = os.open(folder / 'lock', os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW | os.O_NONBLOCK, 0o600)
    try:
        trusted(os.fstat(fd), uid)
        try:
            fcntl.flock(fd, fcntl.LOCK_SH | fcntl.LOCK_NB)
        except BlockingIOError:
            return 'backup_lock_busy'
        if stopping():
            return 'stopping'
        output = subprocess.run(command, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                                stderr=subprocess.STDOUT, timeout=22, check=False)
    finally:
        os.close(fd)

    if output.returncode in (124, 137):
        return 'pass_deadline'
    if output.returncode != 0:
        return f'worker_exit_{output.returncode}'
    log = output.stdout.decode(errors='replace')
    if 'Adhoc task failed:' in log:
        code = re.search(r'\(HTTP ([0-9]{1,3})\)', log)
        return f'task_failed_http_{code[1]}' if code else 'task_failed'
    if 'USTAR Web Push: уведомление принято службой доставки.' in log:
        return 'provider_accepted'
    if 'Adhoc task complete:' in log:
        return 'task_complete'
    if 'Concurrency limit reached' in log:
        return 'moodle_runner_limit'
    return 'idle'


def main():
    os.umask(0o077)
    stopped = False

    def request_stop(*_):
        nonlocal stopped
        stopped = True

    for sig in (signal.SIGTERM, signal.SIGINT):
        signal.signal(sig, request_stop)
    print('ustar_webpush_runner started', flush=True)
    last_warning, warned_at = None, 0.0
    while not stopped:
        try:
            result = run_pass(stopping=lambda: stopped)
        except subprocess.TimeoutExpired:
            result = 'docker_deadline'
        except (OSError, ValueError):
            result = 'runner_environment_unavailable'
        if result in {'provider_accepted', 'task_complete'}:
            print(f'ustar_webpush_runner {result}', flush=True)
        normal = result in {'idle', 'provider_accepted', 'task_complete', 'backup_lock_busy', 'stopping'}
        if normal:
            last_warning = None
        elif result != last_warning or monotonic() - warned_at >= 60:
            print(f'ustar_webpush_runner {result}', flush=True)
            last_warning, warned_at = result, monotonic()
        # Backups retry their exclusive lock every 200 ms. Leave a gap after each pass.
        if not stopped:
            sleep(0.3 if normal else 3.0)


if __name__ == '__main__':
    main()
