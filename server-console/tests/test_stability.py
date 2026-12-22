import json
import os

import pytest

from ustar_console import alerts, data, notifier_control, stability as s


@pytest.fixture
def copy(tmp_path, monkeypatch):
    folder = tmp_path/'copies'
    folder.mkdir()
    path = folder/'ustar-control-20261222T010000Z-1234abcd.tar.gz.age'
    path.write_bytes(b'fake')
    now = path.stat().st_mtime
    receipt = dict(schema=1, kind='ustar_config_control_companion', phase='complete',
                   success=True, readback_verified=True, recovery_key_included=False,
                   whole_host_backup=False, archive=str(path), bytes=4, sha256='a'*64,
                   started_utc=data.stamp(now-2), finished_utc=data.stamp(now), private='NOT_FOR_UI')
    monkeypatch.setattr(s, 'DIRECTORY', folder)
    monkeypatch.setattr(s, 'RECEIPT', tmp_path/'latest.json')
    for target in [s.RECEIPT, path.with_suffix('.json')]:
        target.write_text(json.dumps(receipt))
    monkeypatch.setattr(s,'safe_json',lambda p,owner: data.safe_json(p))
    monkeypatch.setattr(s,'open_regular',lambda p,owner: data.open_regular(p))
    return now, path


@pytest.mark.parametrize('hours,status', [(1,'ok'), (26,'ok'), (27,'warning'), (49,'critical')])
def test_age_and_redaction(copy, hours, status):
    now, path = copy
    row = s.host_state(round(now,6)+3600*hours)
    assert row['status'] == status
    assert path.name not in json.dumps(row) and 'NOT_FOR_UI' not in json.dumps(row)


@pytest.mark.parametrize('case', ['sidecar','size','mtime'])
def test_archive_mismatch(copy, case):
    now, path = copy
    if case == 'sidecar':
        path.with_suffix('.json').write_text('{}')
    elif case == 'mtime':
        os.utime(path, (now+20,now+20))
    else:
        path.write_bytes(b'x')
    assert s.host_state(now)['reason_code'] == 'receipt_mismatch'


def units(argv, timeout):
    result = []
    for name in argv[4:]:
        state, sub = ('active','waiting') if name.endswith('.timer') else (
            ('active','running') if name in s.GROUPS['connect_workers'] else ('inactive','dead'))
        result.append(f'Id={name}\nActiveState={state}\nSubState={sub}\nLoadState=loaded\nResult=success')
    return '\n\n'.join(result)


def test_service_transitions(copy):
    assert [r['status'] for r in s.checks(units)] == ['ok']*4
    def failures(argv,timeout):
        return units(argv,timeout).replace('active\nSubState=running','inactive\nSubState=dead').replace(
            'renew.service\nActiveState=inactive','renew.service\nActiveState=failed')
    assert [r['status'] for r in s.checks(failures)] == ['ok','ok','critical','critical']
    copy[1].unlink()
    assert [r['status'] for r in s.checks(units)] == ['no_data','ok','ok','ok']
    assert [r['status'] for r in s.checks(lambda *a, **k: '')] == ['no_data']*4


def test_new_rules_reach_local_incident_queue(tmp_path):
    assert set(s.LABELS) <= alerts.WATCH & set(notifier_control.CHECK_IDS)
    queue = alerts.Queue(tmp_path/'rules.sqlite', [1])
    rows = [s.signal(k,'critical','probe_failed') for k in s.LABELS]
    queue.evaluate(dict(checks=rows, observed_at=data.stamp()))
    with queue.connect() as db:
        assert {r[0] for r in db.execute('SELECT check_id FROM incidents')} == set(s.LABELS)
