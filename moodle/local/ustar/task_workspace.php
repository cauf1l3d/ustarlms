<?php
// Included only by the authenticated tasks.php entrypoint.
defined('MOODLE_INTERNAL') || die();
use local_ustar\task_workspace\{service, policy, calendar, page, personal_plan, recipients, projects, project_board, inline_checklist};
use local_ustar\{communication, learning_tasks, task_files, workplace_color};
use local_ustar\briefing\commands;

$actorid = (int)$USER->id;
$view = optional_param('view', 'overview', PARAM_ALPHA);
if (!in_array($view, ['overview', 'kanban', 'plan', 'calendar', 'briefing', 'meetings', 'projects', 'archive', 'checklists', 'control', 'analytics', 'rules'], true)) { $view = 'overview'; }
$scope = optional_param('scope', $view === 'overview' ? 'accessible' : (service::can_manage($actorid) ? 'team' : 'mine'), PARAM_ALPHA);
if (!in_array($scope, ['mine', 'team', 'outgoing', 'accessible'], true)) { $scope = 'mine'; }
if ($scope === 'accessible' && $view !== 'overview') { $scope = 'mine'; }
if (in_array($view, ['plan', 'projects'], true)) { $scope = 'mine'; }
if ($scope !== 'mine' && !service::can_manage($actorid)
        && in_array($view, ['meetings', 'briefing'], true)) {
    $scope = 'mine';
}
service::scope_sql($actorid, $scope);
$state = ['view' => $view, 'scope' => $scope, 'page' => max(0, min(10000, optional_param('pageno', 0, PARAM_INT))),
    'filter' => optional_param('filter', 'all', PARAM_ALPHA), 'q' => optional_param('q', '', PARAM_TEXT),
    'month' => optional_param('month', '', PARAM_RAW_TRIMMED),
    'taskid' => optional_param('taskid', 0, PARAM_INT), 'form' => optional_param('form', '', PARAM_ALPHA),
    'targetmode' => optional_param('targetmode', 'person', PARAM_ALPHA),
    'departmentid' => optional_param('departmentid', '', PARAM_ALPHANUMEXT),
    'positionid' => optional_param('positionid', '', PARAM_ALPHANUMEXT),
    'lookup' => optional_param('lookup', '', PARAM_TEXT), 'assigneeid' => optional_param('assigneeid', 0, PARAM_INT),
    'templateid' => optional_param('templateid', 0, PARAM_INT), 'parentid' => optional_param('parentid', 0, PARAM_INT)];
