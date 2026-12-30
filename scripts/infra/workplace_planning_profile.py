"""Install planning over Messenger 0100, with optional briefing cards applied."""

PLANNING_PREVIOUS_TARGET = TARGET
PLANNING_PREVIOUS_STATE = STATE
PLANNING_PREVIOUS_MANIFEST = '@PREVIOUS_MANIFEST@'
PLANNING_BRIEFING_TARGET = '@BRIEFING_TARGET@'
PLANNING_BRIEFING_DELTA = json.loads(r'''@BRIEFING_DELTA@''')
TARGET = '@PLANNING_TARGET@'
BEFORE, AFTER = 2026120100, 2026120300
STATE = Path('/var/lib/ustar-workplace-planning-20261203')
PLANNING_SCHEMA_CHECK = r'''
define("CLI_SCRIPT", true);
require "/var/www/html/config.php";
$dbman = $DB->get_manager();
$checks = [$dbman->table_exists(new xmldb_table("local_ustar_meeting_series"))];
foreach (["local_ustar_task_meta" => ["labelcolor", "projectstage"],
          "local_ustar_projects" => ["labelcolor", "boardjson"],
          "local_ustar_meetings" => ["labelcolor", "optionsjson", "showsbusy", "seriesid", "remindat"]] as $name => $fields) {
    foreach ($fields as $field) {
        $checks[] = $dbman->field_exists(new xmldb_table($name), new xmldb_field($field));
    }
}
echo json_encode($checks, JSON_THROW_ON_ERROR);
'''


def load_package(folder, core, engine, worker):
    manifest, package = load_workplace_package(folder, core, engine, worker)
    before = manifest['before'][BASELINE]
    engine.require(engine.digest_index(PLANNING_BRIEFING_DELTA)
                   and set(PLANNING_BRIEFING_DELTA) <= before.keys(), 'invalid_briefing_overlay_delta')
    manifest['before'][PLANNING_PREVIOUS_TARGET] = before
    manifest['before'][PLANNING_BRIEFING_TARGET] = before | PLANNING_BRIEFING_DELTA
    return manifest, package


def configure(engine, schema_check):
    engine = configure_messenger_polish(engine, schema_check)
    engine.BASES = (PLANNING_PREVIOUS_TARGET, PLANNING_BRIEFING_TARGET)

    def verify_predecessor():
        path = PLANNING_PREVIOUS_STATE / 'state.json'
        engine.require(os.path.lexists(path), 'messenger_0100_journal_required')
        directory, entry = PLANNING_PREVIOUS_STATE.lstat(), path.lstat()
        engine.require(stat.S_ISDIR(directory.st_mode) and directory.st_uid == os.geteuid()
                       and stat.S_IMODE(directory.st_mode) == 0o700 and stat.S_ISREG(entry.st_mode)
                       and entry.st_uid == os.geteuid() and entry.st_nlink == 1
                       and stat.S_IMODE(entry.st_mode) == 0o600 and entry.st_size < 65536, 'unsafe_messenger_0100_journal')
        state = json.loads(path.read_bytes())
        engine.require(state.get('package') == PLANNING_PREVIOUS_MANIFEST and state.get('step') == 'active'
                       and state.get('baseline') == QUALIFIED_TARGET, 'messenger_0100_not_active')

    class Host(engine.Host):
        def verify(self, *, worker, active, interrupted=False):
            status = super().verify(worker=worker, active=active, interrupted=interrupted)
            checks = json.loads(self.php(['-r', PLANNING_SCHEMA_CHECK], 'planning_schema_check_failed'))
            engine.require(status['local_ustar'] != AFTER or all(checks), 'planning_schema_incomplete')
            engine.require(interrupted or status['local_ustar'] != BEFORE or not any(checks), 'planning_schema_already_changed')
            return status

    class Transaction(engine.Transaction):
        def check(self):
            verify_predecessor()
            return super().check()

        def recover(self):
            verify_predecessor()
            return super().recover()

    engine.Host, engine.Transaction = Host, Transaction
    return engine
