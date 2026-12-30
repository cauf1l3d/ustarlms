<?php
// Keep the existing publisher administration URL and bookmarks.
use local_ustar\{access_context, employee_roles, feed_access, hr_access, people, structure, view_as};
use local_ustar\briefing\service as briefing;

require_once(__DIR__ . '/../../config.php');
require_login();
employee_roles::require_admin();
$context = context_system::instance();
$url = new moodle_url('/local/ustar/admin_feed_roles.php');
$userid = optional_param('userid', 0, PARAM_INT);
$profile = new moodle_url($url, ['userid' => $userid]);
$PAGE->set_url($userid ? $profile : $url);
$PAGE->set_context($context);
$PAGE->set_title('Доступ и роли сотрудников · USTAR');
$PAGE->set_heading('Доступ и роли сотрудников');
$PAGE->set_cacheable(false);

$employee = static function($user): string {
    return ($user->deleted ? 'Удалённая запись' : s(fullname($user)) . ' · ' . s($user->email))
        . ' · ID ' . (int)$user->id . ($user->suspended ? ' · заблокирован' : '');
};
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $key = required_param('role', PARAM_ALPHANUMEXT);
    $action = required_param('action', PARAM_ALPHA);
    view_as::assert_writable();
    $revision = required_param('revision', PARAM_ALPHANUM);
    $card = employee_roles::inspect($userid);
    $projectid = $key === 'project_curator' ? required_param('projectid', PARAM_INT) : 0;
    $params = compact('userid', 'action', 'revision', 'projectid') + ['role' => $key];
    $conflict = static function() use ($OUTPUT, $profile, $SESSION): void {
        unset($SESSION->ustar_role_confirmation);
        http_response_code(409);
        echo $OUTPUT->header();
        echo $OUTPUT->notification('Подтверждение устарело или отменено. Проверьте права сотрудника и повторите действие.', 'warning');
        echo $OUTPUT->continue_button($profile);
        echo $OUTPUT->footer();
        exit;
    };
    if ($key === 'project_curator') {
        $project = employee_roles::owned_projects($userid)[$projectid] ?? null;
        if (!$card['eligible'] || !$project || (string)$project->revision !== $revision
                || ($project->role === 'member' ? 'grant' : 'revoke') !== $action) {
            $conflict();
        }
        $title = 'Куратор проекта «' . s($project->title) . '»';
        $scope = 'Только этот проект. Сотрудник останется участником после снятия полномочий.';
    } else {
        $item = $card['items'][$key] ?? null;
        if (!$item || $item['reason'] || $item['action'] !== $action || !hash_equals($item['revision'], $revision)) {
            $conflict();
        }
        $title = $item['label'];
        $scope = employee_roles::PERMISSIONS[$item['operation']][1]
            ?? 'Системная роль Moodle. Проверьте все разрешения перед назначением.';
        if (in_array($key, ['ustar_hr', 'ustar_hrd', 'ustar_executive'], true)) {
            $scope .= ' Возможен доступ к данным всей компании.';
        }
    }

    // A slow or disabled JavaScript client must never turn a preview into a write.
    $confirmation = optional_param('confirmation', '', PARAM_ALPHANUM);
    $identity = $employee($card['user']);
    $digest = hash('sha256', serialize([$USER->id, $params, $identity, $title, $scope]));
    $pending = $SESSION->ustar_role_confirmation ?? null;
    unset($SESSION->ustar_role_confirmation);
    if ($confirmation === '') {
        $token = bin2hex(random_bytes(24));
        $SESSION->ustar_role_confirmation = ['token' => $token, 'digest' => $digest, 'expires' => time() + 300];
        $continue = new moodle_url($url, $params + ['confirmation' => $token]);
        $verb = $action === 'grant' ? 'Назначить' : 'Снять';
        echo $OUTPUT->header();
        echo $OUTPUT->confirm(html_writer::div(html_writer::tag('strong', $identity) . '<br>' . $scope, 'text-break'),
            new single_button($continue, 'Подтвердить', 'post', single_button::BUTTON_PRIMARY), $profile,
            ['confirmtitle' => $verb . ' · ' . $title, 'cancelstr' => 'Отмена']);
        echo $OUTPUT->footer();
        exit;
    }
    if (!$pending || $pending['expires'] < time() || !hash_equals($pending['token'], $confirmation)
            || !hash_equals($pending['digest'], $digest)) {
        $conflict();
    }
    if ($key === 'project_curator') {
        employee_roles::set_curator($userid, $projectid, (int)$revision, $action);
        redirect($profile, 'Роль в проекте обновлена.', null, \core\output\notification::NOTIFY_SUCCESS);
    }
    employee_roles::change($userid, $key, $action, $revision);
    $result = $action === 'grant' ? 'Доступ назначен' : 'Назначение снято. Другие роли могут сохранять доступ';
    redirect($profile, $result . ' · ' . employee_roles::names()[$key], null, \core\output\notification::NOTIFY_SUCCESS);
}