$state += [
    'briefweek' => optional_param('briefweek', '', PARAM_RAW_TRIMMED),
    'briefsection' => optional_param('briefsection', '', PARAM_ALPHA),
    'briefdept' => optional_param('briefdept', '', PARAM_ALPHANUMEXT),
    'briefreport' => optional_param('briefreport', 0, PARAM_INT),
    'meetingsection' => optional_param('meetingsection', '', PARAM_ALPHA),
    'meetingdate' => optional_param('meetingdate', '', PARAM_RAW_TRIMMED),
    'meetingpage' => max(0, min(10000, optional_param('meetingpage', 0, PARAM_INT))),
    'meetingid' => optional_param('meetingid', 0, PARAM_INT),
    'slotstart' => optional_param('slotstart', 0, PARAM_INT),
    'slotend' => optional_param('slotend', 0, PARAM_INT),
    'slotroom' => optional_param('slotroom', 0, PARAM_INT),
    'period' => optional_param('period', $view === 'overview' ? 'all' : 'week', PARAM_ALPHA),
    'calview' => optional_param('calview', page::harmony() && !optional_param('month','',PARAM_RAW_TRIMMED) ? 'week' : 'month', PARAM_ALPHA),
    'labelcolor' => workplace_color::filter(optional_param('labelcolor', '', PARAM_ALPHA)),
    'colorsort' => (int)optional_param('colorsort', false, PARAM_BOOL),
    'layout' => optional_param('layout', 'list', PARAM_ALPHA),
    'focusdate' => optional_param('focusdate', '', PARAM_RAW_TRIMMED),
    'roomcalendar' => optional_param('roomcalendar', true, PARAM_BOOL),
    'projectid' => max(0, optional_param('projectid', 0, PARAM_INT)),
    'projectstatus' => optional_param('projectstatus', '', PARAM_ALPHA),
    'newdue' => optional_param('newdue', '', PARAM_RAW_TRIMMED),
    'dueclockpreset' => optional_param('dueclockpreset', '', PARAM_RAW_TRIMMED),
    'calfilter' => optional_param('calfilter', 'all', PARAM_ALPHA),
    'boardstatus' => optional_param('boardstatus', '', PARAM_ALPHANUMEXT),
    'taskref' => optional_param('taskref', 0, PARAM_INT),
    'checkitem' => optional_param('checkitem', '', PARAM_ALPHANUMEXT),
    'tasklinkq' => optional_param('tasklinkq', '', PARAM_TEXT),
];
$smartview = $view === 'overview' || $view === 'plan' || ($view === 'kanban' && !$state['projectid']);
if ($smartview) {
    try {
        if (isset($_GET['sf_preset'])) {
            if (!is_string($_GET['sf_preset'])) { throw new \local_ustar\task_workspace\input_error('Сохранённый фильтр недоступен.'); }
            $zone = service::policy_for($actorid)['timezone'];
            $preset = \local_ustar\task_workspace\task_filter_presets::find(
                \local_ustar\task_workspace\task_filter_presets::owned($actorid,$zone), $_GET['sf_preset']);
            $state['smartquery'] = \local_ustar\task_workspace\task_filter_query::normalize($preset['query'], $zone);
            $state['filter'] = $preset['quick'];
        } else {
        $state['smartquery'] = \local_ustar\task_workspace\task_filter_query::read($_GET,
            service::policy_for($actorid)['timezone'], $state['q']);
        }
        if (!isset($_GET['sf']) && !isset($_GET['sf_apply']) && !isset($_GET['sf_preset'])) {
            if ($view !== 'overview') { $state['smartquery']['sort'] = 'due'; }
            if ($state['colorsort']) { $state['smartquery']['sort'] = 'color'; }
            if ($state['labelcolor'] !== '') { $state['smartquery']['color'] = [$state['labelcolor']]; }
        }
        // Legacy single colour is represented by the visible typed field; do not retain hidden conditions.
        $state['labelcolor'] = '';
        $state['colorsort'] = 0;
    } catch (\invalid_parameter_exception $error) {
        $state['smartqueryerror'] = ($error instanceof \local_ustar\task_workspace\input_error ? $error->user_message() : 'Некорректный фильтр.');
    }
}
// Same authenticated tasks.php entrypoint, same actor/scope validation above.
if (optional_param('sf_fragment', false, PARAM_BOOL)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET' || $view !== 'overview' || $state['form'] !== '') {
        http_response_code(400); exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    $PAGE->set_context($context);
    $PAGE->set_url(new moodle_url('/local/ustar/tasks.php', ['view'=>'overview']));
    if (!empty($state['smartqueryerror'])) {
        http_response_code(400);
        echo json_encode(['ok'=>false,'error'=>$state['smartqueryerror']], JSON_UNESCAPED_UNICODE); exit;
    }
    // Read-only fragment: avoid serializing rapid GET filters on the session write lock.
    sesskey();
    \core\session\manager::write_close();
    echo json_encode(page::overview_fragment($actorid,$state), JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    exit;
}
if ($view === 'briefing' && optional_param('briefexport', 0, PARAM_BOOL)) {
    \local_ustar\briefing\service::download($actorid, $state['briefweek']);
}
$notice = '';
$returnparams = ['view' => $view, 'scope' => $scope, 'filter' => $state['filter'], 'q' => $state['q'], 'pageno' => $state['page']];
if ($smartview && isset($state['smartquery'])) {
    $returnparams['sf'] = \local_ustar\task_workspace\task_filter_query::encode($state['smartquery']);
}
foreach (['period', 'layout', 'focusdate', 'month', 'projectid', 'projectstatus', 'roomcalendar', 'calview', 'labelcolor', 'colorsort'] as $key) {
    if (!empty($state[$key]) || $key === 'roomcalendar') {
        $returnparams[$key] = $key === 'roomcalendar' ? (int)$state[$key] : $state[$key];
    }
}
if (in_array($view, ['kanban', 'plan', 'projects'], true)) {
    $returnparams['boardstatus'] = $state['boardstatus'];
}
$presetcommand = $_SERVER['REQUEST_METHOD'] === 'POST' && $smartview
    && in_array(optional_param('action','',PARAM_ALPHANUMEXT), ['sf_save','sf_rename','sf_delete'], true);
if ($presetcommand) {
    require_sesskey();
    service::actor($actorid);
    $action = required_param('action', PARAM_ALPHANUMEXT);
    $ajax = optional_param('sf_preset_ajax', false, PARAM_BOOL);
    try {
        $zone = service::policy_for($actorid)['timezone'];
        $query = $action === 'sf_save'
            ? \local_ustar\task_workspace\task_filter_query::read(['sf'=>required_param('preset_query',PARAM_RAW)],$zone)
            : \local_ustar\task_workspace\task_filter_query::normalize([],$zone);
        \local_ustar\task_workspace\task_filter_presets::mutate($actorid,$action,
            optional_param('presetid','',PARAM_RAW_TRIMMED), required_param('presetrevision',PARAM_INT),
            optional_param('presetname','',PARAM_TEXT), optional_param('presetquick','all',PARAM_ALPHA),$query,$zone);
        if ($ajax) {
            header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: private, no-store');
            echo json_encode(['ok'=>true]); exit;
        }
        redirect(new moodle_url('/local/ustar/tasks.php',$returnparams + ['saved'=>1]));
    } catch (\invalid_parameter_exception $error) {
        if ($ajax) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: private, no-store');
            echo json_encode(['ok'=>false,'error'=>($error instanceof \local_ustar\task_workspace\input_error ? $error->user_message() : 'Не удалось сохранить фильтр.')],JSON_UNESCAPED_UNICODE);
            exit;
        }
        $notice=($error instanceof \local_ustar\task_workspace\input_error ? $error->user_message() : 'Не удалось сохранить фильтр.');
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$presetcommand) {
    require_sesskey();
    service::actor($actorid);
    $progressrequest = false;
    try {
        $action = required_param('action', PARAM_ALPHANUMEXT);
        if ($action === 'meeting_move' && $view === 'calendar') {
            $at = calendar::timestamp(required_param('targetdate', PARAM_RAW_TRIMMED),
                required_param('targetclock', PARAM_RAW_TRIMMED), service::policy_for($actorid)['timezone']);
            \local_ustar\briefing\meetings::move($actorid, $state['meetingid'], required_param('briefrevision', PARAM_INT), $at);
            $returnparams['focusdate'] = required_param('targetdate', PARAM_RAW_TRIMMED);
            $returnparams['calfilter'] = $state['calfilter'];
            redirect(new moodle_url('/local/ustar/tasks.php', $returnparams + ['saved'=>1]));
        }
        $progressrequest = $action === 'checklist_progress' && optional_param('fragment', false, PARAM_BOOL);
        if ($progressrequest) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            \core\session\manager::write_close();
        }
        if (in_array($action, ['create', 'checklist_add'], true)) {
            $labels = array_values(optional_param_array('inline_item', [], PARAM_TEXT));
            $depths = array_values(optional_param_array('inline_depth', [], PARAM_INT));
            $assignees = array_values(optional_param_array('inline_assignee', [], PARAM_INT));
            $observers = array_values(optional_param_array('inline_observer', [], PARAM_INT));
            $dues = array_values(optional_param_array('inline_due', [], PARAM_RAW_TRIMMED));
            $counts = array_values(optional_param_array('inline_file_count', [], PARAM_INT));
            if (count($labels) > inline_checklist::MAX_ITEMS
                    || ($assignees || $observers || $dues || $counts)
                        && count(array_unique([count($labels), count($assignees), count($observers), count($dues), count($counts)])) !== 1) {
                throw new \local_ustar\task_workspace\input_error('Не удалось получить все поля чек-листа. Проверьте пункты и вложения.');
            }
            $checklistinput = ['checklistitems' => $labels, 'checklistdepths' => $depths];
            $checklistuploads = [];
            foreach ($labels as $index => $label) {
                if ($assignees) {
                    $checklistinput['checklistdetails'][] = ['assigneeid' => $assignees[$index], 'observerid' => $observers[$index],
                        'due' => $dues[$index]];
                }
                $files = task_files::uploaded('inline_files_' . $index);
                if ($counts && count($files) !== $counts[$index]) {
                    throw new \local_ustar\task_workspace\input_error('Не все вложения пункта загрузились. Проверьте размер и количество файлов.');
                }
                if ($files) {
                    $checklistuploads[$index] = $files;
                }
            }
        }
        if ($action === 'assignment_topics') {
            $user = required_param('assigneeid', PARAM_INT);
            $topics = [];
            if (learning_tasks::can_assign($actorid, $user)) {
                try {
                    foreach (\local_ustar\forced_retraining::topics_for_user($actorid, $user) as $topic) {
                        $topics[(int)$topic['policyid']] = strip_tags($topic['label']);
                    }
                } catch (\required_capability_exception | \invalid_parameter_exception $error) {
                    // Task assignment and repeat-learning permissions are independent.
                }
            }
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store');
            echo service::json(['topics' => (object)$topics]);
            exit;
        }
        if ($view === 'projects' && $action === 'project_save') {
            if (!optional_param('projectcomplete', false, PARAM_BOOL)) {
                $incompleteproject = true;
                throw new invalid_parameter_exception('Incomplete project form');
            }
            $projectid = projects::save($actorid, $state['projectid'], required_param('projectrevision', PARAM_INT), [
                'title' => required_param('projecttitle', PARAM_TEXT),
                'description' => optional_param('projectdescription', '', PARAM_TEXT),
                'status' => required_param('projectstate', PARAM_ALPHA),
                'labelcolor' => optional_param('projectcolor', 'neutral', PARAM_ALPHA),
                'startdate' => optional_param('projectstart', '', PARAM_RAW_TRIMMED),
                'enddate' => optional_param('projectend', '', PARAM_RAW_TRIMMED),
            ], optional_param_array('projectmembers', [], PARAM_INT), optional_param_array('projectmoderators', [], PARAM_INT));
            redirect(new moodle_url('/local/ustar/tasks.php', ['view' => 'projects', 'projectid' => $projectid, 'layout' => $state['layout'], 'saved' => 1]));
        }
        if (in_array($action, ['archive', 'restore'], true)) {
            service::archive(required_param('taskid', PARAM_INT), $actorid, required_param('version', PARAM_INT), $action === 'archive');
            redirect(new moodle_url('/local/ustar/tasks.php', $returnparams + ['saved' => 1]));
        }
        if (($view === 'briefing' && str_starts_with($action, 'brief_'))
                || ($view === 'meetings' && str_starts_with($action, 'meeting_'))) {
            $result = commands::run($action, $actorid, $state);
            if ($action === 'meeting_rsvp') {
                $surface = optional_param('meetingsurface', '', PARAM_ALPHA);
                $message = optional_param('rsvp', '', PARAM_ALPHA) === 'accepted'
                    ? 'Вы приняли приглашение.' : 'Вы отклонили приглашение.';
                if ($surface === 'home') {
                    redirect(new moodle_url('/local/ustar/home.php', [], 'home-meetings'), $message);
                }
                if ($surface === 'list') {
                    unset($result['meetingid'], $result['saved']);
                    $result['meetingpage'] = $state['meetingpage'];
                    redirect(new moodle_url('/local/ustar/tasks.php', $result), $message);
                }
            }
            redirect(new moodle_url('/local/ustar/tasks.php', $result));
        } else if ($view === 'plan' && str_starts_with($action, 'plan_')) {
            personal_plan::update($actorid, required_param('revision', PARAM_INT), $action,
                optional_param('column', '', PARAM_ALPHANUMEXT), optional_param('movetaskid', 0, PARAM_INT),
                optional_param('columntitle', '', PARAM_TEXT), optional_param('columncolor', 'neutral', PARAM_ALPHA));
            redirect(new moodle_url('/local/ustar/tasks.php', $returnparams));
        } else if ($action === 'create') {
            $p = service::policy_for($actorid);
            $p['timezone'] = required_param('timezone', PARAM_RAW_TRIMMED);
            if (optional_param('repeat', 0, PARAM_BOOL)) {
                $p['weekdays'] = optional_param_array('weekdays', [], PARAM_INT);
                $p['excludedates'] = array_values(array_filter(array_map('trim', preg_split('/\R/u',
                    optional_param('excludedates', '', PARAM_RAW)) ?: [])));
            }
            $input = [
                'projectid' => optional_param('taskproject', $state['projectid'], PARAM_INT),
                'allowdue' => optional_param('allowdue', false, PARAM_BOOL),
                'important' => optional_param('important', false, PARAM_BOOL),
                'checklist' => optional_param('inlinechecklist', '', PARAM_RAW_TRIMMED),
                'labelcolor' => optional_param('taskcolor', 'neutral', PARAM_ALPHA),
                'coworkerids' => optional_param_array('coworkers', [], PARAM_INT),
                'observerids' => optional_param_array('observers', [], PARAM_INT),
                'kind' => required_param('kind', PARAM_ALPHA), 'title' => required_param('title', PARAM_TEXT),
                'description' => optional_param('description', '', PARAM_TEXT),
                'date' => required_param('duedate', PARAM_RAW_TRIMMED), 'clock' => required_param('dueclock', PARAM_RAW_TRIMMED),
                'templateid' => optional_param('templateid', 0, PARAM_INT), 'policyid' => optional_param('policyid', 0, PARAM_INT),
                'parentid' => optional_param('parentid', 0, PARAM_INT), 'kpiweight' => 0,
                'requirephoto' => optional_param('requirephoto', 0, PARAM_BOOL), 'policy' => $p,
                'briefreport' => $state['briefreport'], 'briefkey' => optional_param('briefkey', '', PARAM_ALPHANUM),
                'repeat' => optional_param('repeat', 0, PARAM_BOOL), 'enddate' => optional_param('enddate', '', PARAM_RAW_TRIMMED),
            ] + $checklistinput;
            $uploads = task_files::uploaded();
            $quick = optional_param('quickperson', '', PARAM_RAW_TRIMMED);
            if ($quick !== '') {
                if (!preg_match('/\A([1-9][0-9]*):([a-f0-9]{64})\z/', $quick, $match)) { service::deny(); }
                $state['assigneeid'] = (int)$match[1];
            }
            $result = service::create_target($actorid, [
                'mode' => $state['targetmode'], 'department' => $state['departmentid'], 'position' => $state['positionid'],
                'user' => $state['assigneeid'], 'token' => $quick !== '' ? $match[2] : required_param('assignmenttoken', PARAM_ALPHANUM),
                'request' => required_param('assignmentrequest', PARAM_ALPHANUM),
            ], $input, $uploads, $checklistuploads);
            if ($result['count'] > 1) {
                $SESSION->ustar_task_assignment_count = $result['count'];
                redirect(new moodle_url('/local/ustar/tasks.php', ['scope' => 'outgoing', 'period' => 'all']));
            }
            redirect(new moodle_url('/local/ustar/tasks.php', $returnparams + ['taskid' => $result['first'], 'saved' => 1, 'briefweek' => $state['briefweek']], 'uw-detail'));
        } else if ($view === 'kanban' && $action === 'kanban_move') {
            $taskid = required_param('movetaskid', PARAM_INT);
            $task = service::detail($taskid, $actorid);
            $target = required_param('target', PARAM_ALPHANUMEXT);
            $move = service::kanban_moves($task, $actorid)[$target] ?? '';
            if (in_array($move, ['report', 'return'], true)) {
                $url = new moodle_url('/local/ustar/tasks.php', $returnparams + ['taskid' => $taskid]);
                $url->set_anchor('uw-detail');
                redirect($url);
            }
            if (!in_array($move, ['start', 'approve'], true)) {
                throw new moodle_exception('kanbantransitionunavailable', 'local_ustar');
            }
            learning_tasks::transition($taskid, $actorid, $move, required_param('version', PARAM_INT));
            redirect(new moodle_url('/local/ustar/tasks.php', $returnparams + ['saved' => 1]));
        } else if ($view === 'projects' && str_starts_with($action, 'project_stage_')) {
            $projectid = required_param('projectid', PARAM_INT);
            $stage = optional_param('projectstage', '', PARAM_ALPHANUMEXT);
            $revision = required_param('projectrevision', PARAM_INT);
            if ($action === 'project_stage_move') {
                project_board::move($actorid, $projectid, $revision, required_param('movetaskid', PARAM_INT),
                    required_param('version', PARAM_INT), $stage);
            } else {
                project_board::configure($actorid, $projectid, $revision, $action, $stage,
                    optional_param('stagetitle', '', PARAM_TEXT), optional_param('stagecolor', 'neutral', PARAM_ALPHA));
            }
            redirect(new moodle_url('/local/ustar/tasks.php', $returnparams + ['saved' => 1], 'uw-project-board'));
        } else if ($action === 'task_color') {
            service::set_color(required_param('taskid', PARAM_INT), $actorid, required_param('version', PARAM_INT),
                required_param('taskcolor', PARAM_ALPHA));
        } else if ($action === 'task_project') {
            service::set_project(required_param('taskid', PARAM_INT), $actorid, required_param('version', PARAM_INT),
                max(0, required_param('taskproject', PARAM_INT)));
        } else if ($action === 'checklist_add') {
            service::add_checklist(required_param('taskid', PARAM_INT), $actorid, required_param('version', PARAM_INT),
                $checklistinput, $checklistuploads);
        } else if ($action === 'checklist_item') {
            $state['checkitem'] = required_param('itemkey', PARAM_ALPHANUMEXT);
            service::edit_checklist_item(required_param('taskid', PARAM_INT), $actorid, required_param('version', PARAM_INT),
                $state['checkitem'], ['assigneeid' => optional_param('itemassignee', 0, PARAM_INT),
                    'observerid' => optional_param('itemobserver', 0, PARAM_INT),
                    'due' => optional_param('itemdue', '', PARAM_RAW_TRIMMED)], task_files::uploaded('itemattachments'),
                optional_param_array('itemremove', [], PARAM_INT));
        } else if ($action === 'checklist_item_photo') {
            $state['checkitem'] = required_param('itemkey', PARAM_ALPHANUMEXT);
            service::save_item_photos(required_param('taskid', PARAM_INT), $actorid, required_param('version', PARAM_INT),
                $state['checkitem'], task_files::uploaded('itemproof'), optional_param_array('itemproofremove', [], PARAM_INT));
        } else if ($action === 'checklist_progress') {
            $state['checkitem'] = required_param('itemkey', PARAM_ALPHANUMEXT);
            $progress = service::set_checklist_progress(required_param('taskid', PARAM_INT), $actorid, required_param('version', PARAM_INT),
                $state['checkitem'], required_param('checked', PARAM_BOOL));
            if ($progressrequest) {
                echo service::json(['ok' => true] + $progress);
                exit;
            }
        } else if ($action === 'report') {
            $answers = [];
            foreach (service::fields(service::meta(required_param('taskid', PARAM_INT))) as $field) {
                $answers[$field['key']] = optional_param('answer_' . $field['key'], '', PARAM_RAW);
            }
            service::report(required_param('taskid', PARAM_INT), $actorid, required_param('version', PARAM_INT),
                $answers, optional_param('comment', '', PARAM_TEXT), required_param('final', PARAM_BOOL), task_files::uploaded(),
                optional_param_array('excludephoto', [], PARAM_INT));
        } else if ($action === 'transition') {
            learning_tasks::transition(required_param('taskid', PARAM_INT), $actorid,
                required_param('taskaction', PARAM_ALPHA), required_param('version', PARAM_INT),
                optional_param('comment', '', PARAM_TEXT));
        } else if ($action === 'task_link') {
            service::link_task($actorid, required_param('taskid', PARAM_INT), required_param('version', PARAM_INT),
                required_param('child', PARAM_INT), optional_param('detach', false, PARAM_BOOL));
        } else if ($action === 'revise') {
            $task = service::detail(required_param('taskid', PARAM_INT), $actorid);
            $date = required_param('duedate', PARAM_RAW_TRIMMED);
            $due = ($date === '' || optional_param('cleardue', false, PARAM_BOOL)) ? 0
                : calendar::timestamp($date, required_param('dueclock', PARAM_RAW_TRIMMED), $task['timezone']);
            $grant = $task['canedit'] && optional_param('editgrant', false, PARAM_BOOL)
                ? (bool)optional_param('allowdue', false, PARAM_BOOL) : null;
            learning_tasks::revise($task['id'], $actorid, required_param('version', PARAM_INT), $task['assigneeid'], $due, $grant);
        } else if ($action === 'reassign') {
            $task = service::detail(required_param('taskid', PARAM_INT), $actorid);
            if (!$task['canreassign']) {
                service::deny();
            }
            $assignee = required_param('assigneeid', PARAM_INT);
            if (empty($task['meta']->peerassignment)) {
                recipients::validate($actorid, $assignee, required_param('departmentid', PARAM_ALPHANUMEXT),
                    required_param('positionid', PARAM_ALPHANUMEXT));
            }
            learning_tasks::revise($task['id'], $actorid, required_param('version', PARAM_INT), $assignee, $task['dueat']);
        } else if ($action === 'template') {
            $labels = required_param_array('fieldlabel', PARAM_TEXT);
            $types = required_param_array('fieldtype', PARAM_ALPHA);
            $keys = required_param_array('fieldkey', PARAM_ALPHANUMEXT);
            $required = required_param_array('fieldrequired', PARAM_INT);
            $fields = [];
            foreach ($labels as $i => $label) { $fields[] = ['key' => $keys[$i] ?? '', 'label' => $label,
                'type' => $types[$i] ?? '', 'required' => $required[$i] ?? false]; }
            service::save_template($actorid, optional_param('templateid', 0, PARAM_INT),
                required_param('revision', PARAM_INT), required_param('title', PARAM_TEXT), $fields,
                0, optional_param('requirephoto', 0, PARAM_BOOL));
            redirect(new moodle_url('/local/ustar/tasks.php', ['view' => 'checklists', 'scope' => $scope, 'saved' => 1]));
        } else if ($action === 'rules') {
            $p = service::policy_for($actorid);
            $p['timezone'] = required_param('timezone', PARAM_RAW_TRIMMED);
            $p['mode'] = required_param('mode', PARAM_ALPHA);
            $p['startclock'] = required_param('startclock', PARAM_RAW_TRIMMED);
            $p['endclock'] = required_param('endclock', PARAM_RAW_TRIMMED);
            $p['breakstartclock'] = optional_param('breakstartclock', $p['breakstartclock'], PARAM_RAW_TRIMMED);
            $p['breakendclock'] = optional_param('breakendclock', $p['breakendclock'], PARAM_RAW_TRIMMED);
            $p['remindminutes'] = required_param('remindminutes', PARAM_INT);
            $p['reviewminutes'] = required_param('reviewminutes', PARAM_INT);
            $p['weekdays'] = required_param_array('weekdays', PARAM_INT);
            $p['excludedates'] = array_values(array_filter(array_map('trim', preg_split('/\R/u',
                optional_param('excludedates', '', PARAM_RAW)) ?: [])));
            $minutes = optional_param_array('levelminutes', [], PARAM_INT);
            $recipients = optional_param_array('levelrecipient', [], PARAM_ALPHA);
            $p['levels'] = [];
            foreach ($minutes as $i => $delay) { $p['levels'][] = ['minutes' => $delay, 'recipient' => $recipients[$i] ?? '']; }
            service::save_policy($actorid, $p, required_param('revision', PARAM_INT));
        } else if ($action === 'series') {
            service::set_series(required_param('seriesid', PARAM_INT), $actorid, required_param('revision', PARAM_INT),
                required_param('seriesstatus', PARAM_ALPHA));
        } else { throw new invalid_parameter_exception('Неизвестное действие задач.'); }
        if (optional_param('returnhome', 0, PARAM_BOOL) && in_array($action, ['report','transition'], true)) {
            redirect(new moodle_url('/local/ustar/home.php'), 'Отчёт сохранён и отправлен на проверку.');
        }
        $url = new moodle_url('/local/ustar/tasks.php', $returnparams + ['taskid' => $state['taskid'], 'saved' => 1]);
        if (in_array($action, ['checklist_item', 'checklist_progress'], true)) {
            $url->set_anchor('uw-item-' . $state['checkitem']);
        } else if (str_starts_with($action, 'checklist_')) {
            $url->set_anchor('uw-task-checklist');
        } else if ($view === 'kanban' && $state['taskid']) {
            $url->set_anchor('uw-detail');
        }
        redirect($url);
    } catch (Throwable $e) {
        if ($e instanceof dml_missing_record_exception) {
            $notice = 'Запись больше не доступна.';
        } else if ($e instanceof moodle_exception && !$e instanceof dml_exception && !$e instanceof coding_exception) {
            $notice = $e->getMessage();
        } else {
            error_log('USTAR Workplace action failed: ' . get_class($e));
            $notice = 'Не удалось завершить действие. Обновите страницу и проверьте состояние задачи.';
        }
        if (($action ?? '') === 'project_save' && !empty($incompleteproject)) {
            $notice = 'Форма проекта загружена не полностью. Обновите страницу и проверьте состав участников.';
        } else if (($action ?? '') === 'project_save' && $e instanceof required_capability_exception) {
            $notice = 'Недостаточно прав для изменения проекта или состава команды. Проверьте новых участников и смену ролей.';
        }
        if ($e instanceof \local_ustar\briefing\input_error || $e instanceof \local_ustar\task_workspace\input_error) {
            $notice = $e->user_message();
        }
        if ($progressrequest) {
            http_response_code(match (true) {
                $e instanceof required_capability_exception, $e instanceof dml_missing_record_exception => 403,
                $e instanceof moodle_exception && $e->errorcode === 'worktaskchanged' => 409,
                $e instanceof moodle_exception && $e->errorcode === 'worktaskbusy' => 503,
                $e instanceof invalid_parameter_exception => 400,
                default => 500,
            });
            echo service::json(['ok' => false, 'error' => $notice]);
            exit;
        }
        if (\local_ustar\task_workspace\form_validation::has_upload_attempt($action ?? '', $_FILES)) {
            $notice .= ' Файлы для новой отправки приложите повторно.';
        }
        $state['form'] = ['create' => 'create', 'template' => 'template', 'project_save' => 'project'][$action ?? ''] ?? $state['form'];
        // Keep rejected form text in this response only; never persist it or expose uploads.
        $state['input'] = [];
        $state['rejectedaction'] = $action ?? '';
        foreach ($_POST as $key => $value) {
            if (!empty($incompleteproject) && in_array($key, ['projectmembers', 'projectmoderators'], true)) {
                continue;
            }
            if ($e instanceof \local_ustar\briefing\conflict) {
                // Keep the winner in the live form. Echo only this actor's rejected text for copying.
                if ($action === 'brief_minutes' && $key === 'briefminutes' && is_string($value)) {
                    $state['conflictcopy']['Протокол'] = \core_text::substr($value, 0, 24000);
                } else if ($action === 'brief_report' && is_string($value)
                        && preg_match('/\Abriefanswer_(\d{1,2})\z/', $key, $match)
                        && (int)$match[1] < \local_ustar\briefing\service::MAX_FIELDS) {
                    $state['conflictcopy']['Ответ ' . ((int)$match[1] + 1)] = \core_text::substr($value, 0, 12000);
                }
                continue;
            }
            if (in_array($key, ['sesskey', 'action', 'version', 'revision'], true)) { continue; }
            if (is_string($value)) {
                $limit = match (true) {
                    $key === 'briefminutes' => 24000,
                    $key === 'agenda' => 12000,
                    str_starts_with($key, 'briefanswer_') => 12000,
                    default => 10000,
                };
                $state['input'][$key] = \core_text::substr($value, 0, $limit);
            }
            else if (is_array($value)) {
                $state['input'][$key] = array_map(static fn($v) => is_scalar($v) ? \core_text::substr((string)$v, 0, 10000) : '', array_slice($value, 0, 100));
            }
        }
    }
}
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/ustar/tasks.php', ['view' => $view, 'scope' => $scope]));
$PAGE->set_pagelayout('ustar');
$PAGE->add_body_class('u-workplace-page');
$PAGE->set_title('Рабочее пространство | USTAR Academy');
$PAGE->set_heading('USTAR Academy');
$styleversion = (string)get_config('local_ustar', 'version');
$scriptversion = '20261229-qa09-recipients-qa21';
$styleversion .= '-workplace-20261229-qa05-qa21';
if (in_array($view, ['briefing','meetings'], true)) {
    $styleversion .= '-briefing-picker2';
    $scriptversion .= '-briefing-picker2';
}
$PAGE->requires->css(new moodle_url('/local/ustar/styles/task_workspace.css', ['v' => $styleversion]));
$PAGE->requires->js(new moodle_url('/local/ustar/report_views.js'));
$PAGE->requires->js(new moodle_url('/local/ustar/task_workspace.js', ['v' => $scriptversion]));
$PAGE->requires->js(new moodle_url('/local/ustar/task_form_validation.js', ['v' => '20261230.2']));
if ($smartview) {
    $PAGE->requires->css(new moodle_url('/local/ustar/styles/task_filter_query.css', ['v'=>'20261230.2']));
    $PAGE->requires->js(new moodle_url('/local/ustar/task_filter_query.js', ['v'=>'20261230.3']));
}
if ($state['taskid'] && !empty($CFG->messaging)) {
    $PAGE->requires->css(new moodle_url('/local/ustar/styles/workchat.css', ['v' => communication::ASSET_VERSION]));
    $PAGE->requires->js(new moodle_url('/local/ustar/messages.js', ['v' => communication::ASSET_VERSION]));
}
if ($view === 'calendar' || $view === 'meetings') {
    $PAGE->requires->css(new moodle_url('/local/ustar/styles/harmony.css', ['v'=>'20261216.2']));
    $PAGE->requires->js(new moodle_url('/local/ustar/js/harmony.js', ['v'=>'20261216.2']));
}
echo $OUTPUT->header();
if ($notice !== '') {
    echo '<div data-workspace-error tabindex="-1">' . $OUTPUT->notification(s($notice), 'notifyproblem') . '</div>';
}
if (!empty($state['conflictcopy'])) {
    echo '<section class="uw-panel"><h2>Ваша несохранённая версия</h2><p>Скопируйте нужный текст. '
        . 'В форме ниже открыта последняя сохранённая версия.</p>';
    foreach ($state['conflictcopy'] as $label => $value) {
        echo '<label class="uw-field"><span>' . s($label) . '</span><textarea readonly rows="4">' . s($value) . '</textarea></label>';
    }
    echo '</section>';
}
$booked = max(0, min(12, optional_param('booked', 0, PARAM_INT)));
if (optional_param('saved', 0, PARAM_BOOL)) {
    echo $OUTPUT->notification($booked > 1 ? 'Назначено встреч: ' . $booked
        : (optional_param('seriescreated', 0, PARAM_BOOL) ? 'Серия встреч создана.' : 'Изменения сохранены.'), 'notifysuccess');
}
if ($view === 'overview' && $scope === 'outgoing' && isset($SESSION->ustar_task_assignment_count)) {
    $count = $SESSION->ustar_task_assignment_count;
    unset($SESSION->ustar_task_assignment_count);
    echo $OUTPUT->notification(get_string('taskassignmentcreated', 'local_ustar', $count), 'notifysuccess');
}
echo page::render($actorid, $state);
echo $OUTPUT->footer();
