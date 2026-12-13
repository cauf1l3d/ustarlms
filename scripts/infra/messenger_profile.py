"""Install Messenger on the exact personal position models release."""

PROFILES = TARGET
PROFILES_STATE = STATE
PROFILES_MANIFEST = '7d8299ab993617f62b7f4df5b930f38e8938422fe69bbc0e06b10c903d7124c7'
TARGET = '76814a0605bdbcc629caae881881201788fb1194'
BEFORE, AFTER = 2026112400, 2026112800
STATE = Path('/var/lib/ustar-messenger-20261128')
load_profiles_package = load_package

CHAT_SCHEMA_CHECK = r'''
define('CLI_SCRIPT', true);
require "/var/www/html/config.php";
$manager = $DB->get_manager();
$table = 'local_ustar_chat_message';
if (!$manager->table_exists(new xmldb_table($table))) {
    echo json_encode('absent');
    return;
}
$columns = $DB->get_columns($table, false);
$expected = ['id', 'messageid', 'conversationid', 'replyto', 'revision', 'pinned'];
$expectedindexes = [
    'messageid' => true,
    'conversationid,pinned' => false,
    'replyto' => false,
];
foreach ($DB->get_indexes($table) as $index) {
    $key = implode(',', $index['columns']);
    if (array_key_exists($key, $expectedindexes) && $index['unique'] === $expectedindexes[$key]) {
        unset($expectedindexes[$key]);
    }
}
echo json_encode(!array_diff($expected, array_keys($columns)) && !$expectedindexes ? 'present' : 'invalid');
'''


def load_package(folder, core, engine, worker):
    manifest, package = load_profiles_package(folder, core, engine, worker)
    previous = manifest['profiles_source']
    engine.require(engine.digest_index(previous), 'invalid_profiles_source')
    engine.require(set(engine.changes(previous, manifest['after']))
                   <= set(engine.changes(manifest['before'][BASELINE], manifest['after'])), 'incomplete_messenger_payload')
    manifest['before'][PROFILES] = previous
    return manifest, package


def assert_profiles_ready(engine):
    directory = PROFILES_STATE
    path = directory / 'state.json'
    engine.require(os.path.lexists(directory), 'profiles_installation_not_confirmed')
    entry = directory.lstat()
    engine.require(stat.S_ISDIR(entry.st_mode) and entry.st_uid == os.geteuid()
                   and stat.S_IMODE(entry.st_mode) == 0o700, 'unsafe_profiles_journal_directory')
    engine.require(os.path.lexists(path), 'missing_profiles_journal')
    entry = path.lstat()
    engine.require(stat.S_ISREG(entry.st_mode) and entry.st_uid == os.geteuid() and entry.st_nlink == 1
                   and stat.S_IMODE(entry.st_mode) == 0o600 and entry.st_size < 65536, 'unsafe_profiles_journal')
    state = json.loads(path.read_bytes())
    engine.require(isinstance(state, dict) and state.get('package') == PROFILES_MANIFEST
                   and state.get('step') == 'active' and state.get('baseline') == ASSIGNMENT,
                   'profiles_installation_not_confirmed')


def verify_messenger_schema(host, engine, status, interrupted):
    profiles = json.loads(host.php(['-r', PROFILE_SCHEMA_CHECK], 'position_profile_schema_check_failed'))
    engine.require(profiles == ['present', 'present'], 'position_profile_schema_missing')
    chat = json.loads(host.php(['-r', CHAT_SCHEMA_CHECK], 'messenger_schema_check_failed'))
    if status['local_ustar'] == AFTER:
        engine.require(chat == 'present', 'messenger_schema_missing')
    elif interrupted:
        engine.require(chat in ('absent', 'present'), 'messenger_schema_partial_drift')
    else:
        engine.require(chat == 'absent', 'unexpected_messenger_schema')


def configure(engine, schema_check):
    engine = configure_workplace(engine, schema_check)
    engine.BASES = (PROFILES,)

    class Host(engine.Host):
        def verify(self, *, worker, active, interrupted=False):
            status = super().verify(worker=worker, active=active, interrupted=interrupted)
            verify_messenger_schema(self, engine, status, interrupted)
            return status

    class Transaction(engine.Transaction):
        def check(self):
            assert_profiles_ready(engine)
            return super().check()

        def recover(self):
            assert_profiles_ready(engine)
            return super().recover()

    engine.Host, engine.Transaction = Host, Transaction
    return engine
