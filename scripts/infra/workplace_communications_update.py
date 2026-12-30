#!/usr/bin/env python3
"""Install the Workplace communications update on the supported Academy trees."""

import argparse
import json
import os
from pathlib import Path
import signal
import stat
import subprocess
import tempfile
import types


BEFORE, AFTER, THEME = 2026120300, 2026121000, 2026110200
STATE_DIR = 'var/lib/ustar-workplace-communications-20261210'
TOOLS = {'INSTALL.json', 'update.py', 'README.md', 'route_scorm_patch.py', 'connect_team_release.py'}
DOCKER = ('/usr/bin/docker', '--host', 'unix:///var/run/docker.sock')
CLI = '/var/www/html/admin/cli/'
DB_ENDPOINT = 'SELECT json_build_array(current_database(), host(inet_server_addr()), inet_server_port())'
STATUS_PHP = r"""define('CLI_SCRIPT', true); require '/var/www/html/public/config.php';
$schema = ["local_ustar_chat_reaction", "local_ustar_channel_member", "local_ustar_chat_feed_link"];
$manager = $DB->get_manager();
function ispresent($name) {global $manager; return $manager->table_exists(new xmldb_table($name));}
echo json_encode([
    'db' => json_decode($DB->get_field_sql($argv[1]), true, 512, JSON_THROW_ON_ERROR),
    'origin' => $CFG->wwwroot,
    'versions' => [(int)get_config('local_ustar', 'version'), (int)get_config('theme_ustar', 'version')],
    'maintenance' => CLI_MAINTENANCE || !empty($CFG->maintenance_enabled) || !empty($CFG->maintenance_later),
    'schema' => [...array_map('ispresent', $schema), $manager->field_exists('local_ustar_task_meta', 'peerassignment')],
    'hashes' => array_map(static fn($file) => is_file($CFG->dirroot . '/' . $file)
        ? hash_file('sha256', $CFG->dirroot . '/' . $file) : null, array_slice($argv, 2)),
], JSON_THROW_ON_ERROR);"""


def load(folder):
    from hashlib import sha256
    files = {}
    for line in (folder / 'SHA256SUMS').read_text().splitlines():
        expected, name = line.split('  ', 1)
        path = folder / name
        if (Path(name).name != name or name in {'.', '..'} or name in files
                or path.is_symlink() or not path.is_file()):
            raise ValueError('unexpected_archive_members')
        files[name] = path.read_bytes()
        if sha256(files[name]).hexdigest() != expected:
            raise ValueError('archive_checksum_mismatch')
    bundle = json.loads(files['INSTALL.json'])
    if set(files) != TOOLS | set(bundle['content'].values()):
        raise ValueError('incomplete_archive')
    return bundle, files


def module(files, name):
    loaded = types.ModuleType(name)
    exec(compile(files[name + '.py'], '<frozen-' + name + '>', 'exec'), loaded.__dict__)
    return loaded


