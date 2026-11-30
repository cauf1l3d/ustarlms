"""Workplace migration profile for the frozen operator assembled by the builder."""

REVIEWED_MESSENGER = TARGET
REVIEWED_MESSENGER_BASE = MESSENGER
REVIEWED_MESSENGER_STATE = STATE
TARGET = '@APPLICATION@'
BEFORE, AFTER = 2026112901, 2026113000
STATE = Path('/var/lib/ustar-workplace-refactor-20261130')
WORKPLACE_SCHEMA_CHECK = r'''
define("CLI_SCRIPT", true);
require "/var/www/html/config.php";
$dbman = $DB->get_manager();
$checks = [];
foreach (["local_ustar_projects", "local_ustar_project_members", "local_ustar_task_people"] as $name) {
    $checks[] = $dbman->table_exists(new xmldb_table($name));
}
foreach (["local_ustar_learning_tasks" => ["archivedat"], "local_ustar_task_meta" => ["projectid", "important", "checklistjson"],
          "local_ustar_task_series" => ["workspacejson"]] as $name => $fields) {
    foreach ($fields as $field) {
        $checks[] = $dbman->field_exists(new xmldb_table($name), new xmldb_field($field));
    }
}
echo json_encode($checks, JSON_THROW_ON_ERROR);
'''


def load_package(folder, core, engine, worker):
    manifest, package = load_workplace_package(folder, core, engine, worker)
    manifest['before'][REVIEWED_MESSENGER] = manifest['before'][BASELINE]
    return manifest, package


def configure(engine, schema_check):
    engine = configure_workplace(engine, schema_check)
    engine.BASES = (REVIEWED_MESSENGER,)

    def require_previous():
        path = REVIEWED_MESSENGER_STATE / 'state.json'
        folder = REVIEWED_MESSENGER_STATE.lstat()
        entry = path.lstat()
        engine.require(stat.S_ISDIR(folder.st_mode) and folder.st_uid == 0 and stat.S_IMODE(folder.st_mode) == 0o700
                       and stat.S_ISREG(entry.st_mode) and entry.st_uid == 0 and entry.st_nlink == 1
                       and stat.S_IMODE(entry.st_mode) == 0o600 and entry.st_size < 65536, 'unsafe_messenger_review_state')
        state = json.loads(path.read_bytes())
        engine.require(state.get('package') == '@PREDECESSOR_MANIFEST@'
                       and state.get('baseline') == REVIEWED_MESSENGER_BASE and state.get('step') == 'active',
                       'messenger_review_not_confirmed')

    class Host(engine.Host):
        def source(self, root):
            if root != self.app:
                return super().source(root)
            engine.require(root.is_dir() and root.resolve() == root, 'unsafe_workplace_source')
            live = {}
            for name in self.manifest['after']:
                path = self.core.safe_path(root, name)
                if os.path.lexists(path):
                    info = path.lstat()
                    engine.require(stat.S_ISREG(info.st_mode) and info.st_nlink == 1
                                   and info.st_mode & 0o044 == 0o044, 'unsafe_workplace_file')
                    live[name] = self.core.digest(path)
            return live

        def inspect_source(self):
            # The Messenger hotfixes are outside the Workplace delta. Deploy only known Workplace file hashes.
            live = self.source(self.app)
            if live == self.manifest['after']:
                return TARGET
            if live == self.manifest['before'][REVIEWED_MESSENGER]:
                return REVIEWED_MESSENGER
            return None

        def verify(self, *, worker, active, interrupted=False):
            status = super().verify(worker=worker, active=active, interrupted=interrupted)
            profiles = json.loads(self.php(['-r', PROFILE_SCHEMA_CHECK], 'position_profile_schema_check_failed'))
            chat = json.loads(self.php(['-r', CHAT_SCHEMA_CHECK], 'messenger_schema_check_failed'))
            engine.require(profiles == ['present', 'present'] and chat == 'present', 'messenger_schema_missing')
            checks = json.loads(self.php(['-r', WORKPLACE_SCHEMA_CHECK], 'workplace_schema_check_failed'))
            engine.require(status['local_ustar'] != AFTER or all(checks), 'workplace_schema_incomplete')
            engine.require(interrupted or status['local_ustar'] != BEFORE or not any(checks), 'unexpected_workplace_schema')
            return status

    class Transaction(engine.Transaction):
        def check(self):
            require_previous()
            return super().check()

        def recover(self):
            require_previous()
            return super().recover()

    engine.Host, engine.Transaction = Host, Transaction
    return engine
