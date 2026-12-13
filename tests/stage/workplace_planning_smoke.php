<?php
// This fixture runs on an isolated Moodle install with the manager workspace actors.
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';

use local_ustar\briefing\{meeting_options, meeting_recurrence, meetings, report_fields, service as briefing};
use local_ustar\task_workspace\{agenda, project_board, projects, service as tasks};

if (getenv('USTAR_DISPOSABLE_FIXTURE') !== 'manager-workspace' || $CFG->dbname !== 'ustar_workplace') {
    throw new RuntimeException('fixture guard');
}
function expect_planning(bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException($label);
    }
}
function reject_planning(callable $action, string $label): void {
    try {
        $action();
    } catch (moodle_exception $error) {
        return;
    }
    throw new RuntimeException($label);
}
function planning_actor(int $id): void {
    global $DB;
    \core\session\manager::set_user($DB->get_record('user', ['id' => $id], '*', MUST_EXIST));
}

$head = (int)$DB->get_field('user', 'id', ['username' => 'manager_ready'], MUST_EXIST);
$employee = (int)$DB->get_field('user', 'id', ['username' => 'retail_worker'], MUST_EXIST);
$outsider = (int)$DB->get_field('user', 'id', ['username' => 'opt_worker'], MUST_EXIST);
$admin = (int)get_admin()->id;
$zone = new DateTimeZone('Europe/Moscow');
$today = new DateTimeImmutable('today', $zone);
$startday = $today->modify('+2 days');
$date = $startday->format('Y-m-d');

if (($argv[1] ?? '') === 'baseline') {
    expect_planning((int)get_config('local_ustar', 'version') === 2026120100, 'baseline plugin version');
    planning_actor($head);
    tasks::create($head, $employee, ['title' => 'Legacy planning task', 'date' => $date, 'clock' => '13:00',
        'checklist' => "Original line one\nOriginal line two"]);
    echo "PLANNING_EXISTING_TASK_SEEDED=OK\n";
    exit;
}
expect_planning((int)get_config('local_ustar', 'version') === 2026121000, 'target plugin version');
planning_actor($head);
if (getenv('USTAR_STAGE_PREFIX') === 'stage_') {
    $oldid = (int)$DB->get_field('local_ustar_learning_tasks', 'id', ['title' => 'Legacy planning task'], MUST_EXIST);
    $oldmeta = tasks::meta($oldid);
    expect_planning($oldmeta->labelcolor === 'neutral' && $oldmeta->projectstage === 'auto'
        && str_contains($oldmeta->checklistjson, 'Original line two'), 'upgrade retained task checklist');
}
$project = projects::save($head, 0, 0, ['title' => 'Planning rollout', 'description' => '', 'status' => 'active',
    'startdate' => '', 'enddate' => '', 'labelcolor' => 'violet'], [$employee], []);
$other = projects::save($head, 0, 0, ['title' => 'Independent board', 'description' => '', 'status' => 'active',
    'startdate' => '', 'enddate' => ''], [$employee], []);
$task = tasks::create($head, $employee, ['title' => 'Nested planning task', 'date' => $date, 'clock' => '12:00',
    'projectid' => $project, 'checklistitems' => ['Parent', 'Child A', 'Child B', 'Next'],
    'checklistdepths' => [0, 1, 1, 0], 'labelcolor' => 'amber']);
$meta = tasks::meta($task);
$checklist = json_decode($meta->checklistjson, true, 32, JSON_THROW_ON_ERROR);
expect_planning(count($checklist) === 4 && $meta->labelcolor === 'amber', 'inline checklist saved');
expect_planning(array_column($checklist, 'number') === ['1', '1.1', '1.2', '2'], 'inline item numbering');
project_board::configure($head, $project, 1, 'project_stage_add', '', 'Проверка', 'teal');
$row = projects::get($project, $head);
$stages = project_board::stages($row);
$stage = array_key_last($stages);
expect_planning(count($stages) === 4 && $stages[$stage]['color'] === 'teal'
    && !isset(project_board::stages(projects::get($other, $head))[$stage]), 'project board isolation');