def runtime(bundle, files, baseline):
    engine = module(files, 'route_scorm_patch')
    cron = module(files, 'connect_team_release')
    cron.AFTER, cron.THEME = AFTER, THEME
    cron.Refused = engine.Refusal
    before, after = bundle['before'][baseline], bundle['after']
    engine.BASELINE, engine.APPLICATION = baseline, bundle['application_commit']
    engine.ADDED = tuple(sorted(set(after) - set(before)))
    engine.CHANGED = tuple(sorted(path for path in before if before[path] != after[path]))
    engine.FILES = engine.CHANGED + engine.ADDED
    manifest = {'schema': 1, 'baseline_commit': baseline, 'application_commit': engine.APPLICATION,
                'before': before, 'after': after}
    payload = {path: files[bundle['content'][path]] for path in engine.FILES}
    must = engine.require

    class Host(engine.Host):
        dbid = None

        def run(self, args, *, raw=None, timeout=120):
            if args[0] == 'docker':
                args = [*DOCKER, *args[1:]]
            result = subprocess.run(args, input=raw, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                                    timeout=timeout, check=False,
                                    env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL': 'C.UTF-8'})
            must(result.returncode == 0 and len(result.stdout) <= 1024**2, 'host_command_failed:' + str(args[0]))
            return result.stdout

        def php(self, *args, timeout=120):
            return self.run(['docker', 'exec', '-u', 'www-data', self.container_id, 'php', *args], timeout=timeout)

        def lint(self, raw):
            if raw.startswith(b'<?php'):
                super().lint(raw)

        def status(self, paths=()):
            return json.loads(self.php('-r', STATUS_PHP, '--', DB_ENDPOINT, *paths, timeout=30))

        def maintenance(self, enabled):
            self.php(CLI + 'maintenance.php', '--enable' if enabled else '--disable')
            must(self.status()['maintenance'] is enabled, 'maintenance_not_effective')

        def confirm_database(self, expected):
            dbid = self.run(['docker', 'inspect', '--format', '{{.Id}}', 'ustar_postgres'], timeout=15).decode().strip()
            must(dbid and self.dbid in (None, dbid), 'database_container_replaced')
            self.dbid = dbid
            result = self.run(['docker', 'exec', dbid, 'sh', '-ec',
                'exec psql -X -qtA -v ON_ERROR_STOP=1 -U "${POSTGRES_USER:?}" -d "${POSTGRES_DB:?}" '
                "-c \"SELECT json_build_array(current_database(), current_setting('port')::integer)\""], timeout=30)
            networks = json.loads(self.run(['docker', 'inspect', '--format', '{{json .NetworkSettings.Networks}}', dbid]))
            addresses = {address for network in networks.values() for address in
                         (network['IPAddress'], network['GlobalIPv6Address']) if address}
            must(json.loads(result) == [expected[0], expected[2]] and expected[1] in addresses,
                 'moodle_database_container_mismatch')

        def backup_database(self, path):
            with path.open('xb') as dump:
                result = subprocess.run([*DOCKER, 'exec', self.dbid, 'sh', '-ec',
                    'exec pg_dump -Fc -U "${POSTGRES_USER:?}" -d "${POSTGRES_DB:?}"'],
                    stdin=subprocess.DEVNULL, stdout=dump, stderr=subprocess.PIPE, timeout=1200)
                must(result.returncode == 0 and dump.tell() > 512, 'database_backup_failed')
                dump.flush()
                os.fsync(dump.fileno())
            with path.open('rb') as dump:
                result = subprocess.run([*DOCKER, 'exec', '-i', self.dbid, 'pg_restore', '-l'], stdin=dump,
                                        stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, timeout=120)
            must(result.returncode == 0, 'database_backup_unreadable')
            engine.sync(path.parent)

        def smoke(self, origin):
            must(origin == 'https://ustart.ru', 'unexpected_site_origin')
            result = self.run(['/usr/bin/curl', '-q', '--noproxy', '*', '--silent', '--show-error',
                               '--location', '--max-redirs', '4', '--proto-redir', '=https',
                               '--connect-timeout', '5', '--max-time', '20', '--output', '/dev/null',
                               '--write-out', '%{http_code}', '--resolve', 'ustart.ru:443:127.0.0.1',
                               origin + '/login/index.php'], timeout=25)
            must(result == b'200', 'academy_login_probe_failed')

    class Update(engine.Patch):
        def __init__(self, root, host):
            super().__init__(root, manifest, payload, host)
            self.base = self.root / STATE_DIR

        def cron_plan(self, expected=None, commit=False):
            def trusted(path):
                raw, metadata = engine.read(self.root / path.relative_to('/'))
                must(metadata['uid'] == os.geteuid() and not metadata['mode'] & 0o022, 'untrusted_cron_source')
                return raw, metadata
            schedule, _ = trusted(cron.CRON_SCHEDULE)
            must(engine.digest(schedule) == cron.CRON_SCHEDULE_SHA256, 'cron_schedule_drift')
            paths = [cron.CRON_SCRIPT, cron.CRON_INFO]
            current = [trusted(path) for path in paths]
            plan, *desired = cron.cron_update(*(raw for raw, _ in current), expected=expected)
            if commit:
                for path, (raw, metadata), target in zip(paths, current, desired):
                    if target != raw:
                        engine.atomic(self.root / path.relative_to('/'), target, metadata)
            return plan

        def inspect(self, state, active):
            self.verify(active)
            must(self.identity(state)['State']['Running'], 'web_not_running')
            paths = sorted(after)
            status = self.host.status(paths)
            images = after if active else before
            must(status['hashes'] == [images.get(path, {}).get('sha256') for path in paths], 'web_mount_source_mismatch')
            must(status['origin'] == 'https://ustart.ru', 'unexpected_site_origin')
            must(status['versions'] == [AFTER if active else BEFORE, THEME]
                 and status['schema'] == [active] * 4, 'unexpected_database_version_or_schema')
            return status

        def report(self, phase, state=None):
            return {'phase': phase, 'baseline_commit': baseline, 'application_commit': engine.APPLICATION,
                    'theme_ustar': THEME,
                    **({'local_ustar': AFTER if phase == 'active' else BEFORE} if phase != 'recovery_required' else {}),
                    **({'backup': state['database_backup']} if state and 'database_backup' in state else {})}

        def checked(self):
            state = self.saved()
            phase = state['phase'] if state else 'ready'
            if phase not in ('ready', 'active', 'rolled_back'):
                return self.report('recovery_required', state)
            active = phase == 'active'
            status = self.inspect(state, active)
            must(not status['maintenance'], 'existing_maintenance')
            must(self.cron_plan()['before'] == status['versions'], 'cron_version_drift')
            self.host.confirm_database(status['db'])
            return self.report(phase, state)

        def check(self):
            with self.locks():
                return self.checked()

        def complete(self, state):
            self.verify(True)
            must(self.identity(state)['State']['Running'], 'web_not_running')
            paths = sorted(after)
            status = self.host.status(paths)
            must(status['hashes'] == [after[path]['sha256'] for path in paths], 'web_mount_source_mismatch')
            self.host.confirm_database(status['db'])
            must(self.host.dbid == state['dbid'], 'database_container_replaced')
            if state['phase'] == 'migrating':
                must(status['maintenance'] and status['versions'] in ([BEFORE, THEME], [AFTER, THEME]),
                     'unexpected_migration_state')
                if status['versions'][0] == BEFORE:
                    self.host.php(CLI + 'upgrade.php', '--non-interactive', timeout=900)
                self.host.php(CLI + 'purge_caches.php')
                must(self.inspect(state, True)['maintenance'], 'migration_maintenance_required')
                self.cron_plan(state['cron'], commit=True)
                self.record(state, 'releasing')
            must(self.cron_plan()['before'] == [AFTER, THEME], 'cron_version_drift')
            try:
                if self.inspect(state, True)['maintenance']:
                    self.host.maintenance(False)
                self.host.smoke(status['origin'])
            except Exception:
                self.host.maintenance(True)
                raise
            self.record(state, 'active')
            return self.report('active', state)

        def apply(self):
            with self.locks(True):
                ready = self.checked()
                if ready['phase'] == 'active':
                    return ready
                must(ready['phase'] in ('ready', 'rolled_back'), 'recovery_required')
                cron_plan = self.cron_plan()
                for raw in self.payload.values():
                    self.host.lint(raw)
                state = {'manifest': self.manifest, 'container_id': self.host.container_id,
                         'dbid': self.host.dbid, 'cron': cron_plan, 'files': {}}
                for index, name in enumerate(engine.FILES):
                    backup = None
                    metadata = None
                    if name in engine.CHANGED:
                        raw, metadata = engine.read(self.web / name)
                        backup = f'before-{index}'
                        engine.atomic(self.base / backup, raw, {'uid': os.geteuid(), 'gid': os.getegid(), 'mode': 0o600})
                    state['files'][name] = {'before': metadata, 'backup': backup}
                self.record(state, 'prepared')
                self.host.maintenance(True)
                directory = Path(tempfile.mkdtemp(prefix='db-backup-', dir=self.base))
                dump = directory / 'postgres-before.dump'
                self.host.backup_database(dump)
                state['database_backup'] = str(dump)
                self.record(state, 'prepared')
                self.verify(False)
                self.host.stop()
                must(not self.identity(state)['State']['Running'], 'web_stop_not_confirmed')
                for name in engine.FILES:
                    metadata = state['files'][name]['before'] or {
                        'uid': os.geteuid(), 'gid': (self.web / name).parent.stat().st_gid, 'mode': 0o644}
                    self.write(name, self.payload[name], metadata)
                self.verify(True)
                self.host.start()
                self.record(state, 'migrating')
                return self.complete(state)

        def recover(self):
            with self.locks(True):
                state = self.saved()
                must(state, 'journal_missing')
                if state['phase'] in ('active', 'rolled_back'):
                    status = self.inspect(state, state['phase'] == 'active')
                    if state['phase'] == 'rolled_back' and status['maintenance']:
                        self.host.maintenance(False)
                    return self.checked()
                if state['phase'] == 'prepared':
                    self.rollback(state)
                    status = self.inspect(state, False)
                    if status['maintenance']:
                        self.host.maintenance(False)
                    self.host.smoke(status['origin'])
                    return self.report('rolled_back', state)
                must(state['phase'] in ('migrating', 'releasing'), 'unknown_journal_phase')
                return self.complete(state)

    return engine, Host, Update


def select_baseline(root, bundle, engine):
    journal = root / STATE_DIR / 'state.json'
    if os.path.lexists(journal):
        raw, metadata = engine.read(journal)
        engine.require(metadata['uid'] == os.geteuid() and metadata['mode'] == 0o600, 'unsafe_journal')
        baseline = json.loads(raw)['manifest']['baseline_commit']
        engine.require(baseline in bundle['before'], 'unexpected_journal_baseline')
        return baseline
    web = root / engine.WEB
    paths = sorted(bundle['after'])
    live = {path: engine.Patch.image(engine.read(web / path)[0]) for path in paths if os.path.lexists(web / path)}
    matches = [baseline for baseline, images in bundle['before'].items() if live == images]
    engine.require(len(matches) == 1, 'unsupported_workplace_source')
    return matches[0]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    for action in ('verify', 'check', 'upgrade', 'recover'):
        mode.add_argument('--' + action, dest='action', action='store_const', const=action)
    parser.add_argument('--acknowledge-outage', action='store_true')
    args = parser.parse_args()
    folder = Path(__file__).absolute().parent
    os.umask(0o077)

    def interrupted(_signum, _frame):
        raise ValueError('operator_interrupted')

    for signum in (signal.SIGTERM, signal.SIGINT, signal.SIGHUP):
        signal.signal(signum, interrupted)
    update = None
    try:
        if args.action != 'verify':
            info = folder.lstat()
            if (os.geteuid() != 0 or any(path.is_symlink() for path in (folder, *folder.parents))
                    or info.st_uid != 0 or stat.S_IMODE(info.st_mode) != 0o700):
                raise ValueError('private_root_archive_required')
            if args.action != 'check' and not args.acknowledge_outage:
                raise ValueError('outage_acknowledgement_required')
        bundle, files = load(folder)
        root = Path('/')
        if args.action == 'verify':
            for baseline in bundle['before']:
                engine, _, Update = runtime(bundle, files, baseline)
                Update(root, None)
            result = {'phase': 'package_verified', 'application_commit': bundle['application_commit'],
                      'supported_baselines': list(bundle['before']), 'local_ustar': AFTER, 'theme_ustar': THEME}
        else:
            baseline = select_baseline(root, bundle, module(files, 'route_scorm_patch'))
            engine, Host, Update = runtime(bundle, files, baseline)
            required = ('run/ustar-cron/lock', 'run/ustar-backup/lock')
            optional = (*engine.LOCKS, 'var/lib/ustar-workplace-review-463b72a4/lock',
                        'var/lib/ustar-messenger-directory-20261208/lock', 'var/lib/ustar-messenger-company-20261208/lock')
            engine.LOCKS = tuple(dict.fromkeys((*required, *(path for path in optional if os.path.lexists(root / path)))))
            update = Update(root, Host())
            result = getattr(update, 'apply' if args.action == 'upgrade' else args.action)()
        print(json.dumps({**result, 'schema_changed': True, 'worker_changed': False}, sort_keys=True))
        return 2 if result['phase'] == 'recovery_required' else 0
    except (ValueError, KeyError, OSError, subprocess.SubprocessError, RuntimeError) as error:
        reason = str(error) if isinstance(error, ValueError) else type(error).__name__
        phase = 'refused'
        if update:
            try:
                state = update.saved()
                if state and state['phase'] not in ('active', 'rolled_back'):
                    phase = 'recovery_required'
            except (OSError, ValueError, KeyError):
                pass
        print(json.dumps({'phase': phase, 'reason': reason}, sort_keys=True))
        return 2


if __name__ == '__main__':
    raise SystemExit(main())
