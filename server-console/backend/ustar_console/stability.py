"""Read-only signals. Never return paths, receipt contents or systemd output."""
import os
from pathlib import Path
import re
import subprocess
import time

from .data import check, epoch, open_regular, safe_json, stamp
from .telegram_views import LABELS

RECEIPT = Path('/var/lib/ustar-infra-one-pass/last-success.json')
DIRECTORY = Path('/srv/ustar-storage/backups/host-state')
NAME = re.compile(r'ustar-control-[0-9]{8}T[0-9]{6}Z-[0-9a-f]{8}\.tar\.gz\.age')
GROUPS = {
    'host_schedule': ('ustar-console-host-state-backup.timer', 'ustar-console-host-state-backup.service'),
    'academy_renewal': ('ustar-academy-cert-renew.timer', 'ustar-academy-cert-renew.service'),
    'connect_workers': ('ustar-connect-notify.service', 'ustar-connect-receiver.service',
                        'ustar-telegram-egress.service'),
}


def signal(key, status, reason):
    return check(key, LABELS[key], 'data' if key.startswith('host_') else 'academy', status, reason, key)


def host_state(now=None):
    saved = safe_json(RECEIPT, owner=0)
    archive = Path(saved['archive'])
    if (archive.parent != DIRECTORY or not NAME.fullmatch(archive.name)
            or saved.get('kind') != 'ustar_config_control_companion' or saved.get('schema') != 1
            or saved.get('success') is not True or saved.get('phase') != 'complete'
            or saved.get('readback_verified') is not True or saved.get('recovery_key_included') is not False
            or saved.get('whole_host_backup') is not False or type(saved.get('bytes')) is not int
            or saved['bytes'] <= 0 or not re.fullmatch('[a-f0-9]{64}', saved.get('sha256',''))):
        raise ValueError('Invalid companion receipt')
    finished = epoch(saved['finished_utc'])
    age = (time.time() if now is None else now) - finished
    if age < -5 or finished < epoch(saved['started_utc']):
        raise ValueError('Invalid companion time')
    if safe_json(archive.with_suffix('.json'), owner=0) != saved:
        return signal('host_state', 'critical', 'receipt_mismatch')
    fd, info = open_regular(archive, owner=0)
    try:
        if info.st_size != saved['bytes'] or info.st_mtime > finished+5:
            return signal('host_state', 'critical', 'receipt_mismatch')
    finally:
        os.close(fd)
    status = 'critical' if age > 48*3600 else 'warning' if age > 26*3600 else 'ok'
    row = signal('host_state', status, 'backup_receipt' if status == 'ok' else 'host_copy_overdue')
    row['source_observed_at'] = stamp(finished)
    return row


def service_checks(command):
    names = [name for group in GROUPS.values() for name in group]
    try:
        raw = command(['/usr/bin/systemctl', 'show', '--no-pager',
                       '--property=Id,LoadState,ActiveState,SubState,Result', *names], timeout=2)
    except (OSError, ValueError, TimeoutError, subprocess.SubprocessError):
        raw = ''
    rows = {}
    for block in raw.strip().split('\n\n'):
        fields = dict(line.split('=', 1) for line in block.splitlines() if '=' in line)
        rows[fields.get('Id')] = fields
    for key, group in GROUPS.items():
        missing = failed = False
        for name in group:
            row = rows.get(name, {})
            state = row.get('ActiveState')
            if row.get('LoadState') != 'loaded' or not state:
                missing = True
            elif state == 'failed' or row.get('Result') not in ('success', None):
                failed = True
            elif name.endswith('.timer'):
                failed |= state != 'active' or row.get('SubState') not in ('waiting', 'running')
            elif key == 'connect_workers':
                failed |= state != 'active' or row.get('SubState') != 'running'
            elif state == 'inactive' and not row.get('Result'):
                missing = True
            elif state not in ('active', 'activating', 'inactive'):
                failed = True
        if failed:
            yield signal(key, 'critical', 'unit_unhealthy')
        elif missing:
            yield signal(key, 'no_data', 'probe_failed')
        else:
            yield signal(key, 'ok', 'measured')


def checks(command):
    try:
        row = host_state()
    except (OSError, ValueError, TypeError, KeyError, OverflowError, RecursionError):
        row = signal('host_state', 'no_data', 'probe_failed')
    return [row, *service_checks(command)]
