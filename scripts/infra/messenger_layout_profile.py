"""Apply the layout update over the exact active Messenger release."""

MESSENGER = TARGET
MESSENGER_STATE = STATE
MESSENGER_MANIFEST = '0e56e603991795a7a58e523b5b1621ad3a31f5f59f050bad5b0536b5db7f1c19'
TARGET = 'ba8b217caa36e74c6ae7879450ad26f4d7f22581'
BEFORE, AFTER = 2026112800, 2026112900
STATE = Path('/var/lib/ustar-messenger-layout-20261129')


def load_package(folder, core, engine, worker):
    manifest, package = load_workplace_package(folder, core, engine, worker)
    # The base loader validates the exact delta. Bind it to the previous app, not the worker commit.
    manifest['before'][MESSENGER] = manifest['before'][BASELINE]
    return manifest, package


def assert_messenger_ready(engine):
    path = MESSENGER_STATE / 'state.json'
    engine.require(os.path.lexists(MESSENGER_STATE), 'messenger_installation_not_confirmed')
    directory = MESSENGER_STATE.lstat()
    engine.require(stat.S_ISDIR(directory.st_mode) and directory.st_uid == os.geteuid()
                   and stat.S_IMODE(directory.st_mode) == 0o700, 'unsafe_messenger_journal_directory')
    engine.require(os.path.lexists(path), 'missing_messenger_journal')
    entry = path.lstat()
    engine.require(stat.S_ISREG(entry.st_mode) and entry.st_uid == os.geteuid() and entry.st_nlink == 1
                   and stat.S_IMODE(entry.st_mode) == 0o600 and entry.st_size < 65536, 'unsafe_messenger_journal')
    state = json.loads(path.read_bytes())
    engine.require(isinstance(state, dict) and state.get('package') == MESSENGER_MANIFEST
                   and state.get('step') == 'active' and state.get('baseline') == PROFILES,
                   'messenger_installation_not_confirmed')


def configure(engine, schema_check):
    engine = configure_workplace(engine, schema_check)
    engine.BASES = (MESSENGER,)

    class Host(engine.Host):
        def verify(self, *, worker, active, interrupted=False):
            status = super().verify(worker=worker, active=active, interrupted=interrupted)
            profiles = json.loads(self.php(['-r', PROFILE_SCHEMA_CHECK], 'position_profile_schema_check_failed'))
            engine.require(profiles == ['present', 'present'], 'position_profile_schema_missing')
            chat = json.loads(self.php(['-r', CHAT_SCHEMA_CHECK], 'messenger_schema_check_failed'))
            engine.require(chat == 'present', 'messenger_schema_missing')
            return status

    class Transaction(engine.Transaction):
        def check(self):
            assert_messenger_ready(engine)
            return super().check()

        def recover(self):
            assert_messenger_ready(engine)
            return super().recover()

    engine.Host, engine.Transaction = Host, Transaction
    return engine