unset($SESSION->ustar_role_confirmation);
$search = trim(optional_param('q', '', PARAM_TEXT));
if (core_text::strlen($search) > 100) {
    throw new invalid_parameter_exception('Слишком длинный запрос.');
}
$card = $userid ? employee_roles::inspect($userid) : null;
$readonly = view_as::active();
echo $OUTPUT->header();
echo html_writer::start_div('container-fluid px-0 text-break');
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $url->out(false), 'class' => 'mb-3']);
echo html_writer::tag('label', 'Имя и фамилия, почта или ID сотрудника', ['for' => 'employee-search']);
echo html_writer::start_div('d-flex gap-2 flex-wrap');
echo html_writer::empty_tag('input', ['id' => 'employee-search', 'name' => 'q', 'type' => 'search',
    'value' => $search, 'class' => 'form-control w-auto mw-100 flex-grow-1 py-2', 'required' => 'required', 'maxlength' => 100]);
echo html_writer::tag('button', 'Найти', ['type' => 'submit', 'class' => 'btn btn-primary py-2']);
echo html_writer::end_div() . html_writer::end_tag('form');
if ($readonly) {
    echo $OUTPUT->notification('Для изменения доступа выйдите из режима «Просмотр как».', 'warning');
}
if (!$card) {
    $params = [];
    $condition = '';
    $fields = 'u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename,
        u.email, u.deleted, u.suspended';
    if ($search === '') {
        [$in, $params] = $DB->get_in_or_equal(array_keys(employee_roles::names()), SQL_PARAMS_NAMED);
        $condition = "EXISTS (SELECT 1 FROM {role_assignments} ra JOIN {role} r ON r.id=ra.roleid
            WHERE ra.userid=u.id AND ra.contextid=:ctx AND r.shortname $in)";
        $params['ctx'] = $context->id;
        echo html_writer::tag('h3', 'Сотрудники с назначенными ролями Академии');
    } else if (ctype_digit($search)) {
        $condition = 'u.id=:id';
        $params['id'] = (int)$search;
    } else if (core_text::strlen($search) >= 2) {
        $like = '%' . $DB->sql_like_escape($search) . '%';
        $condition = 'u.deleted=0 AND (' . $DB->sql_like($DB->sql_fullname('u.firstname', 'u.lastname'), ':name', false)
            . ' OR ' . $DB->sql_like($DB->sql_fullname('u.lastname', 'u.firstname'), ':reverse', false)
            . ' OR ' . $DB->sql_like('u.email', ':email', false) . ')';
        $params = ['name' => $like, 'reverse' => $like, 'email' => $like];
    }
    if ($condition) {
        $page = max(0, optional_param('page', 0, PARAM_INT));
        $count = $DB->count_records_sql("SELECT COUNT(*) FROM {user} u WHERE $condition", $params);
        $users = $DB->get_records_sql("SELECT $fields FROM {user} u WHERE $condition ORDER BY u.lastname,u.firstname,u.id",
            $params, $page * 30, 30);
        foreach ($users as $user) {
            echo html_writer::link(new moodle_url($url, ['userid' => $user->id]), $employee($user),
                ['class' => 'd-block py-3 border-bottom']);
        }
        if (!$count) {
            echo html_writer::tag('p', 'Сотрудники не найдены.');
        }
        echo $OUTPUT->paging_bar($count, $page, 30, new moodle_url($url, ['q' => $search]));
    } else {
        echo html_writer::tag('p', 'Введите минимум два символа или числовой ID.');
    }
} else {
    echo html_writer::link($url, '← Все назначения');
    echo html_writer::tag('h3', $employee($card['user']), ['class' => 'mt-3']);
    if (!$card['eligible']) {
        echo html_writer::tag('p', 'Выдача ролей доступна только для действующих сотрудников.');
    } else if (!$readonly) {
        $access = access_context::for_user($userid);
        $checks = [
            'Команда' => $access['teamread'], 'Вся компания' => $access['companyread'],
            'Изменение структуры' => hr_access::can_manage_structure($userid),
            'Проверка аттестаций' => hr_access::can_grade($userid),
            'Эскалации директора по персоналу' => hr_access::can_view_hrd_escalations($userid),
            'Сводка брифинга' => briefing::overview_allowed($userid),
            'Право публикации' => feed_access::can_publish($userid),
            'Право модерации' => feed_access::can_moderate($userid),
        ];
        echo html_writer::tag('h4', 'Текущие права с учётом других ролей');
        echo html_writer::start_div('d-flex flex-wrap');
        foreach ($checks as $name => $allowed) {
            echo html_writer::div($name . ' — ' . html_writer::tag('strong', $allowed ? 'да' : 'нет'), 'col-12 col-md-6 mb-2 pe-2');
        }
        echo html_writer::end_div();
        $departments = briefing::departments();
        $identity = $access['identity'];
        $positions = people::position_map(structure::get(structure::NAME_STRUCTURE));
        $place = array_filter([$departments[$identity['departmentid']]['name'] ?? '',
            $positions[$identity['positionid']]['name'] ?? '']);
        if ($place) {
            echo html_writer::tag('p', s(implode(' · ', $place)));
        }
        if ($identity['conflicts']) {
            echo $OUTPUT->notification('Проверьте назначение в оргструктуре. Обнаружен конфликт кадровых данных.', 'warning');
        }
        echo html_writer::tag('p', 'Подразделений в управлении — ' . count($card['managed'])
            . '. Форм брифинга по подразделениям — ' . count(briefing::manager_departments($userid)) . '.');
    }
    if ($card['other']) {
        echo html_writer::tag('p', 'Другие системные роли · ' . s(implode(', ', $card['other'])));
    }
    echo html_writer::tag('p', 'Роли действуют во всей системе. Должность и подчинение сохраняются. '
        . 'Для работы с командой и заполнения брифинга руководителю нужно назначение в оргструктуре.');
    if ($card['eligible'] && !$readonly) {
        echo html_writer::tag('h4', 'Куратор проекта');
        echo html_writer::tag('p', 'Куратор редактирует карточку и доску проекта. Статус и состав меняет владелец.');
        $projects = employee_roles::owned_projects($userid);
        if (!$projects) {
            echo html_writer::tag('p', 'Сотрудник не участвует в ваших активных проектах. В других проектах назначение доступно их владельцам.');
        }
        foreach ($projects as $project) {
            $grant = $project->role === 'member';
            $verb = $grant ? 'Назначить куратором' : 'Снять полномочия куратора';
            $post = new moodle_url($profile, ['role' => 'project_curator', 'projectid' => $project->id,
                'action' => $grant ? 'grant' : 'revoke', 'revision' => $project->revision]);
            $button = new single_button($post, $verb, 'post');
            echo html_writer::div(html_writer::tag('strong', s($project->title)) . $OUTPUT->render($button),
                'd-flex flex-wrap gap-2 align-items-center mb-3');
        }
    }
    echo html_writer::tag('h4', 'Отдельные полномочия');
    echo html_writer::tag('p', 'Выберите действие. Для каждого указана область доступа. Изменения касаются только этого сотрудника.');
    echo html_writer::tag('p', 'Материалы · выберите один уровень для всего каталога. Если назначено несколько, действует старший. Для полного отзыва снимите все уровни. Студия и выдача материалов назначаются отдельно.', ['class' => 'alert alert-info']);
    $names = employee_roles::names();
    foreach (array_diff_key($names, employee_roles::NAMES) + employee_roles::NAMES as $key => $label) {
        if ($key === array_key_first(employee_roles::NAMES)) {
            echo html_writer::tag('h4', 'Наборы прав по ролям', ['class' => 'mt-4']);
        }
        $item = $card['items'][$key] ?? null;
        if (!$item) {
            echo html_writer::tag('p', $label . ' · роль отсутствует в Moodle');
            continue;
        }
        $operation = $item['operation'];
        $state = $item['manual'] ? 'назначена вручную' : 'не назначена';
        if ($item['external']) {
            $state = $item['manual'] ? 'вручную и из другого источника' : 'из другого источника';
        }
        if ($operation) {
            $effective = has_capability('local/ustar:' . $operation, $context, $userid, false);
            if ($effective && !$item['manual'] && !$item['external']) {
                $state = 'разрешено другой ролью';
            } else if (!$effective && ($item['manual'] || $item['external'])) {
                $state .= ' · разрешение не действует';
            } else if (!$effective) {
                $state = 'не выдано';
            }
        }
        echo html_writer::start_tag('details', ['class' => 'border rounded p-3 mb-2']);
        echo html_writer::tag('summary', html_writer::tag('strong', $label) . ' · ' . $state);
        $hint = match ($key) {
            'ustar_manager' => $card['managed'] ? 'Область определяется подчинением в оргструктуре.'
                : 'Сейчас нет действующей области руководителя. Одна роль не откроет команду отдела.',
            'ustar_hr' => 'Подбор и проверка аттестаций. Сама по себе роль не даёт права менять структуру.',
            'ustar_hrd' => 'Управление структурой, кадровые эскалации и контроль адаптации.',
            'ustar_executive' => 'Обзор компании и сводка брифинга. Кадровые роли назначаются отдельно.',
            'ustar_feed_moderator' => 'Модерация без выдачи права публикации.',
            'ustar_feed_academy' => 'Публикации от имени Академии с выбором аудитории.',
            default => employee_roles::PERMISSIONS[$operation][1] ?? '',
        };
        echo html_writer::tag('p', s($key), ['class' => 'mt-2 mb-1']);
        if ($hint) {
            echo html_writer::tag('p', $hint);
        }
        if (in_array($key, ['ustar_hr', 'ustar_hrd', 'ustar_executive'], true)) {
            echo html_writer::tag('strong', 'Внимание! Роль может открыть данные всей компании.');
        }
        echo html_writer::start_tag('ul');
        foreach ($item['caps'] as $cap => $permission) {
            echo html_writer::tag('li', s(get_capability_string($cap)) . ((int)$permission === CAP_ALLOW ? '' : ' · ограничение'));
        }
        echo html_writer::end_tag('ul');
        if ($item['reason']) {
            echo html_writer::tag('p', $item['reason']);
        } else if (!$readonly) {
            $verb = $item['manual'] ? 'Снять' : 'Назначить';
            $noun = $operation ? 'полномочие' : 'роль';
            $post = new moodle_url($profile, ['role' => $key, 'action' => $item['action'], 'revision' => $item['revision']]);
            $button = new single_button($post, $verb . ' ' . $noun, 'post');
            $button->set_attribute('aria-label', $verb . ' ' . $noun . ' «' . $label . '»');
            $button->set_attribute('style', 'min-height:44px');
            echo $OUTPUT->render($button);
        }
        echo html_writer::end_tag('details');
    }
}
if (!$readonly) {
    echo html_writer::link(new moodle_url('/' . $CFG->admin . '/roles/manage.php'), 'Настроить состав ролей Moodle',
        ['class' => 'd-block py-3']);
}
echo html_writer::end_div();
echo $OUTPUT->footer();
