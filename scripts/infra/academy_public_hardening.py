#!/usr/bin/env python3
"""Apply scoped HTTPS headers and Moodle login protection with rollback."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import signal
import stat
import subprocess
import sys
import tempfile
from types import ModuleType


ORIGIN = 'https://ustart.ru'
BASE = Path('/var/lib/ustar-academy-public-security')
STATE = BASE / 'transaction.json'
AVAILABLE = Path('/etc/apache2/conf-available/90-ustar-public-security.conf')
ENABLED = Path('/etc/apache2/conf-enabled/90-ustar-public-security.conf')
HOOK = Path('/etc/letsencrypt/renewal-hooks/deploy/50-ustar-public-apache')
BACKUP = Path('/usr/local/sbin/USTAR_ACADEMY_PUBLIC_BACKUP_20261207.py')
BACKUP_SHA = '97ecc006f45643f6d2f5743545c10bdbadb45e8eee04c0e6a96fdffb3ff3f29d'
SETTINGS = ('lockoutthreshold', 'lockoutwindow', 'lockoutduration', 'cronclionly')
SCOPE = 'expr=%{HTTPS} == \'on\' && %{HTTP_HOST} =~ m#(?i)^ustart[.]ru(?::443)?$#'
HEADERS = {
    'Strict-Transport-Security': 'max-age=86400',
    'X-Content-Type-Options': 'nosniff',
    'Referrer-Policy': 'strict-origin-when-cross-origin',
}
DEPLOY_HOOK = b'''#!/bin/sh
set -eu
test "${RENEWED_LINEAGE:-}" = /etc/letsencrypt/live/ustart.ru || exit 0
/usr/sbin/apache2ctl -t
/usr/bin/systemctl reload apache2.service
'''
PHP = r'''
define('CLI_SCRIPT', true);
require '/var/www/html/public/config.php';
$keys = ['lockoutthreshold', 'lockoutwindow', 'lockoutduration', 'cronclionly'];
$input = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
$read = static function(string $key): ?string {
    global $DB;
    $value = $DB->get_field('config', 'value', ['name' => $key]);
    return $value === false ? null : (string)$value;
};
if (($input['changes'] ?? []) !== []) {
    if ($CFG->wwwroot !== 'https://ustart.ru') { exit(3); }
    $transaction = $DB->start_delegated_transaction();
    foreach ($input['changes'] as $name => $change) {
        if (!in_array($name, $keys, true) || array_key_exists($name, $CFG->config_php_settings)
                || $read($name) !== $change['expected']) { exit(4); }
    }
    foreach ($input['changes'] as $name => $change) {
        set_config($name, $change['value'], null, true);
        if ($read($name) !== $change['value']) { exit(5); }
    }
    $transaction->allow_commit();
}
$settings = [];
foreach ($keys as $name) {
    $settings[$name] = ['stored' => $read($name), 'effective' => $CFG->$name ?? null,
                        'forced' => array_key_exists($name, $CFG->config_php_settings)];
}
echo json_encode(['origin' => $CFG->wwwroot, 'release' => $CFG->release ?? '',
                  'sslproxy' => !empty($CFG->sslproxy), 'cookiesecure' => !empty($CFG->cookiesecure),
                  'mfa' => !empty(get_config('tool_mfa', 'enabled')),
                  'admin_count' => count(get_admins()),
                  'password_policy' => !empty($CFG->passwordpolicy),
                  'min_password_length' => (int)($CFG->minpasswordlength ?? 0),
                  'force_login' => !empty($CFG->forcelogin),
                  'auth_without_password' => in_array('none', explode(',', $CFG->auth ?? ''), true),
                  'settings' => $settings], JSON_THROW_ON_ERROR);
'''


class Refusal(RuntimeError):
    pass


def require(condition, reason):
    if not condition:
        raise Refusal(reason)


def trusted_parents(path):
    for parent in path.parents:
        info = parent.lstat()
        require(stat.S_ISDIR(info.st_mode) and info.st_uid == 0 and not info.st_mode & 0o022,
                'untrusted_security_directory')


def read(path, limit=256 * 1024):
    trusted_parents(path)
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as handle:
        info = os.fstat(handle.fileno())
        require(stat.S_ISREG(info.st_mode) and info.st_uid == 0 and info.st_nlink == 1
                and not info.st_mode & 0o022 and info.st_size <= limit, 'untrusted_security_file')
        raw = handle.read(limit + 1)
    require(len(raw) <= limit, 'security_file_too_large')
    return raw


def run(args, reason, *, data=None, timeout=30):
    try:
        result = subprocess.run(args, input=data, capture_output=True, timeout=timeout,
                                env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL': 'C'}, check=False)
    except (OSError, subprocess.SubprocessError):
        raise Refusal(reason) from None
    require(result.returncode == 0 and len(result.stdout) <= 128 * 1024, reason)
    return result.stdout


def moodle(changes=None):
    raw = run(['/usr/bin/docker', 'exec', '-i', '-u', 'www-data', 'ustar_moodle', 'php', '-r', PHP],
              'moodle_security_config_unavailable', data=json.dumps({'changes': changes or {}}).encode())
    value = json.loads(raw)
    require(value['origin'] == ORIGIN and value['sslproxy'] and value['cookiesecure'], 'public_moodle_origin_required')
    return value


def policy(settings):
    desired = {}
    warnings = []
    threshold = int(settings['lockoutthreshold']['effective'] or 0)
    if threshold <= 0:
        defaults = {'lockoutthreshold': '10', 'lockoutwindow': '900', 'lockoutduration': '900'}
        if any(settings[key]['forced'] for key in defaults):
            warnings.append('login_lockout_forced_in_config_php')
        else:
            desired.update(defaults)
    elif threshold > 10:
        if settings['lockoutthreshold']['forced']:
            warnings.append('login_lockout_forced_in_config_php')
        else:
            desired['lockoutthreshold'] = '10'
    if not int(settings['cronclionly']['effective'] or 0):
        if settings['cronclionly']['forced']:
            warnings.append('cli_cron_forced_in_config_php')
        else:
            desired['cronclionly'] = '1'
    changes = {name: {'expected': settings[name]['stored'], 'value': value} for name, value in desired.items()}
    return changes, warnings


def https_headers():
    raw = run(['/usr/bin/curl', '--disable', '--noproxy', '*', '--silent', '--show-error', '--fail',
               '--connect-timeout', '3', '--max-time', '10', '--resolve', 'ustart.ru:443:127.0.0.1',
               '--output', '/dev/null', '--dump-header', '-', ORIGIN + '/login/index.php'], 'public_https_failed')
    result = {key.lower(): [] for key in HEADERS}
    for line in raw.decode('iso-8859-1').splitlines():
        name, sep, value = line.partition(':')
        if sep and name.lower() in result:
            result[name.lower()].append(value.strip())
    return result


def header_config(names):
    return ''.join(f'Header onsuccess unset {name} "{SCOPE}"\n'
                   f'Header always set {name} "{HEADERS[name]}" "{SCOPE}"\n' for name in names).encode()


def headers_match(names, observed):
    return all(observed[name.lower()] == [HEADERS[name]] for name in names)


def atomic(path, content, mode=0o600):
    trusted_parents(path)
    fd, name = tempfile.mkstemp(prefix='.ustar-security.', dir=path.parent)
    try:
        with os.fdopen(fd, 'wb') as stream:
            stream.write(content)
            os.fchmod(stream.fileno(), mode)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(name, path)
        sync_directory(path.parent)
    finally:
        if os.path.exists(name):
            os.unlink(name)


def sync_directory(path):
    fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def save(row):
    atomic(STATE, (json.dumps(row, sort_keys=True) + '\n').encode())


def reload_apache():
    run(['/usr/sbin/apache2ctl', '-t'], 'apache_config_check_failed')
    run(['/usr/bin/systemctl', 'reload', 'apache2.service'], 'apache_reload_failed')


def restore(row):
    require(row['phase'] in ('applying', 'active'), 'hardening_is_not_active')
    current = moodle()['settings']
    reverse = {}
    for name, change in row['changes'].items():
        require(name in SETTINGS and current[name]['stored'] in (change['expected'], change['value']),
                'moodle_security_setting_changed')
        if current[name]['stored'] == change['value'] and change['value'] != change['expected']:
            reverse[name] = {'expected': change['value'], 'value': change['expected']}
    for path, content in ((AVAILABLE, header_config(row['headers'])), (HOOK, DEPLOY_HOOK)):
        if os.path.lexists(path):
            require(read(path) == content, 'security_file_changed')
    if os.path.lexists(ENABLED):
        require(ENABLED.is_symlink() and ENABLED.readlink() == AVAILABLE, 'security_link_changed')
    if reverse:
        moodle(reverse)
    for path in (ENABLED, AVAILABLE, HOOK):
        if os.path.lexists(path):
            path.unlink()
            sync_directory(path.parent)
    reload_apache()
    https_headers()
    row['phase'] = 'rolled_back'
    save(row)


def apply(changes, warnings, names):
    require(not any(os.path.lexists(path) for path in (AVAILABLE, ENABLED, HOOK)), 'existing_security_files')
    row = {'phase': 'applying', 'changes': changes, 'warnings': warnings, 'headers': names}
    save(row)
    try:
        if names:
            atomic(AVAILABLE, header_config(names), mode=0o644)
            ENABLED.symlink_to(AVAILABLE)
            sync_directory(ENABLED.parent)
        atomic(HOOK, DEPLOY_HOOK, mode=0o700)
        if names:
            reload_apache()
            require(headers_match(names, https_headers()), 'public_security_headers_not_effective')
        if changes:
            moodle(changes)
        row['phase'] = 'active'
        save(row)
    except BaseException:
        try:
            restore(row)
        except BaseException:
            raise Refusal('hardening_failed_rollback_incomplete') from None
        raise
    return row


def backup_lock():
    raw = read(BACKUP)
    require(hashlib.sha256(raw).hexdigest() == BACKUP_SHA, 'public_backup_adapter_sha_mismatch')
    module = ModuleType(BACKUP.stem)
    module.__file__ = str(BACKUP)
    exec(compile(raw, str(BACKUP), 'exec'), module.__dict__)
    return module.load_operator(module.PRODUCER, module.PRODUCER_SHA).backup_lock()


def interrupted(*_):
    raise InterruptedError()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=('check', 'apply', 'rollback'))
    action = parser.parse_args().action
    require(os.geteuid() == 0, 'sudo_required')
    os.umask(0o077)
    for sig in (signal.SIGINT, signal.SIGTERM, signal.SIGHUP):
        signal.signal(sig, interrupted)
    trusted_parents(BASE)
    BASE.mkdir(mode=0o700, exist_ok=True)
    trusted_parents(STATE)
    require(stat.S_IMODE(BASE.lstat().st_mode) == 0o700, 'security_state_not_private')
    with backup_lock():
        row = json.loads(read(STATE)) if os.path.lexists(STATE) else None
        if action == 'rollback':
            require(row is not None, 'hardening_receipt_missing')
            restore(row)
            return {'phase': 'rolled_back'}
        current = moodle()
        headers = https_headers()
        changes, warnings = policy(current['settings'])
        names = [name for name in HEADERS if not headers[name.lower()]]
        if action == 'check':
            return {'phase': 'checked', 'moodle': current, 'headers': headers,
                    'planned_headers': names, 'planned_settings': {name: value['value'] for name, value in changes.items()},
                    'warnings': warnings}
        if row and row['phase'] == 'active':
            if row['headers']:
                require(ENABLED.is_symlink() and ENABLED.readlink() == AVAILABLE, 'security_link_changed')
                require(read(AVAILABLE) == header_config(row['headers']), 'security_files_changed')
            require(read(HOOK) == DEPLOY_HOOK, 'security_files_changed')
            require(headers_match(row['headers'], headers), 'security_headers_changed')
            require(all(current['settings'][name]['stored'] == change['value']
                        for name, change in row['changes'].items()), 'moodle_security_setting_changed')
            return {'phase': 'active', 'moodle': current, 'warnings': warnings}
        require(row is None or row['phase'] == 'rolled_back', 'hardening_rollback_required')
        result = apply(changes, warnings, names)
        return {'phase': result['phase'], 'moodle': moodle(), 'headers': https_headers(), 'warnings': warnings}


if __name__ == '__main__':
    try:
        print(json.dumps(main(), ensure_ascii=False))
    except BaseException as error:
        known = isinstance(error, Refusal) or type(error).__name__ == 'Refusal'
        print(json.dumps({'phase': 'refused', 'reason': str(error) if known else type(error).__name__}), file=sys.stderr)
        sys.exit(1)
