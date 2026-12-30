<?php
namespace local_ustar;

defined('MOODLE_INTERNAL') || die();

/** Quick assignments use Moodle's system roles and manual ownership only. */
final class employee_roles {
    public const NAMES = [
        'ustar_manager' => 'Руководитель подразделения',
        'ustar_hr' => 'Специалист по персоналу',
        'ustar_hrd' => 'Директор по персоналу',
        'ustar_executive' => 'Руководство компании',
        'ustar_feed_person' => 'Личный издатель',
        'ustar_feed_department' => 'Издатель подразделения',
        'ustar_feed_academy' => 'Издатель от Академии',
        'ustar_feed_moderator' => 'Модератор Ленты',
        'ustar_feed_editor' => 'Редактор Ленты',
    ];

    // Each entry is one system permission. Labels describe its real scope.
    public const PERMISSIONS = [
        'viewmaterialfiles' => ['Материалы · Просмотр', 'Весь каталог компании, включая черновики, архив и скачивание файлов всех версий.', 'materials'],
        'editmaterialfiles' => ['Материалы · Редактирование', 'Весь каталог и все версии. Создание папок, загрузка файлов и новых черновиков версий. Без публикации и удаления.', 'materials'],
        'managematerialfiles' => ['Материалы · Полное управление', 'Весь каталог, включая публикацию, изменение аудитории, перемещение, архив и удаление. Без кадровых отчётов и студий.', 'materials'],
        'authorcourses' => ['Студия курсов', 'Все общие проекты и ресурсы, включая сборку SCORM. Без публикации.', 'course_studio'],
        'editmaterials' => ['Студия материалов', 'Все исходники и черновики, включая аттестации и SCORM. Без публикации и удаления.', 'materials_studio'],
        'manageroutes' => ['Маршруты обучения', 'Редактирование и публикация маршрутов всех должностей компании.', 'route_studio'],
        'gradeassessments' => ['Проверка аттестаций', 'Проверка работ по компании. Кадровые эскалации выдаются отдельно.', 'hr_quiz_grading'],
        'manageadaptation' => ['Контроль адаптации', 'Разбор эскалаций адаптации по всей компании.', 'adaptation_control'],
        'developmentanalytics' => ['Аналитика развития', 'Просмотр индивидуальных результатов сотрудников компании.', 'development_assessments'],
        'managecompetition' => ['Соревнования', 'Настройка соревнований компании и выбор аудитории.', 'competition_studio'],
        'managerewardshop' => ['Магазин наград', 'Настройки магазина, товары, заявки и возвраты по всей компании.', 'reward_shop_admin'],
        'adjustcoin' => ['Корректировка USCOIN', 'Начисление и списание по всей компании. Только через серверную команду с проверкой плана и резервной копии.', null],
        'taskescalation' => ['Эскалации задач', 'Эскалации по доступным задачам и проверка поручений без проверяющего, кроме задач между коллегами. Не расширяет видимость.', 'tasks'],
        'librarygrant' => ['Выдача материалов', 'В пределах текущей области команды или компании. Само право не расширяет область.', 'library_manage'],
    ];

    /** Narrow alternatives to HR or administrator rights, never implicit for site admins. */
    public static function delegated(int $userid, string $operation): bool {
        global $USER;
        return isset(self::PERMISSIONS[$operation]) && (int)$USER->id === $userid
            && has_capability('local/ustar:' . $operation, \context_system::instance(), $userid, false)
            && !\core\session\manager::is_loggedinas() && !view_as::active()
            && accounts::participates($userid) && capabilities::has($userid, capabilities::LEARNING_USE);
    }

    /** Shortcuts for individually assigned permissions. Each destination checks its own access. */
    public static function shortcuts(int $userid): array {
        $links = [];
        foreach (get_user_roles(\context_system::instance(), $userid, false) as $role) {
            if (!str_starts_with($role->shortname, 'ustar_op_')) {
                continue;
            }
            $operation = substr($role->shortname, 9);
            if (!empty(self::PERMISSIONS[$operation][2]) && self::delegated($userid, $operation)) {
                [$label, , $page] = self::PERMISSIONS[$operation];
                $links['/local/ustar/' . $page . '.php'] = $page === 'materials' ? 'Материалы' : $label;
            }
        }
        return $links;
    }

    public static function names(): array {
        $names = self::NAMES;
        foreach (self::PERMISSIONS as $cap => [$label]) {
            $names['ustar_op_' . $cap] = $label;
        }
        return $names;
    }

