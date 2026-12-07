#!/usr/bin/env python3
"""Switch the Academy to ustart.ru for LAN or public access with rollback."""

import argparse
import copy
import hashlib
import json
import os
from pathlib import Path
import signal
import socket
import stat
import sys
from types import ModuleType


SCRIPTS = Path('/usr/local/sbin')
SELF = SCRIPTS / 'USTAR_ACADEMY_PUBLIC_LAN_20261207.py'
BACKUP = SCRIPTS / 'USTAR_ACADEMY_PUBLIC_BACKUP_20261207.py'
LEGACY = SCRIPTS / 'USTAR_ACADEMY_HTTPS_20261020.py'
LEGACY_SHA = 'e7f92fb976f0d30637b96c47af1c94ec78ee49af1a9f7e28d1f3bdc079f2d199'
BACKUP_SHA = '97ecc006f45643f6d2f5743545c10bdbadb45e8eee04c0e6a96fdffb3ff3f29d'
SITE_SHA = '8539ce66c7d0e0109792e38f8ab4955969abccdd4e1a48231474f849c162aa75'
STATE = Path('/var/lib/ustar-academy-public-lan')
SITE = Path('/etc/apache2/sites-available/ustart.ru.conf')
ENABLED = Path('/etc/apache2/sites-enabled/ustart.ru.conf')
UNITS = Path('/etc/systemd/system')
HOST = 'ustart.ru'
LAN_IP = '192.168.1.60'
WAN_IP = '45.129.200.98'
ORIGIN = 'https://' + HOST
OLD_ORIGIN = 'https://ustar.local'
LOCAL_WWWROOT = b"$CFG->wwwroot = 'https://ustar.local';"
PUBLIC_WWWROOT = b"$CFG->wwwroot = 'https://ustart.ru';"
LEGACY_BRIDGE = b'RequestHeader set Host "ustar.local"'
PUBLIC_BRIDGE = b'RequestHeader set Host "ustart.ru"'
HOST_RULE = b'        Require expr "%{HTTP_HOST} =~ m#(?i)^ustart[.]ru(?::443)?$#"'
LAN_EXPR = (b"(%{CONN_REMOTE_ADDR} -ipmatch '192.168.1.0/24') || "
            b"(%{CONN_REMOTE_ADDR} -ipmatch '127.0.0.1/32') || "
            b"(%{CONN_REMOTE_ADDR} -ipmatch '::1/128')")
LAN_RULE = b'        Require expr "' + LAN_EXPR + b'"'
LEGACY_VHOST = b'<VirtualHost *:443>\n'
LEGACY_LAN_GUARD = b'    <If "! (' + LAN_EXPR + b')">\n        Require all denied\n    </If>\n'
CONSOLE_PYTHON = '/opt/ustar-console/venv/bin/python'


class Refusal(RuntimeError):
    pass


def require(condition, reason):
    if not condition:
        raise Refusal(reason)


def digest(raw):
    return hashlib.sha256(raw).hexdigest()


def json_bytes(data):
    return (json.dumps(data, sort_keys=True) + '\n').encode()


def load_operator(path, expected):
    for parent in path.parents:
        info = parent.lstat()
        require(stat.S_ISDIR(info.st_mode) and info.st_uid == 0 and not info.st_mode & 0o022,
                'untrusted_operator_directory')
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as stream:
        info = os.fstat(stream.fileno())
        require(stat.S_ISREG(info.st_mode) and info.st_uid == 0 and not info.st_mode & 0o022
                and info.st_nlink == 1, 'untrusted_operator_file')
        raw = stream.read(256 * 1024 + 1)
    require(len(raw) <= 256 * 1024 and digest(raw) == expected, 'operator_sha_mismatch')
    module = ModuleType(path.stem)
    module.__file__ = str(path)
    exec(compile(raw, str(path), 'exec'), module.__dict__)
    return module


def change_once(raw, old, updated, error):
    require(raw.count(old) == 1, error)
    return raw.replace(old, updated, 1)


