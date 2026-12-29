import subprocess

import pytest

from conftest import PASSWORD
from ustar_console import academy_access as access, network_info, operations


OPEN = {'mode': 'open', 'allow': [], 'deny': []}
BLOCK = {'mode': 'open', 'allow': [], 'deny': ['203.0.113.7', '2001:db8:2::/64']}
ALLOW = {'mode': 'restricted', 'allow': ['192.0.2.0/24', '2001:db8:1::/64'],
         'deny': ['192.0.2.9', '2001:db8:1::9']}


@pytest.mark.parametrize('bad', [
    '192.0.2.1/24', '192.0.2.1-192.0.2.10', '::ffff:192.0.2.7', '192.0.2.1; flush ruleset', 'fe80::1%lo',
])
def test_ip_policy_requires_canonicalizable_literals(bad):
    with pytest.raises(ValueError):
        access.canonical({**BLOCK, 'deny': [bad]})


def test_allow_deny_scope_order_and_idempotent_normalization():
    policy = access.canonical({**ALLOW, 'deny': ['192.0.2.9', '192.0.2.9/32', '2001:db8:1::9']})
    assert policy['deny'] == ['192.0.2.9/32', '2001:db8:1::9/128']
    raw = access.render(policy, None).decode()
    assert 'iifname "lo" return' in raw
    assert raw.index('meta l4proto != tcp return') < raw.index('tcp dport != 443 return') < raw.index('saddr @deny')
    assert raw.index('saddr @deny') < raw.index('saddr @allow') < raw.index('counter drop')
    assert '8443' not in raw and 'flush ruleset' not in raw
    assert access.render(OPEN, None) == b''
    assert access.render(OPEN, access.revision(policy)) == b'delete table inet ustar_academy_access\n'
    assert access.canonical(policy) == policy


def test_443_requires_only_academy_vhost():
    access.apache_only_academy('VirtualHost configuration:\n*:443 ustar.local (/etc/site:10)\n')
    for report in ('*:443 unrelated.test (/etc/site:10)', '*:443 is a NameVirtualHost',
                   '*:443 ustar.local (/etc/site:10)\n192.0.2.10:443 unrelated.test (/etc/other:10)', ''):
        with pytest.raises(ValueError):
            access.apache_only_academy(report)


def test_443_accepts_exact_public_and_local_academy_sites():
    public = '/etc/apache2/sites-enabled/ustart.ru.conf'
    local = '/etc/apache2/sites-enabled/zzzz-ustar-academy-tls-probe.conf'
    report = ('VirtualHost configuration:\n*:443 is a NameVirtualHost\n'
              f' default server ustart.ru ({public}:6)\n'
              f' port 443 namevhost ustart.ru ({public}:6)\n'
              f' port 443 namevhost ustar.local ({local}:1)\n')
    access.apache_only_academy(report)
    for changed in (report + ' alias unrelated.test\n',
                    report + f' port 443 namevhost unrelated.test ({local}:51)\n',
                    report.replace(public, '/etc/apache2/sites-enabled/unknown.conf'),
                    report.replace('default server ustart.ru', 'default server ustar.local'),
                    report + '192.0.2.10:443 unrelated.test (/etc/other:10)\n'):
        with pytest.raises(ValueError):
            access.apache_only_academy(changed)


def test_ingress_checks_listener_executable_when_ss_truncates_name(monkeypatch):
    result = iter(('*:443 ustar.local (/etc/site:10)',
                   '{"80/tcp":[{"HostIp":"127.0.0.1","HostPort":"8082"}]}',
                   'LISTEN 0 511 *:443 *:* users:(("/usr/sbin/apach",pid=42,fd=8))'))
    monkeypatch.setattr(access, 'command', lambda *args, **kwargs: next(result))
    executable = access.Path('/usr/sbin/apache2')
    monkeypatch.setattr(access.Path, 'resolve', lambda self, strict: executable)
    access.check_ingress()


def test_stale_policy_cannot_reach_kernel(monkeypatch):
    monkeypatch.setattr(access, 'read_policy', lambda: OPEN)
    monkeypatch.setattr(access, 'active_revision', lambda: None)
    monkeypatch.setattr(access, 'load_rules', lambda *args: pytest.fail('must not change firewall'))
    with pytest.raises(ValueError, match='stale_network_policy'):
        access.apply(BLOCK, 'old')


