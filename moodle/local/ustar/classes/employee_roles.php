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
        $roles = $DB->get_records('role', [], 'sortorder', 'id,shortname,name');
        $other = [];
        foreach ($assigned as $row) {
            $role = $roles[$row->roleid];
            if (!isset(self::NAMES[$role->shortname])) {
                $other[] = $role->name ?: $role->shortname;
            }
        }
        $permissions = [];
        [$in, $params] = $DB->get_in_or_equal(array_keys(self::NAMES));
        $params[] = $context->id;
        $rows = $DB->get_records_sql("SELECT c.id, c.roleid, c.capability, c.permission
            FROM {role_capabilities} c JOIN {role} r ON r.id=c.roleid
            WHERE r.shortname $in AND c.contextid=? ORDER BY c.id", $params);
        foreach ($rows as $row) {
            $permissions[$row->roleid][$row->capability] = (int)$row->permission;
        }
        $items = [];
        foreach ($roles as $role) {
            $key = $role->shortname;
            if (!isset(self::NAMES[$key])) {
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
            $allowed = explode(' ', 'use ' . self::LIMITS[$key]);
            foreach ($caps as $cap => $permission) {
                if (!$manual && !$reason && (!str_starts_with($cap, 'local/ustar:')
                        || !in_array(substr($cap, strlen('local/ustar:')), $allowed, true)
                        || (int)$permission !== CAP_ALLOW)) {
                    $reason = 'Изменённый состав прав требует проверки в управлении ролями Moodle.';
                }
            }
            $label = self::NAMES[$key];
            $action = $manual ? 'revoke' : 'grant';
            $revision = hash('sha256', serialize([$USER->id, $userid, $role, $caps, $assigned, $managed, $action]));
            $items[$key] = compact('role', 'label', 'caps', 'manual', 'external', 'reason', 'action', 'revision');
        }
        return compact('user', 'eligible', 'managed', 'items', 'other');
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