def restrict_site(raw, exposure='lan'):
    require(digest(raw) == SITE_SHA, 'prepared_vhost_changed')
    if exposure == 'public':
        return raw
    return change_once(raw, HOST_RULE, b'        <RequireAll>\n    ' + HOST_RULE + b'\n    ' + LAN_RULE
                       + b'\n        </RequireAll>', 'public_host_rule_missing')


def bridge_host(raw, enabled):
    if not enabled:
        require(LEGACY_BRIDGE not in raw, 'unexpected_private_bridge')
        return raw
    return change_once(raw, LEGACY_BRIDGE, PUBLIC_BRIDGE, 'private_bridge_host_changed')


def render_legacy(raw, enabled, exposure):
    revised = bridge_host(raw, enabled)
    if exposure == 'public':
        revised = change_once(revised, LEGACY_VHOST, LEGACY_VHOST + LEGACY_LAN_GUARD,
                              'legacy_tls_listener_changed')
    return revised


def dropin(unit):
    return UNITS / (unit + '.d') / '90-ustar-public-lan.conf'


def unit_override(command, *, after=None):
    head = '[Service]\nExecStart=\nExecStart=' + command + '\n'
    if after:
        head += 'ExecStopPost=\nExecStopPost=' + after + '\n'
    return head.encode()


def interrupt(*_):
    raise InterruptedError('cutover interrupted')


