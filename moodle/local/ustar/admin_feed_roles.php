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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $key = required_param('role', PARAM_ALPHANUMEXT);
    $action = required_param('action', PARAM_ALPHA);
    employee_roles::change($userid, $key, $action, required_param('revision', PARAM_ALPHANUM));
    $result = $action === 'grant' ? 'Роль назначена' : 'Назначение снято. Другие роли могут сохранять доступ';
    redirect($profile, $result . ' · ' . employee_roles::NAMES[$key], null, \core\output\notification::NOTIFY_SUCCESS);
}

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
$employee = static function($user): string {
    return ($user->deleted ? 'Удалённая запись' : s(fullname($user)) . ' · ' . s($user->email))
        . ' · ID ' . (int)$user->id . ($user->suspended ? ' · заблокирован' : '');
};
if (!$card) {
    $params = [];
    $condition = '';
    $fields = 'u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename,
        u.email, u.deleted, u.suspended';
    if ($search === '') {
        [$in, $params] = $DB->get_in_or_equal(array_keys(employee_roles::NAMES), SQL_PARAMS_NAMED);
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
    foreach (employee_roles::NAMES as $key => $label) {
        $item = $card['items'][$key] ?? null;
        if (!$item) {
            echo html_writer::tag('p', $label . ' · роль отсутствует в Moodle');
            continue;
        }
        $state = $item['manual'] ? 'назначена вручную' : 'не назначена';
        if ($item['external']) {
            $state = $item['manual'] ? 'вручную и из другого источника' : 'из другого источника';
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
            default => '',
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
            $confirm = $verb . ' роль «' . $label . '» · ' . $employee($card['user']) . '?';
            $post = new moodle_url($profile, ['role' => $key, 'action' => $item['action'], 'revision' => $item['revision']]);
            $button = new single_button($post, $verb . ' роль', 'post');
            $button->set_attribute('aria-label', $verb . ' роль «' . $label . '»');
            $button->set_attribute('style', 'min-height:44px');
            $button->add_confirm_action($confirm);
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
