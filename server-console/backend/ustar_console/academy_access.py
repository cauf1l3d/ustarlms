"""Root-owned IP policy for the dedicated Academy HTTPS listener."""

import hashlib
import ipaddress
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile

from .collector import command
from .data import safe_json


POLICY = Path('/var/lib/ustar-console-ops/academy-access.json')
TABLE = 'ustar_academy_access'
MARKER = 'ustar-console-academy-'
NFT = '/usr/sbin/nft'
DEFAULT = {'mode': 'open', 'allow': [], 'deny': []}
MAX_NETWORKS = 48
ACADEMY_NAME = 'ustar.local'
PROBE_ERRORS = (OSError, ValueError, TimeoutError, subprocess.SubprocessError)


def canonical(policy):
    if not isinstance(policy, dict) or set(policy) != set(DEFAULT) or policy['mode'] not in (
            'open', 'restricted'):
        raise ValueError('invalid_policy')
    cleaned = {'mode': policy['mode']}
    for key in ('allow', 'deny'):
        supplied = policy[key]
        if not isinstance(supplied, list) or len(supplied) > MAX_NETWORKS:
            raise ValueError('invalid_policy')
        addresses = set()
        for value in supplied:
            if not isinstance(value, str) or not re.fullmatch(r'[0-9a-fA-F.:/]{1,48}', value):
                raise ValueError('invalid_network')
            entry = ipaddress.ip_network(value)
            if entry.version == 6 and entry.network_address.ipv4_mapped is not None:
                raise ValueError('use_ipv4_not_mapped_ipv6')
            addresses.add(entry)
        networks = []
        for version in (4, 6):
            networks.extend(ipaddress.collapse_addresses(n for n in addresses if n.version == version))
        cleaned[key] = [str(n) for n in networks]
    if len(cleaned['allow']) + len(cleaned['deny']) > MAX_NETWORKS:
        raise ValueError('too_many_networks')
    if cleaned['mode'] == 'restricted' and not cleaned['allow']:
        raise ValueError('allow_list_required')
    if cleaned['mode'] == 'open' and cleaned['allow']:
        raise ValueError('allow_list_requires_restricted_mode')
    return cleaned


def enabled(policy):
    return policy['mode'] == 'restricted' or bool(policy['deny'])


def revision(policy):
    return hashlib.sha256(json.dumps(policy, sort_keys=True).encode()).hexdigest()


def read_policy(path=POLICY):
    if not os.path.lexists(path):
        return canonical(DEFAULT)
    return canonical(safe_json(path, owner=0, limit=8192))


def store(policy, path=POLICY):
    with tempfile.NamedTemporaryFile(mode='w', dir=path.parent, delete=False) as file:
        generated = Path(file.name)
        try:
            json.dump(policy, file, sort_keys=True)
            file.flush()
            os.fsync(file.fileno())
            os.replace(generated, path)
        finally:
            generated.unlink(missing_ok=True)
    fd = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def apache_only_academy(report):
    # apachectl -S prints either a single vhost on the binding line or the
    # default/namevhost list for a shared binding. All 443 bindings count.
    found = []
    for line in report.splitlines():
        binding = re.match(r'^\s*\S+:443\s+(\S+)', line)
        namevhost = re.match(r'^\s*port 443 namevhost (\S+)', line)
        if binding and binding[1] == 'is':
            raise ValueError('https_listener_shared')
        if binding:
            found.append(binding[1])
        elif namevhost:
            found.append(namevhost[1])
    if not found or set(found) != {ACADEMY_NAME}:
        raise ValueError('https_listener_shared_or_unknown')