    /** Install once, never change an existing role or assign a user during upgrade. */
    public static function install_permissions(): void {
        global $DB;
        foreach (self::PERMISSIONS as $cap => [$label, $description]) {
            $shortname = 'ustar_op_' . $cap;
            if ($DB->record_exists('role', ['shortname' => $shortname])) {
                continue;
            }
            $id = create_role('USTAR · ' . $label, $shortname, $description);
            set_role_contextlevels($id, [CONTEXT_SYSTEM]);
            assign_capability('local/ustar:' . $cap, CAP_ALLOW, $id, \context_system::instance()->id);
        }
    }

    // Upper bounds for one-click grants, never a source of permissions.
    private const LIMITS = [
        'ustar_manager' => 'viewteam librarygrant',
        'ustar_hr' => 'viewteam gradeassessments requeststaff hr hrmanage librarypublish librarygrant libraryassess',
        'ustar_hrd' => 'viewteam gradeassessments requeststaff hr hrmanage librarypublish librarygrant libraryassess '
            . 'developmentanalytics approveregistration manageadaptation taskescalation',
        'ustar_executive' => 'executive',
        'ustar_feed_person' => 'feedcreate feededit feedpublish',
        'ustar_feed_department' => 'feedcreate feededit feedpublish feedpublishdepartment',
        'ustar_feed_academy' => 'feedcreate feededit feedpublish feedpublishacademy feedsetaudience',
        'ustar_feed_moderator' => 'feedmoderate',
        'ustar_feed_editor' => 'feededit',
    ];

    public static function require_admin(): void {
        if (!is_siteadmin() || \core\session\manager::is_loggedinas()) {
            throw new \required_capability_exception(\context_system::instance(), 'moodle/site:config', 'nopermissions', '');
        }
        require_capability('moodle/role:assign', \context_system::instance());
    }

