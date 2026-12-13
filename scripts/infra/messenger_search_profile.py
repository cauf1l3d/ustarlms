"""Install over the validated, active Messenger 3003 transaction."""

QUALIFIED_TARGET = TARGET
QUALIFIED_STATE = STATE
QUALIFIED_MANIFEST = '@QUALIFIED_MANIFEST@'
TARGET = '@SEARCH_TARGET@'
BEFORE, AFTER = 2026113003, 2026120100
STATE = Path('/var/lib/ustar-messenger-search-20261201')


def load_package(folder, core, engine, worker):
    manifest, package = load_workplace_package(folder, core, engine, worker)
    manifest['before'][QUALIFIED_TARGET] = manifest['before'][BASELINE]
    return manifest, package


def configure(engine, schema_check):
    engine = configure_messenger_polish(engine, schema_check)
    engine.BASES = (QUALIFIED_TARGET,)

    def require_qualified_journal():
        path = QUALIFIED_STATE / 'state.json'
        engine.require(os.path.lexists(path), 'messenger_3003_journal_required')
        directory = QUALIFIED_STATE.lstat()
        entry = path.lstat()
        engine.require(stat.S_ISDIR(directory.st_mode) and directory.st_uid == os.geteuid()
                       and stat.S_IMODE(directory.st_mode) == 0o700 and stat.S_ISREG(entry.st_mode)
                       and entry.st_uid == os.geteuid() and entry.st_nlink == 1
                       and stat.S_IMODE(entry.st_mode) == 0o600 and entry.st_size < 65536, 'unsafe_messenger_3003_journal')
        state = json.loads(path.read_bytes())
        engine.require(state.get('package') == QUALIFIED_MANIFEST and state.get('step') == 'active'
                       and state.get('baseline') in QUALIFIED_BASES, 'messenger_3003_not_active')

    class Transaction(engine.Transaction):
        def check(self):
            require_qualified_journal()
            return super().check()

        def recover(self):
            require_qualified_journal()
            return super().recover()

    engine.Transaction = Transaction
    return engine
