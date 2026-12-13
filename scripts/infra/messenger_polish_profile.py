"""Messenger presentation update over the active Workplace calendar release."""

CALENDAR_TARGET = TARGET
CALENDAR_STATE = STATE
CALENDAR_MANIFEST = '@PREDECESSOR_MANIFEST@'
CALENDAR_BASELINES = tuple(WORKPLACE_BASE_VERSIONS)
TARGET = '@MESSENGER_TARGET@'
BEFORE, AFTER = 2026113001, 2026113002
STATE = Path('/var/lib/ustar-messenger-polish-20261130')
MESSENGER_BASES = @MESSENGER_BASES@


def load_package(folder, core, engine, worker):
    manifest, package = load_workplace_package(folder, core, engine, worker)
    manifest['before'][CALENDAR_TARGET] = manifest['before'][BASELINE]
    for label, index in MESSENGER_BASES.items():
        engine.require(engine.digest_index(index) and set(index) == set(manifest['before'][BASELINE]),
                       'invalid_messenger_baseline_index')
        manifest['before'][label] = index
    return manifest, package


def configure(engine, schema_check):
    engine = configure_workplace(engine, schema_check)
    engine.BASES = (CALENDAR_TARGET, *MESSENGER_BASES)

    def require_calendar():
        path = CALENDAR_STATE / 'state.json'
        folder = CALENDAR_STATE.lstat()
        entry = path.lstat()
        engine.require(stat.S_ISDIR(folder.st_mode) and folder.st_uid == os.geteuid()
                       and stat.S_IMODE(folder.st_mode) == 0o700 and stat.S_ISREG(entry.st_mode)
                       and entry.st_uid == os.geteuid() and entry.st_nlink == 1
                       and stat.S_IMODE(entry.st_mode) == 0o600 and entry.st_size < 65536, 'unsafe_calendar_journal')
        state = json.loads(path.read_bytes())
        engine.require(state.get('package') == CALENDAR_MANIFEST and state.get('step') == 'active'
                       and state.get('baseline') in CALENDAR_BASELINES, 'calendar_update_unconfirmed')

    class Host(engine.Host):
        def source(self, root):
            if root != self.app:
                return super().source(root)
            engine.require(root.is_dir() and root.resolve() == root, 'unsafe_messenger_source')
            result = {}
            for name in self.manifest['after']:
                path = self.core.safe_path(root, name)
                if os.path.lexists(path):
                    info = path.lstat()
                    engine.require(stat.S_ISREG(info.st_mode) and info.st_nlink == 1
                                   and info.st_mode & 0o044 == 0o044, 'unsafe_messenger_file')
                    result[name] = self.core.digest(path)
            return result

        def inspect_source(self):
            live = self.source(self.app)
            if live == self.manifest['after']:
                return TARGET
            return next((base for base in engine.BASES if live == self.manifest['before'][base]), None)

        def verify(self, *, worker, active, interrupted=False):
            status = super().verify(worker=worker, active=active, interrupted=interrupted)
            schema = json.loads(self.php(['-r', WORKPLACE_SCHEMA_CHECK], 'workplace_schema_check_failed'))
            engine.require(all(schema), 'workplace_schema_incomplete')
            engine.require(json.loads(self.php(['-r', CHAT_SCHEMA_CHECK], 'messenger_schema_check_failed')) == 'present',
                           'messenger_schema_missing')
            return status

    class Transaction(engine.Transaction):
        def check(self):
            require_calendar()
            return super().check()

        def recover(self):
            require_calendar()
            return super().recover()

    engine.Host, engine.Transaction = Host, Transaction
    return engine
