"""Qualify the Messenger follow-up on either published baseline."""

POLISH_TARGET = TARGET
POLISH_STATE = STATE
POLISH_MANIFEST = '@POLISH_MANIFEST@'
POLISH_INDEX = @POLISH_INDEX@
LEARNING_BASELINE = '@LEARNING_BASELINE@'
TARGET = '@QUALIFIED_TARGET@'
BEFORE, AFTER = 2026113001, 2026113003
STATE = Path('/var/lib/ustar-messenger-qualified-20261130')
QUALIFIED_BASES = {CALENDAR_TARGET: 2026113001, **dict.fromkeys(MESSENGER_BASES, 2026113001), POLISH_TARGET: 2026113002}
configure_messenger_polish = configure


def load_package(folder, core, engine, worker):
    manifest, package = load_workplace_package(folder, core, engine, worker)
    before = manifest['before'][BASELINE]
    manifest['before'][CALENDAR_TARGET] = before
    for label, previous in MESSENGER_BASES.items():
        index = previous | {'classes/learning_tasks.php': LEARNING_BASELINE}
        engine.require(engine.digest_index(index) and set(index) == set(before), 'invalid_messenger_baseline_index')
        manifest['before'][label] = index
    engine.require(engine.digest_index(POLISH_INDEX) and set(POLISH_INDEX) == set(manifest['after']),
                   'invalid_polish_baseline_index')
    manifest['before'][POLISH_TARGET] = POLISH_INDEX
    return manifest, package


def configure(engine, schema_check):
    engine = configure_messenger_polish(engine, schema_check)
    engine.BASES = tuple(QUALIFIED_BASES)

    def require_polish_journal(source):
        path = POLISH_STATE / 'state.json'
        if not os.path.lexists(POLISH_STATE):
            engine.require(source != POLISH_TARGET, 'polish_journal_missing')
            return
        directory = POLISH_STATE.lstat()
        engine.require(stat.S_ISDIR(directory.st_mode) and directory.st_uid == os.geteuid()
                       and stat.S_IMODE(directory.st_mode) == 0o700, 'unsafe_polish_journal_directory')
        if not os.path.lexists(path):
            engine.require(source != POLISH_TARGET, 'polish_journal_missing')
            return
        entry = path.lstat()
        engine.require(stat.S_ISREG(entry.st_mode) and entry.st_uid == os.geteuid() and entry.st_nlink == 1
                       and stat.S_IMODE(entry.st_mode) == 0o600 and entry.st_size < 65536, 'unsafe_polish_journal')
        state = json.loads(path.read_bytes())
        phase = 'active' if source == POLISH_TARGET else 'rolled_back'
        engine.require(state.get('package') == POLISH_MANIFEST and state.get('step') == phase
                       and state.get('baseline') in (CALENDAR_TARGET, *MESSENGER_BASES),
                       'polish_update_unconfirmed')

    class Transaction(engine.Transaction):
        def select_baseline(self):
            global BEFORE
            state = self.read()
            source = state['baseline'] if state and state['step'] != 'rolled_back' else self.host.inspect_source()
            engine.require(source in QUALIFIED_BASES, 'application_source_drift')
            require_polish_journal(source)
            BEFORE = engine.BEFORE = QUALIFIED_BASES[source]

        def check(self):
            self.select_baseline()
            return super().check()

        def recover(self):
            self.select_baseline()
            return super().recover()

    engine.Transaction = Transaction
    return engine