def test_refused_ingress_and_kernel_failure_leave_state_unchanged(monkeypatch):
    monkeypatch.setattr(access, 'read_policy', lambda: OPEN)
    monkeypatch.setattr(access, 'active_revision', lambda: None)
    monkeypatch.setattr(access, 'store', lambda value: pytest.fail('must not persist refused rules'))

    def fail_probe():
        raise ValueError('https_listener_shared')

    def fail_kernel(*_):
        raise subprocess.CalledProcessError(1, access.NFT)

    monkeypatch.setattr(access, 'check_ingress', fail_probe)
    monkeypatch.setattr(access, 'load_rules', fail_kernel)
    with pytest.raises(ValueError, match='https_listener_shared'):
        access.apply(BLOCK, access.revision(OPEN))
    monkeypatch.setattr(access, 'check_ingress', lambda: None)
    with pytest.raises(subprocess.CalledProcessError):
        access.apply(BLOCK, access.revision(OPEN))


def test_listener_uses_only_valid_addresses_ports_and_process_names():
    raw = ('udp UNCONN 0 0 0.0.0.0:53 0.0.0.0:* users:(("local-resolver",pid=20,fd=1))\n'
           'tcp LISTEN 0 256 [::]:443 [::]:* users:(("apache2",pid=42,fd=7),("apache2",pid=43,fd=8))\n'
           'tcp LISTEN 0 32 127.0.0.1:8082 0.0.0.0:*\n'
           'tcp LISTEN 0 32 127.0.0.9:65536 0.0.0.0:* users:(("bogus",pid=1,fd=3))\n')
    report = network_info.parse_listeners(raw)
    assert [row['port'] for row in report['rows']] == [53, 443, 8082]
    assert report['rows'][1]['owners'] == [{'name': 'apache2', 'pid': 42}, {'name': 'apache2', 'pid': 43}]
    assert report['rows'][2]['owners'] == []
    assert network_info.ip_string('spoof.example') is None


def test_https_connections_group_ipv4_and_mapped_ipv6():
    peers = network_info.parse_https_peers(
        '0 0 192.0.2.1:443 192.0.2.2:40001\n'
        '0 0 [::]:443 [::ffff:192.0.2.2]:40002\n'
        'ESTAB 0 0 [2001:db8::1]:443 [2001:db8::3]:40002\n')
    assert peers == {'distinct': 2, 'rows': [{'ip': '192.0.2.2', 'connections': 2},
                                            {'ip': '2001:db8::3', 'connections': 1}]}


def test_web_network_requires_owner_and_current_credentials(logged, app, monkeypatch):
    # A companion client proves operator access is denied even with valid CSRF.
    from fastapi.testclient import TestClient

    app.state.auth.set_user('operator', PASSWORD, 'operator')
    caller = TestClient(app, base_url='https://console.test', headers={'Origin': 'https://console.test'})
    assert caller.get('/api/network').status_code == 401
    assert caller.post('/api/login', json={'username': 'operator', 'password': PASSWORD}).status_code == 200
    assert caller.get('/api/network').status_code == 403
    caller.headers['X-CSRF-Token'] = caller.get('/api/session').json()['csrf']
    request = {**BLOCK, 'revision': access.revision(OPEN), 'password': PASSWORD}
    assert caller.post('/api/network/policy', json=request).status_code == 403
    assert logged.post('/api/network/policy', json={**request, 'password': 'wrong'}).status_code == 403

    received = []

    def rpc(method, **params):
        received.append((method, params))
        return {'state': 'active'}

    monkeypatch.setattr(operations, 'rpc', rpc)
    assert logged.post('/api/network/policy', json=request).status_code == 200
    assert received == [('network_apply', {'actor': 'owner', 'expected': request['revision'], 'policy': BLOCK})]
    assert logged.post('/api/network/vpn', json={'action': 'exec', 'password': PASSWORD}).status_code == 422
    assert logged.post('/api/network/vpn', json={'action': 'restart', 'password': PASSWORD}).status_code == 200
    assert received[-1] == ('network_vpn', {'actor': 'owner', 'action': 'restart'})
