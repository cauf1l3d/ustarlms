"""Bounded host and Academy observations for the owner-only Server screen."""

from collections import Counter
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import re
import subprocess

from . import academy_access
from .collector import command
from .data import open_regular, stamp


XRAY_UNIT = 'ustar-telegram-egress.service'
XRAY_CONFIG = '/etc/ustar-console-egress/xray.json'
XRAY_EXEC = '/opt/ustar-console-egress/v26.3.27/xray'
XRAY_SHA = '8255dd939c34cf966cc91517b6324dd3c8d0bcf49ffac8beca049a38c46845ed'
VPN_UNITS = (XRAY_UNIT, 'xray.service', 'tailscaled.service', 'wg-quick@wg0.service')
OWNER = re.compile(r'\("([^"\x00-\x1f]{1,48})",pid=([0-9]{1,10})')
ACADEMY_QUERY = r"""
define('CLI_SCRIPT', true);
require '/var/www/html/public/config.php';
$DB->execute('BEGIN READ ONLY');
try {
    $DB->execute("SET LOCAL statement_timeout = '900ms'");
    $DB->execute("SET LOCAL lock_timeout = '150ms'");
    $seen = time() - 300;
    $sessions = $DB->get_records_sql("SELECT u.id, u.firstname, u.lastname,
                s.lastip AS ip, s.timemodified AS seen
           FROM {user} u JOIN LATERAL (
               SELECT lastip, timemodified FROM {sessions}
                WHERE userid = u.id AND timemodified >= :sessionseen
                ORDER BY timemodified DESC, id DESC LIMIT 1
           ) s ON true
          WHERE u.id > 1 AND u.deleted = 0 AND u.suspended = 0 AND u.lastaccess >= :userseen
          ORDER BY s.timemodified DESC, u.id", ['sessionseen' => $seen, 'userseen' => $seen], 0, 101);
    $people = array_values(array_map(static fn($u) => [
        'name' => shorten_text(fullname($u), 100, true), 'ip' => $u->ip, 'seen' => (int)$u->seen,
    ], $sessions));
    $since = time() - 3600;
    $events = null;
    if (in_array('logstore_standard', explode(',', (string)get_config('tool_log', 'enabled_stores')), true)
            && $DB->get_manager()->table_exists('logstore_standard_log')) {
        $events = array_values(array_map(static fn($event) => [
            'at' => (int)$event->timecreated,
            'result' => $event->eventname === '\core\event\user_loggedin' ? 'success' : 'failed',
            'ip' => $event->ip,
        ], $DB->get_records_sql("SELECT id, timecreated, eventname, ip
             FROM {logstore_standard_log} WHERE timecreated >= :since
              AND eventname IN (:success, :failed)
            ORDER BY timecreated DESC, id DESC",
            ['since' => $since, 'success' => '\core\event\user_loggedin',
             'failed' => '\core\event\user_login_failed'], 0, 101)));
    }
    echo json_encode(['people' => $people, 'events' => $events,
        'address_source' => ((int)($CFG->getremoteaddrconf ?? 3)) === 3 ? 'peer' : 'forwarded_enabled'],
        JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} finally {
    $DB->execute('ROLLBACK');
}
"""


def ip_string(value):
    try:
        return str(ipaddress.ip_address(value))
    except (ValueError, TypeError):
        return None


def parse_listeners(raw):
    listeners = []
    for line in raw.splitlines():
        parts = line.split(maxsplit=6)
        if len(parts) < 6 or parts[0] not in ('tcp', 'udp'):
            continue
        endpoint = parts[4]
        address, separator, port = endpoint.rpartition(':')
        if not separator or not port.isascii() or not port.isdigit() or not 1 <= int(port) <= 65535:
            continue
        address = address.strip('[]')
        interface = address.partition('%')[2][:32]
        ip = '*' if address == '*' else ip_string(address.partition('%')[0])
        if ip is None:
            continue
        owners = sorted({(name, int(pid)) for name, pid in OWNER.findall(parts[6] if len(parts) == 7 else '')})
        listeners.append({'protocol': parts[0], 'address': ip, 'interface': interface,
                          'port': int(port), 'owners': [{'name': name, 'pid': pid} for name, pid in owners[:8]]})
    listeners.sort(key=lambda row: (row['port'], row['protocol'], row['address'], row['interface']))
    return {'rows': listeners[:250], 'partial': len(listeners) > 250}


def parse_https_peers(raw):
    counts = Counter()
    for line in raw.splitlines():
        parts = line.split()
        if len(parts) < 4:
            continue
        host, sep, port = parts[-1].rpartition(':')
        ip = ip_string(host.strip('[]').partition('%')[0])
        if sep and port.isascii() and port.isdigit() and ip:
            addr = ipaddress.ip_address(ip)
            counts[str(getattr(addr, 'ipv4_mapped', None) or addr)] += 1
    return {'distinct': len(counts),
            'rows': [{'ip': ip, 'connections': count} for ip, count in counts.most_common(100)]}