def check_ingress(live=True):
    apache_only_academy(command(['/usr/sbin/apache2ctl', '-S'], timeout=2))
    backend = json.loads(command(['/usr/bin/docker', 'inspect', '--type=container', '--format',
                                    '{{json .HostConfig.PortBindings}}', 'ustar_moodle'], timeout=2))
    if backend != {'80/tcp': [{'HostIp': '127.0.0.1', 'HostPort': '8082'}]}:
        raise ValueError('academy_backend_not_loopback')
    if live:
        listening = command(['/usr/bin/ss', '-H', '-ltnp', 'sport = :443'], timeout=1)
        owners = [re.findall(r'\("([^"]+)",pid=', line) for line in listening.splitlines()]
        if not owners or any(set(row) != {'apache2'} for row in owners):
            raise ValueError('https_listener_not_apache')


def active_revision():
    # Listing all tables distinguishes a missing table from a read failure.
    listing = json.loads(command([NFT, '-j', 'list', 'tables'], timeout=2, limit=65536))
    if not any(row.get('table', {}).get('family') == 'inet' and
               row['table'].get('name') == TABLE for row in listing['nftables']):
        return None
    own = json.loads(command([NFT, '-j', 'list', 'table', 'inet', TABLE], timeout=2, limit=131072))
    chain = [row['chain'] for row in own['nftables'] if 'chain' in row]
    if len(chain) != 1 or chain[0].get('name') != 'input' or chain[0].get('hook') != 'input':
        raise ValueError('foreign_academy_table')
    marker = chain[0].get('comment', '')
    if not re.fullmatch(MARKER + r'[0-9a-f]{64}', marker):
        raise ValueError('foreign_academy_table')
    return marker.removeprefix(MARKER)


def render(policy, current):
    lines = [f'delete table inet {TABLE}'] if current is not None else []
    if enabled(policy):
        lines += [f'create table inet {TABLE}', f'table inet {TABLE} {{']
        for key in ('allow', 'deny'):
            for version, dtype in ((4, 'ipv4_addr'), (6, 'ipv6_addr')):
                values = [value for value in policy[key] if ipaddress.ip_network(value).version == version]
                if values:
                    lines += [f' set {key}{version} {{ type {dtype}; flags interval;',
                              '  elements = { ' + ', '.join(values) + ' };', ' }']
        lines += [' chain input {', '  type filter hook input priority -5; policy accept;',
                  f'  comment "{MARKER}{revision(policy)}";', '  iifname "lo" return',
                  '  meta l4proto != tcp return', '  tcp dport != 443 return']
        for key, verdict in (('deny', 'drop'), ('allow', 'return')):
            for version, family in ((4, 'ip'), (6, 'ip6')):
                if any(ipaddress.ip_network(value).version == version for value in policy[key]):
                    lines.append(f'  {family} saddr @{key}{version} {verdict}')
        if policy['mode'] == 'restricted':
            lines.append('  counter drop')
        lines += [' }', '}']
    return ('\n'.join(lines) + '\n').encode() if lines else b''


def load_rules(policy, current):
    rules = render(policy, current)
    if rules:
        for check in (['--check'], []):
            subprocess.run([NFT, *check, '-f', '-'], input=rules, check=True, timeout=3,
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def status():
    policy = read_policy()
    expected = revision(policy)
    try:
        actual = active_revision()
        state = ('active' if actual == expected else 'not_applied') if enabled(policy) else (
            'open' if actual is None else 'not_applied')
    except (*PROBE_ERRORS, KeyError):
        state = 'unavailable'
    return {'policy': policy, 'revision': expected, 'state': state}


def apply(policy, expected):
    policy = canonical(policy)
    before = read_policy()
    current = active_revision()
    if before == policy and current == (revision(policy) if enabled(policy) else None):
        return status()
    if expected != revision(before):
        raise ValueError('stale_network_policy')
    if enabled(policy):
        check_ingress()
    load_rules(policy, current)
    try:
        store(policy)
    except OSError:
        # Re-read the durable target. A directory fsync can fail after rename.
        load_rules(read_policy(), active_revision())
        raise
    return status()


def restore():
    policy = read_policy()
    if enabled(policy):
        check_ingress(live=False)
        actual = active_revision()
        if actual != revision(policy):
            load_rules(policy, actual)


if __name__ == '__main__':
    # systemd invokes this before the broker starts. Web writes use the RPC.
    restore()
