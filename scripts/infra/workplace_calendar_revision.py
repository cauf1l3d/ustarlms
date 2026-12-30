"""Calendar release baselines layered over the verified Workplace operator."""

WORKPLACE_INITIAL_TARGET = '@WORKPLACE_TARGET@'
WORKPLACE_INITIAL_STATE = STATE
WORKPLACE_INITIAL_MANIFEST = '@WORKPLACE_MANIFEST@'
WORKPLACE_INITIAL_INDEX = @WORKPLACE_INDEX@
TARGET = '@CALENDAR_TARGET@'
STATE = Path('/var/lib/ustar-workplace-calendar-20261130')
WORKPLACE_BASE_VERSIONS = {REVIEWED_MESSENGER: 2026112901, WORKPLACE_INITIAL_TARGET: 2026113000}
load_refactor_package = load_package
configure_refactor = configure


def load_package(folder, core, engine, worker):
    manifest, package = load_refactor_package(folder, core, engine, worker)
    engine.require(engine.digest_index(WORKPLACE_INITIAL_INDEX)
                   and set(WORKPLACE_INITIAL_INDEX) == set(manifest['after']), 'invalid_initial_workplace_index')
    manifest['before'][WORKPLACE_INITIAL_TARGET] = WORKPLACE_INITIAL_INDEX
    return manifest, package


def configure(engine, schema_check):
    engine = configure_refactor(engine, schema_check)
    engine.BASES = tuple(WORKPLACE_BASE_VERSIONS)

    def check_initial_journal(baseline):
        path = WORKPLACE_INITIAL_STATE / 'state.json'
        if not os.path.lexists(WORKPLACE_INITIAL_STATE):
            engine.require(baseline != WORKPLACE_INITIAL_TARGET, 'initial_workplace_journal_missing')
            return
        folder = WORKPLACE_INITIAL_STATE.lstat()
        engine.require(stat.S_ISDIR(folder.st_mode) and folder.st_uid == os.geteuid()
                       and stat.S_IMODE(folder.st_mode) == 0o700, 'unsafe_initial_workplace_directory')
        if not os.path.lexists(path):
            engine.require(baseline != WORKPLACE_INITIAL_TARGET, 'initial_workplace_journal_missing')
            return
        entry = path.lstat()
        engine.require(stat.S_ISREG(entry.st_mode) and entry.st_uid == os.geteuid() and entry.st_nlink == 1
                       and stat.S_IMODE(entry.st_mode) == 0o600 and entry.st_size < 65536,
                       'unsafe_initial_workplace_journal')
        state = json.loads(path.read_bytes())
        expected_step = 'active' if baseline == WORKPLACE_INITIAL_TARGET else 'rolled_back'
        engine.require(state.get('package') == WORKPLACE_INITIAL_MANIFEST and state.get('baseline') == REVIEWED_MESSENGER
                       and state.get('step') == expected_step, 'initial_workplace_transaction_unconfirmed')

    class Host(engine.Host):
        def inspect_source(self):
            live = self.source(self.app)
            if live == self.manifest['after']:
                return TARGET
            return next((base for base in engine.BASES if live == self.manifest['before'][base]), None)

    class Transaction(engine.Transaction):
        def select_baseline(self):
            global BEFORE
            state = self.read()
            base = state['baseline'] if state and state['step'] != 'rolled_back' else self.host.inspect_source()
            engine.require(base in WORKPLACE_BASE_VERSIONS, 'application_source_drift')
            check_initial_journal(base)
            BEFORE = engine.BEFORE = WORKPLACE_BASE_VERSIONS[base]

        def check(self):
            self.select_baseline()
            result = super().check()
            result['baseline_version'] = BEFORE
            return result

        def recover(self):
            self.select_baseline()
            result = super().recover()
            result['baseline_version'] = BEFORE
            return result

        def complete(self, state):
            result = super().complete(state)
            result['baseline_version'] = BEFORE
            return result

    engine.Host, engine.Transaction = Host, Transaction
    return engine