    /** Fetch the actual installed permissions. Never repair or create a role on page load. */
    public static function inspect(int $userid): array {
        global $DB, $USER;
        self::require_admin();
        $context = \context_system::instance();
        $user = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);
        $eligible = $user->confirmed && !isguestuser($user) && accounts::participates($userid);
        $managed = $eligible ? organization_model::manager_department_ids($userid) : [];
        $assignable = get_assignable_roles($context);
        $assigned = $DB->get_records('role_assignments', ['contextid' => $context->id, 'userid' => $userid],
            'id', 'id,roleid,component,itemid');
        $roles = $DB->get_records('role', [], 'sortorder', 'id,shortname,name,archetype');
        $names = self::names();
        $other = [];
        foreach ($assigned as $row) {
            $role = $roles[$row->roleid];
            if (!isset($names[$role->shortname])) {
                $other[] = $role->name ?: $role->shortname;
            }
        }
        $permissions = [];
        [$in, $params] = $DB->get_in_or_equal(array_keys($names));
        $params[] = $context->id;
        $rows = $DB->get_records_sql("SELECT c.id, c.roleid, c.capability, c.permission
            FROM {role_capabilities} c JOIN {role} r ON r.id=c.roleid
            WHERE r.shortname $in AND c.contextid=? ORDER BY c.id", $params);
        foreach ($rows as $row) {
            $permissions[$row->roleid][$row->capability] = (int)$row->permission;
        }
        $overrides = $DB->get_fieldset_sql("SELECT DISTINCT c.roleid
            FROM {role_capabilities} c JOIN {role} r ON r.id=c.roleid
            WHERE r.shortname $in AND c.contextid<>?", $params);
        $items = [];
        foreach ($roles as $role) {
            $key = $role->shortname;
            $operation = str_starts_with($key, 'ustar_op_') ? substr($key, 9) : '';
            if (!isset($names[$key])) {
                continue;
            }
            $caps = $permissions[$role->id] ?? [];
            $manual = $external = false;
            foreach ($assigned as $row) {
                if ($row->roleid == $role->id) {
                    if ($row->component === '' && !$row->itemid) {
                        $manual = true;
                    } else {
                        $external = true;
                    }
                }
            }
            // Deactivated accounts and modified roles must still permit manual revocation.
            $reason = '';
            if ($userid === (int)$USER->id || is_siteadmin($userid) || isguestuser($user)) {
                $reason = 'Защищённая учётная запись.';
            } else if (!$manual && $external) {
                $reason = 'Назначено другим механизмом. Отзыв доступен в источнике назначения.';
            } else if (!$manual && !$eligible) {
                $reason = 'Назначение доступно только действующему сотруднику.';
            } else if (!$manual && (!isset($assignable[$role->id]) || !$caps)) {
                $reason = 'Проверьте системный контекст и состав роли в Moodle.';
            } else if (!$manual && !$managed && $key === 'ustar_feed_department') {
                $reason = 'Нужно действующее назначение руководителем подразделения.';
            }
            if ($operation && !$reason && !$manual) {
                if ($role->archetype !== '' || $caps !== ['local/ustar:' . $operation => CAP_ALLOW] ||
                        in_array($role->id, $overrides)) {
                    $reason = 'Состав роли изменён. Проверьте права и переопределения в Moodle.';
                } else if (!capabilities::has($userid, capabilities::LEARNING_USE)) {
                    $reason = 'Сначала проверьте доступ сотрудника к Академии.';
                } else if (has_capability('local/ustar:' . $operation, $context, $userid, false)) {
                    $reason = 'Уже разрешено другой ролью. Снимать право нужно в источнике назначения.';
                } else if ($operation === 'librarygrant' && !access_context::scope($userid)['allowed']) {
                    $reason = 'Сначала нужна действующая область команды или компании.';
                }
            }
            if (!$operation && !$manual && !$reason) {
                $allowed = explode(' ', 'use ' . self::LIMITS[$key]);
                foreach ($caps as $cap => $permission) {
                    if (!str_starts_with($cap, 'local/ustar:')
                            || !in_array(substr($cap, strlen('local/ustar:')), $allowed, true)
                            || (int)$permission !== CAP_ALLOW) {
                        $reason = 'Изменённый состав прав требует проверки в управлении ролями Moodle.';
                        break;
                    }
                }
            }
            $label = $names[$key];
            $action = $manual ? 'revoke' : 'grant';
            $revision = hash('sha256', serialize([$USER->id, $userid, $role, $caps, $assigned, $managed, $action]));
            $items[$key] = compact('operation', 'role', 'label', 'caps', 'manual', 'external', 'reason', 'action', 'revision');
        }
        return compact('user', 'eligible', 'managed', 'items', 'other');
    }

    /** Project moderation is a property of one existing membership, never a site role. */
    public static function owned_projects(int $userid): array {
        global $DB, $USER;
        self::require_admin();
        return $DB->get_records_sql("SELECT p.id, p.title, p.revision, pm.role
              FROM {local_ustar_projects} p
              JOIN {local_ustar_project_members} pm ON pm.projectid=p.id
             WHERE p.ownerid=? AND pm.userid=? AND p.status='active'
             ORDER BY p.title, p.id", [$USER->id, $userid]);
    }

    public static function set_curator(int $userid, int $projectid, int $revision, string $action): void {
        global $USER;
        self::require_admin();
        view_as::assert_writable();
        $actor = (int)$USER->id;
        $project = task_workspace\projects::get($projectid, $actor);
        $roster = task_workspace\projects::roster($project);
        $expected = ['grant' => 'member', 'revoke' => 'moderator'][$action] ?? '';
        if (!$expected || (int)$project->revision !== $revision || (int)$project->ownerid !== $actor || $project->status !== 'active'
                || ($roster[$userid] ?? null) !== $expected || !learning_tasks::can_assign($actor, $userid)) {
            task_workspace\service::deny();
        }
        $roster[$userid] = $action === 'grant' ? 'moderator' : 'member';
        task_workspace\projects::save($actor, $projectid, $revision, (array)$project,
            array_keys($roster, 'member', true), array_keys($roster, 'moderator', true));
    }

    public static function change(int $userid, string $key, string $action, string $revision): void {
        self::require_admin();
        view_as::assert_writable();
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('employee_roles:' . $userid, 5);
        if (!$lock) {
            throw new \moodle_exception('locktimeout', 'error');
        }
        try {
            $item = self::inspect($userid)['items'][$key] ?? null;
            if (!$item || $item['reason'] || $item['action'] !== $action || !hash_equals($item['revision'], $revision)) {
                throw new \invalid_parameter_exception('Назначение недоступно или изменилось. Обновите карточку сотрудника.');
            }
            $roleid = (int)$item['role']->id;
            $contextid = \context_system::instance()->id;
            if ($action === 'grant') {
                role_assign($roleid, $userid, $contextid, '', 0);
            } else {
                role_unassign($roleid, $userid, $contextid, '', 0);
            }
        } finally {
            $lock->release();
        }
    }
}