$before = tasks::detail($task, $head);
reject_planning(fn() => project_board::move($head, $other, 1, $task, $before['version'], 'todo'), 'cross-project movement');
project_board::move($head, $project, 2, $task, $before['version'], $stage);
$after = tasks::detail($task, $head);
expect_planning(tasks::meta($task)->projectstage === $stage && $before['status'] === $after['status'], 'stage has own lifecycle');
reject_planning(fn() => project_board::configure($head, $project, 1, 'project_stage_remove', $stage, '', 'neutral'), 'stale board write');
planning_actor($outsider);
reject_planning(fn() => projects::get($project, $outsider), 'outsider project read');
reject_planning(fn() => report_fields::history($outsider, briefing::report_week(), ['retail']), 'outsider report history');
planning_actor($head);
project_board::configure($head, $project, 2, 'project_stage_remove', $stage, '', 'neutral');
expect_planning(tasks::meta($task)->projectstage === 'todo', 'removed project column returned task safely');
project_board::configure($head, $project, 3, 'project_stage_add', '', 'К выпуску', 'green');
echo "PLANNING_PROJECT_CHECKLIST=OK\n";

planning_actor($admin);
meetings::save_room($admin, 0, 0, 'Planning fixture room', 10, true);
$room = (int)$DB->get_field('local_ustar_meeting_rooms', 'id', ['name' => 'Planning fixture room'], MUST_EXIST);
planning_actor($head);
$options = meeting_options::validate(['private' => true, 'color' => 'teal', 'reminder' => 15, 'rsvp' => true]);
[$begin, $finish] = meeting_options::interval($date . 'T14:00', $date . 'T15:00', $options);
$weekly = ['frequency' => 'week', 'every' => 1, 'ends' => 'count', 'count' => 3, 'days' => [(int)$startday->format('N')]];
$key = str_repeat('a', 24);
$slots = meetings::save_series($head, $key, 'Private planning fixture', 'Тест', $room, $begin, $finish, [$employee], $options, $weekly);
$seriesid = (int)$DB->get_field('local_ustar_meetings', 'seriesid', ['id' => $slots[0]], MUST_EXIST);
expect_planning(count($slots) === 3 && $seriesid > 0, 'weekly series count');
expect_planning(meetings::save_series($head, $key, 'Private planning fixture', 'Тест', $room, $begin, $finish,
    [$employee], $options, $weekly) === [$slots[0]], 'series retry does not create duplicates');
reject_planning(fn() => meetings::save_series($head, str_repeat('b', 24), 'Conflict', '', $room, $begin, $finish,
    [$employee], $options, $weekly), 'booking conflict');
expect_planning((int)$DB->count_records('local_ustar_meeting_series', ['ownerid' => $head]) === 1, 'failed series atomic');
expect_planning(count(meetings::upcoming($head, time(), 90, 0, 40, color: 'teal')) === 3
    && !meetings::upcoming($head, time(), 90, 0, 40, color: 'amber'), 'meeting color filter');
expect_planning((int)$DB->get_field('local_ustar_meetings', 'remindat', ['id' => $slots[0]], MUST_EXIST) === $begin - 900,
    'reminder timestamp');
$reminderBefore = $DB->count_records('local_ustar_notifications', ['eventtype' => 'meeting_reminder']);
meetings::maintain($begin - 60);
meetings::maintain($begin - 60);
expect_planning($DB->count_records('local_ustar_notifications', ['eventtype' => 'meeting_reminder']) === $reminderBefore + 1,
    'one reminder on cron retries');