class Cutover:
    def __init__(self):
        self.legacy = load_operator(LEGACY, LEGACY_SHA)
        self.backup = load_operator(BACKUP, BACKUP_SHA)
        self.manager = self.legacy.Manager()
        self.host = self.manager.host
        self.lib = self.manager.lib
        self.receipt = STATE / 'transaction.json'
        self.units = {'renew': 'ustar-academy-cert-renew.service', 'schedule': 'ustar-hdd-backup.service',
                      'recover': 'ustar-hdd-backup-recover.service'}
        self.paths = {'moodle': self.manager.p.old.config, 'legacy_tls': self.manager.p.old.site,
                      'legacy_state': self.manager.p.state, 'public_tls': SITE,
                      'receiver': Path('/etc/ustar-connect/receiver.json'),
                      'probe': Path('/etc/ustar-connect/probe.json'),
                      **{name: dropin(unit) for name, unit in self.units.items()}}

    def get(self, *args):
        return self.lib.command(['systemctl', *args]).decode().strip()

    def public_bridge_status(self):
        raw = self.lib.command(['curl', '--disable', '--noproxy', '*', '--silent', '--show-error',
                                '--connect-timeout', '3', '--max-time', '8', '--output', '/dev/null',
                                '--write-out', '%{http_code}', '--resolve', HOST + ':443:127.0.0.1',
                                ORIGIN + '/local/ustar/connect_bridge.php'])
        require(raw == b'403', 'public_bridge_not_denied')

    def private_bridge_status(self):
        raw = self.lib.command(['curl', '--disable', '--noproxy', '*', '--silent', '--show-error',
                                '--connect-timeout', '3', '--max-time', '8', '--output', '/dev/null',
                                '--write-out', '%{http_code}', '--cacert', str(self.manager.p.old.ca),
                                '--resolve', 'localhost:18443:127.0.0.1', '--data', '{}',
                                'https://localhost:18443/local/ustar/connect_bridge.php'])
        require(raw in (b'403', b'404'), 'private_bridge_health_unexpected')
        return int(raw)

    def check_dns(self, exposure='lan'):
        try:
            addresses = {row[4][0] for row in socket.getaddrinfo(HOST, 443, type=socket.SOCK_STREAM)}
        except socket.gaierror:
            raise Refusal('office_dns_missing') from None
        if addresses == {LAN_IP}:
            return 'split_dns'
        if exposure == 'public' and addresses == {WAN_IP}:
            try:
                response = self.lib.command(['curl', '--disable', '--noproxy', '*', '--silent', '--show-error',
                    '--fail', '--connect-timeout', '3', '--max-time', '6', '--cacert', str(self.manager.p.old.ca),
                    '--resolve', 'ustar.local:443:' + WAN_IP, OLD_ORIGIN + '/__ustar_tls_probe__/ready.html'])
            except self.lib.Refusal:
                raise Refusal('office_route_requires_split_dns_or_working_nat_loopback') from None
            require(response == self.legacy.HEALTH, 'wan_address_did_not_reach_local_academy')
            return 'nat_loopback'
        raise Refusal('office_dns_does_not_point_to_server1')

    def check_console(self):
        # Verify the upgraded broker can manage the exact future Apache topology.
        command = (
            "from ustar_console.academy_access import apache_only_academy; "
            "apache_only_academy('*:443 is a NameVirtualHost\\n"
            " default server ustart.ru (/etc/apache2/sites-enabled/ustart.ru.conf:6)\\n"
            " port 443 namevhost ustart.ru (/etc/apache2/sites-enabled/ustart.ru.conf:6)\\n"
            " port 443 namevhost ustar.local (/etc/apache2/sites-enabled/zzzz-ustar-academy-tls-probe.conf:1)\\n')"
        )
        try:
            self.lib.command([CONSOLE_PYTHON, '-I', '-c', command])
        except self.lib.Refusal:
            raise Refusal('console_ip_policy_upgrade_required') from None
        require(self.get('is-active', 'ustar-console-ops.service') == 'active', 'console_ip_policy_broker_inactive')

    def check_live_ip_policy(self):
        command = (
            'from ustar_console import academy_access as access; '
            'access.check_ingress(); policy = access.read_policy(); '
            'expected = access.revision(policy) if access.enabled(policy) else None; '
            'assert access.active_revision() == expected'
        )
        try:
            self.lib.command([CONSOLE_PYTHON, '-I', '-c', command])
        except self.lib.Refusal:
            raise Refusal('console_ip_policy_not_applied_to_academy') from None

    def office_login(self):
        try:
            raw = self.lib.command(['curl', '--disable', '--noproxy', '*', '--silent', '--show-error',
                                    '--connect-timeout', '3', '--max-time', '8', '--output', '/dev/null',
                                    '--write-out', '%{http_code}', ORIGIN + '/login/index.php'])
        except self.lib.Refusal:
            raise Refusal('office_https_route_failed') from None
        require(raw in (b'200', b'301', b'302', b'303'), 'office_https_login_unavailable')

    def verify_local_configuration(self, legacy, raw_config):
        require(legacy['phase'] == 'active', 'local_https_not_active')
        current = digest(raw_config)
        if current == legacy['files']['config']['after']:
            self.manager.verify(legacy)
            return

        # Connect and other operators may add settings outside the managed
        # HTTPS stanza. Check ownership and live behavior with this exact
        # snapshot while retaining the original legacy state on disk.
        marker = self.legacy.MARKER
        expected = b'\n'.join((marker, LOCAL_WWWROOT, b'$CFG->sslproxy = true;', b'$CFG->cookiesecure = true;'))
        require(raw_config.count(marker) == 1 and raw_config.count(expected) == 1,
                'managed_moodle_https_stanza_changed')
        observed = copy.deepcopy(legacy)
        observed['files']['config']['after'] = current
        self.manager.verify(observed)

    def prepare(self, exposure='lan'):
        if os.path.lexists(self.receipt):
            previous = json.loads(self.manager.read(self.receipt, True))
            require(previous['schema'] == 1 and previous['phase'] == 'rolled_back', 'prior_cutover_receipt_exists')
        require(not os.path.lexists(ENABLED), 'public_vhost_already_enabled')
        office_route = self.check_dns(exposure)
        policy = Path('/var/lib/ustar-console-ops/academy-access.json')
        if exposure == 'public':
            self.check_console()
            self.check_live_ip_policy()
        elif os.path.lexists(policy):
            current = json.loads(self.backup.trusted_read(policy, 8192))
            require(current == {'mode': 'open', 'allow': [], 'deny': []}, 'active_console_ip_policy_needs_compatibility')
        record = Path('/var/lib/ustar-backup/last-hdd-scheduled-run.json')
        require(json.loads(self.backup.trusted_read(record, 65536)).get('success') is True, 'successful_hdd_backup_required')
        self.backup.certbot_leaf()
        legacy = self.manager.load()
        raw_cfg = self.manager.read(self.paths['moodle'])
        self.verify_local_configuration(legacy, raw_cfg)
        self.checked_moodle_sha = digest(raw_cfg)
        changes = {'moodle': change_once(raw_cfg, LOCAL_WWWROOT, PUBLIC_WWWROOT, 'moodle_origin_changed')}
        runtime = self.host.runtime(self.paths['moodle'])
        self.host.lint(runtime, changes['moodle'])
        changes['legacy_tls'] = render_legacy(self.manager.read(self.paths['legacy_tls']),
                                               legacy.get('bridge_enabled'), exposure)
        updated = copy.deepcopy(legacy)
        updated['files']['config']['after'] = digest(changes['moodle'])
        updated['files']['tls']['after'] = digest(changes['legacy_tls'])
        changes['legacy_state'] = json_bytes(updated)
        changes['public_tls'] = restrict_site(self.manager.read(SITE), exposure)

        services = []
        for name in ('receiver', 'probe'):
            path = self.paths[name]
            if not os.path.lexists(path):
                continue
            data = json.loads(self.manager.read(path))
            if 'bot_academy_origin' in data:
                require(data['bot_academy_origin'] == OLD_ORIGIN, 'connect_academy_origin_changed')
                data['bot_academy_origin'] = ORIGIN
                changes[name] = json_bytes(data)
                unit = 'ustar-connect-' + name + '.service'
                if self.get('show', '--value', '-p', 'ActiveState', unit) == 'active':
                    services.append(unit)

        scheduler = self.backup.load_operator(self.backup.SCHEDULER, self.backup.SCHEDULER_SHA)
        expected_units = scheduler.units()
        for name, unit in self.units.items():
            require(self.get('show', '--value', '-p', 'FragmentPath', unit) == str(UNITS / unit)
                    and not self.get('show', '--value', '-p', 'DropInPaths', unit), 'managed_unit_has_overrides')
            require(self.get('show', '--value', '-p', 'ActiveState', unit) in ('inactive', 'failed'),
                    'backup_or_renewal_in_progress')
            require(not os.path.lexists(self.paths[name]), 'cutover_dropin_already_exists')
            if name in ('schedule', 'recover'):
                require(self.manager.read(UNITS / unit) == expected_units[unit].encode(), 'backup_unit_changed')
        command = '/usr/bin/python3 -I -B '
        changes['renew'] = unit_override(command + str(SELF) + ' renew-legacy')
        changes['schedule'] = unit_override(command + str(BACKUP) + ' run', after=command + str(BACKUP) + ' after-service')
        changes['recover'] = unit_override(command + str(BACKUP) + ' recover-if-needed')
        bridge = self.private_bridge_status() if legacy.get('bridge_enabled') else None
        return changes, services, bridge, runtime, exposure, office_route

    def make_receipt(self, changes, services, bridge, exposure, office_route):
        self.lib.directory(STATE, 0o700, 0, Path('/'))
        files = {}
        for name, raw in changes.items():
            row = (self.manager.capture(name, self.paths[name], STATE)
                   if os.path.lexists(self.paths[name]) else {'before': None})
            if name == 'moodle':
                require(row['before'] == self.checked_moodle_sha, 'moodle_config_changed_after_check')
            row['after'] = digest(raw)
            files[name] = row
        result = {'schema': 1, 'phase': 'applying', 'files': files, 'services': services, 'bridge': bridge,
                  'exposure': exposure, 'office_route': office_route}
        self.lib.atomic(self.receipt, json_bytes(result))
        return result

    def write(self, name, raw, row):
        path = self.paths[name]
        if row['before'] is None:
            self.lib.directory(path.parent, 0o755, 0, Path('/'))
            require(not os.path.lexists(path), 'dropin_created_during_cutover')
            self.lib.atomic(path, raw)
        else:
            require(digest(self.manager.read(path)) == row['before'], 'file_changed_during_cutover')
            self.manager.replace(path, raw, row)

    def reload(self, services, runtime):
        self.host.test_config()
        self.host.daemon_reload()
        self.host.purge(runtime)
        self.host.reload()
        for unit in services:
            self.get('restart', unit)
            require(self.get('is-active', unit) == 'active', 'connect_restart_failed')

    def health(self, bridge, runtime, exposure='lan'):
        require(ENABLED.is_symlink() and ENABLED.readlink() == SITE, 'public_vhost_link_changed')
        for name, unit in self.units.items():
            require(self.get('show', '--value', '-p', 'DropInPaths', unit) == str(self.paths[name]),
                    'cutover_service_override_not_loaded')
        require(self.host.metadata(runtime) == {'url': ORIGIN, 'sslproxy': True, 'cookiesecure': True},
                'public_moodle_origin_not_effective')
        self.backup.wait_for_https()
        self.public_bridge_status()
        if exposure == 'public':
            self.check_live_ip_policy()
            self.office_login()
        if bridge is not None:
            require(self.private_bridge_status() == bridge, 'private_bridge_response_changed')

    def apply(self, changes, services, bridge, runtime, exposure='lan', office_route='split_dns'):
        row = self.make_receipt(changes, services, bridge, exposure, office_route)
        try:
            for name, raw in changes.items():
                self.write(name, raw, row['files'][name])
            ENABLED.symlink_to(SITE)
            self.lib.sync_directory(ENABLED.parent)
            self.reload(services, runtime)
            self.health(bridge, runtime, exposure)
            row['phase'] = 'active'
            self.lib.atomic(self.receipt, json_bytes(row))
        except BaseException:
            try:
                self.rollback(row, runtime)
            except BaseException:
                raise Refusal('activation_failed_rollback_incomplete') from None
            raise

    def restore_image(self, name, item):
        if item['before'] is None:
            return None
        raw = self.manager.read(STATE / (name + '.before'), True)
        require(digest(raw) == item['before'], 'rollback_before_image_changed')
        return raw

    def preserve_renewed_certificate(self, row, images):
        legacy = self.manager.load()
        require(legacy['phase'] == 'active', 'local_certificate_renewal_incomplete')
        self.manager.guards(legacy)
        baseline = json.loads(images['legacy_state'])
        for key in ('schema', 'topology', 'bridge_enabled', 'runtime', 'unit_hashes', 'tool_sha'):
            require(legacy.get(key) == baseline.get(key), 'local_https_state_changed_since_cutover')
        current_tls = self.manager.read(self.paths['legacy_tls'])
        restored_tls = current_tls
        if legacy.get('bridge_enabled'):
            restored_tls = change_once(current_tls, PUBLIC_BRIDGE, LEGACY_BRIDGE, 'private_bridge_host_changed')
        if row.get('exposure') == 'public':
            restored_tls = change_once(restored_tls, LEGACY_VHOST + LEGACY_LAN_GUARD, LEGACY_VHOST,
                                       'legacy_lan_guard_changed')
        images['legacy_tls'] = restored_tls
        restored_state = copy.deepcopy(legacy)
        restored_state['files']['config']['after'] = digest(images['moodle'])
        restored_state['files']['tls']['after'] = digest(restored_tls)
        images['legacy_state'] = json_bytes(restored_state)

    def rollback(self, row, runtime):
        require(row['schema'] == 1 and row['phase'] in ('applying', 'active'), 'no_cutover_to_rollback')
        require(set(row['files']) <= set(self.paths) and all(unit in ('ustar-connect-receiver.service',
                'ustar-connect-probe.service') for unit in row['services']), 'invalid_cutover_receipt')
        images = {name: self.restore_image(name, item) for name, item in row['files'].items()}
        current_hashes = {}
        for name, item in row['files'].items():
            path = self.paths[name]
            current_hashes[name] = digest(self.manager.read(path)) if os.path.lexists(path) else None
        drift = {name for name, item in row['files'].items()
                 if current_hashes[name] not in (item['before'], item['after'])}
        if drift:
            require(row['phase'] == 'active' and drift <= {'legacy_tls', 'legacy_state'}
                    and current_hashes['moodle'] == row['files']['moodle']['after'], 'file_changed_after_cutover')
            self.preserve_renewed_certificate(row, images)
        if os.path.lexists(ENABLED):
            require(ENABLED.is_symlink() and ENABLED.readlink() == SITE, 'public_vhost_link_changed')
            ENABLED.unlink()
            self.lib.sync_directory(ENABLED.parent)
        for name, raw in images.items():
            path = self.paths[name]
            if raw is not None:
                self.manager.replace(path, raw, row['files'][name])
            elif os.path.lexists(path):
                path.unlink()
                self.lib.sync_directory(path.parent)
        self.reload(row['services'], runtime)
        self.verify_local_configuration(self.manager.load(), self.manager.read(self.paths['moodle']))
        if row['bridge'] is not None:
            require(self.private_bridge_status() == row['bridge'], 'private_bridge_rollback_health_failed')
        row['phase'] = 'rolled_back'
        self.lib.atomic(self.receipt, json_bytes(row))

    def renew_legacy(self):
        # The installed controller keeps its certificate state machine and lock.
        row = json.loads(self.manager.read(self.receipt, True))
        require(row.get('phase') == 'active', 'cutover_receipt_not_active')
        exposure = row.get('exposure', 'lan')
        render = self.manager.render
        self.manager.render = lambda original, folder, enabled: render_legacy(
            render(original, folder, enabled), enabled, exposure)
        return self.manager.renew()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=('check', 'apply', 'check-public-route', 'check-public', 'apply-public',
                                           'rollback', 'renew-legacy'))
    action = parser.parse_args().action
    require(os.geteuid() == 0, 'sudo_required')
    os.umask(0o077)
    for sig in (signal.SIGINT, signal.SIGTERM, signal.SIGHUP):
        signal.signal(sig, interrupt)
    cutover = Cutover()
    if action == 'renew-legacy':
        return cutover.renew_legacy()
    if action == 'check-public-route':
        return {'phase': 'office_route_ready', 'office_route': cutover.check_dns('public')}
    exposure = 'public' if action.endswith('-public') else 'lan'
    producer = cutover.backup.load_operator(cutover.backup.PRODUCER, cutover.backup.PRODUCER_SHA)
    with producer.backup_lock(), cutover.manager.locked():
        row = json.loads(cutover.manager.read(cutover.receipt, True)) if os.path.lexists(cutover.receipt) else None
        if action == 'rollback':
            require(row is not None, 'no_cutover_to_rollback')
            cutover.rollback(row, cutover.host.runtime(cutover.paths['moodle']))
            return {'phase': 'rolled_back', 'origin': OLD_ORIGIN}
        if row and row.get('phase') == 'active':
            require(row.get('exposure', 'lan') == exposure, 'another_cutover_profile_active')
            cutover.health(row['bridge'], cutover.host.runtime(cutover.paths['moodle']), exposure)
            return {'phase': exposure + '_active', 'origin': ORIGIN, 'public_bridge_http': 403}
        plan = cutover.prepare(exposure)
        if action.startswith('check'):
            return {'phase': 'ready_for_' + exposure + '_cutover', 'origin': ORIGIN, 'office_route': plan[-1]}
        cutover.apply(*plan)
        return {'phase': exposure + '_active', 'origin': ORIGIN, 'public_bridge_http': 403, 'office_route': plan[-1]}


if __name__ == '__main__':
    try:
        print(json.dumps(main()))
    except BaseException as error:
        known = isinstance(error, Refusal) or type(error).__name__ == 'Refusal'
        print(json.dumps({'phase': 'refused', 'reason': str(error) if known else type(error).__name__}), file=sys.stderr)
        sys.exit(1)