def interfaces():
    rows = json.loads(command(['/usr/sbin/ip', '-j', 'address', 'show'], timeout=1))
    routes = []
    for family in ('-4', '-6'):
        values = json.loads(command(['/usr/sbin/ip', '-j', family, 'route', 'show', 'default'], timeout=1))
        routes.extend({'device': str(value.get('dev', ''))[:40], 'gateway': ip_string(value.get('gateway'))}
                      for value in values[:10])
    return [{'name': str(row['ifname'])[:40], 'state': str(row.get('operstate', 'UNKNOWN'))[:16],
             'addresses': [f"{addr['local']}/{int(addr['prefixlen'])}" for addr in row.get('addr_info', [])[:15]
                           if ip_string(addr.get('local')) is not None]}
            for row in rows[:40]], routes


def unit(name):
    raw = command(['/usr/bin/systemctl', 'show', '--no-pager', name,
                   '--property=LoadState,ActiveState,UnitFileState,MainPID,FragmentPath,DropInPaths'], timeout=1)
    return dict(line.split('=', 1) for line in raw.splitlines() if '=' in line)


def xray_target():
    item = unit(XRAY_UNIT)
    if (item.get('LoadState') != 'loaded' or item.get('FragmentPath') != '/etc/systemd/system/' + XRAY_UNIT
            or item.get('DropInPaths')):
        raise ValueError('managed_xray_unit_unavailable')
    return dict(unit=XRAY_UNIT, state=item.get('ActiveState'), pid=item.get('MainPID'))


def xray_check():
    result = xray_target()
    fd, _ = open_regular(Path(XRAY_EXEC), owner=0, limit=64 * 1024**2)
    with os.fdopen(fd, 'rb') as binary:
        if hashlib.file_digest(binary, 'sha256').hexdigest() != XRAY_SHA:
            raise ValueError('managed_xray_binary_changed')
    fd, info = open_regular(Path(XRAY_CONFIG), owner=0, limit=131072)
    os.close(fd)
    if info.st_mode & 0o077:
        raise ValueError('managed_xray_config_not_private')
    command([XRAY_EXEC, 'run', '-test', '-config', XRAY_CONFIG], timeout=3, limit=4096)
    return result


def vpn_action(action):
    if action not in ('check', 'start', 'restart', 'stop'):
        raise ValueError('unsupported_vpn_action')
    if action == 'stop':
        xray_target()
    else:
        xray_check()
    if action == 'check':
        return {'state': 'checked'}
    command(['/usr/bin/systemctl', '--no-block', action, XRAY_UNIT], timeout=2, limit=4096)
    return {'state': 'queued'}


def vpn():
    rows = []
    for name in VPN_UNITS:
        try:
            value = unit(name)
        except academy_access.PROBE_ERRORS:
            continue
        if value.get('LoadState') == 'loaded':
            rows.append({'name': name, 'state': value.get('ActiveState', 'unknown'),
                         'boot': value.get('UnitFileState', 'unknown'),
                         'version': '26.3.27' if name == XRAY_UNIT and Path(XRAY_EXEC).is_file() else None,
                         'managed': name == XRAY_UNIT and value.get('FragmentPath') == '/etc/systemd/system/' + XRAY_UNIT
                         and not value.get('DropInPaths')})
    return rows


def academy():
    value = json.loads(command(['/usr/bin/docker', 'exec', '-u', 'www-data', 'ustar_moodle',
                                'php', '-r', ACADEMY_QUERY], timeout=4, limit=65536))
    people, events = value['people'], value['events']
    if not isinstance(people, list) or not (events is None or isinstance(events, list)):
        raise ValueError('invalid_academy_sample')
    return {'status': 'ok', 'window_seconds': 300, 'login_window_seconds': 3600,
            'address_source': value['address_source'],
            'people': [{'name': str(row['name'])[:100], 'ip': ip_string(row['ip']), 'seen': int(row['seen'])}
                       for row in people[:100]],
            'login_events': None if events is None else [
                {'at': int(row['at']), 'result': row['result'], 'ip': ip_string(row['ip'])} for row in events[:100]
                if row['result'] in ('success', 'failed')],
            'people_partial': len(people) > 100, 'events_partial': events is not None and len(events) > 100}


def collect():
    result = {'observed_at': stamp(), 'listeners': None, 'interfaces': None, 'default_routes': None,
              'https_peers': None, 'vpn': None, 'academy': {'status': 'no_data'}}
    for key, probe in (('listeners', lambda: parse_listeners(command(['/usr/bin/ss', '-H', '-lntup'], timeout=2,
                                                                    limit=262144))),
                       ('https_peers', lambda: parse_https_peers(command(
                           ['/usr/bin/ss', '-H', '-nt', 'state', 'established', 'sport = :443'],
                           timeout=2, limit=262144))),
                       ('vpn', vpn), ('academy', academy)):
        try:
            result[key] = probe()
        except (*academy_access.PROBE_ERRORS, KeyError, TypeError):
            continue
    try:
        result['interfaces'], result['default_routes'] = interfaces()
    except (*academy_access.PROBE_ERRORS, KeyError, TypeError):
        pass
    return result