meetings::stop_series($head, $seriesid, 1);
expect_planning((int)$DB->count_records('local_ustar_meetings', ['seriesid' => $seriesid, 'cancelled' => 1]) === 3, 'series stopped');
$monthRule = ['frequency' => 'month', 'every' => 1, 'anchor' => '2027-01-31'];
expect_planning(!meeting_recurrence::matches(new DateTimeImmutable('2027-02-28', $zone), $monthRule)
    && meeting_recurrence::matches(new DateTimeImmutable('2027-03-31', $zone), $monthRule), 'month recurrence skips absent day');
$allDay = meeting_options::validate(['allday' => true, 'zone' => 'Europe/Paris']);
[$sunrise, $midnight] = meeting_options::interval('2027-03-28', '', $allDay);
expect_planning($midnight - $sunrise === 23 * 3600, 'all-day spring DST');
echo "PLANNING_MEETING_SERIES=OK\n";

planning_actor($admin);
$week = briefing::report_week();
$template = briefing::template('retail');
$fields = ['kpi' => ['label' => 'Выработка', 'type' => 'number', 'required' => true],
    'notes' => ['label' => 'Итоги работы', 'type' => 'long', 'required' => false]];
$DB->set_field('local_ustar_brief_templates', 'schemajson', briefing::encode($fields), ['id' => $template->id]);
foreach (range(1, 7) as $offset) {
    $prior = (new DateTimeImmutable($week, $zone))->modify("-$offset weeks")->format('Y-m-d');
    $DB->insert_record('local_ustar_brief_reports', (object)['departmentid' => 'retail', 'weekkey' => $prior,
        'userid' => $head, 'revision' => 1, 'submittedat' => $offset === 1 ? 0 : briefing::week_start($prior),
        'timemodified' => time(), 'schemajson' => briefing::encode(['title' => 'История', 'fields' => $fields]),
        'answersjson' => briefing::encode(['kpi' => (string)(170 - 10 * $offset), 'notes' => 'Сдано'])]);
}
$kpi = $fields['kpi'] + ['display' => ['mode' => 'number', 'tones' => ['increase' => 'green', 'decrease' => 'red', 'equal' => 'amber']]];
$notes = $fields['notes'] + ['display' => ['mode' => 'keywords', 'words' => ['green' => 'готово', 'red' => 'сбой']]];
briefing::save_template($admin, 'retail', (int)$template->revision, 'Обзор склада', 1, true, [$kpi, $notes]);
$template = briefing::template('retail');
$firstFields = array_values(briefing::decode($template->schemajson));
$firstFields[0]['label'] = 'Выработка за неделю';
$firstFields[1]['display'] = $notes['display'];
briefing::save_template($admin, 'retail', (int)$template->revision, 'Обзор склада', 1, true, array_reverse($firstFields));
$template = briefing::template('retail');
$fields = briefing::decode($template->schemajson);
$keys = array_keys($fields);
$numeric = $fields[$keys[1]];
$prior = report_fields::previous($numeric, report_fields::history($admin, $week, ['retail'])['retail'], true);
expect_planning(count($prior) === 5 && end($prior)['value'] === '150'
    && $numeric['questionid'] === $firstFields[0]['questionid'], 'report history matches renamed question and excludes drafts');
expect_planning(report_fields::highlight($numeric, '150,0', '150')[0] === 'amber'
    && report_fields::highlight($numeric, '155', '150')[0] === 'green'
    && report_fields::highlight($fields[$keys[0]], 'Был СБОЙ, исправление готово', null)[0] === 'red', 'report comparison rules');
planning_actor($head);
briefing::save_report($head, 'retail', $week, 0, (int)$template->revision,
    [$keys[0] => "Был сбой\n" . str_repeat("Детали проверки\n", 30), $keys[1] => '155'], true);
$workday = agenda::workday(new DateTimeImmutable('2027-01-01', $zone), ['timezone' => 'Europe/Moscow',
    'weekdays' => [1, 2, 3, 4, 5], 'excludedates' => ['2027-01-01']]);
expect_planning($workday->format('Y-m-d') === '2027-01-04', 'workday calculation');
echo 'PLANNING_REPORT_HISTORY=OK week=' . $week . ' project=' . $project . "\n";
