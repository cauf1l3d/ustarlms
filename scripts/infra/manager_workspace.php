<?php
// Owner-operated CLI. Run from Moodle's public directory, including via stdin.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->libdir . '/clilib.php');

use local_ustar\{access_context, accounts, employment, forced_retraining, organization_identity,
    organization_model, people, staffing_requests, structure, team_access};
use local_ustar\briefing\service as briefing;

const USTAR_RETAIL_REFERENCE = ['pos_8dd9749f07a5bc80', 'retail_head'];

/** Audit or explicitly assign the system manager role on valid permanent seats. */
final class ustar_manager_workspace {
    private const ROLE = 'ustar_manager';
    private const ROLE_CAPS = ['local/ustar:use', 'local/ustar:viewteam', 'local/ustar:librarygrant'];

    private static function capabilities(int $userid, \context_system $context): array {
        return [
            'academy' => has_capability('local/ustar:use', $context, $userid),
            'viewteam' => has_capability('local/ustar:viewteam', $context, $userid),
            'admin' => is_siteadmin($userid) || has_capability('local/ustar:admin', $context, $userid),
            'hr' => has_capability('local/ustar:hr', $context, $userid)
                || has_capability('local/ustar:hrmanage', $context, $userid),
            'executive' => has_capability('local/ustar:executive', $context, $userid),
        ];
    }

    private static function current(object $user, \context_system $context): array {
        $id = (int)$user->id;
        $identity = organization_identity::resolve($id);
        $places = organization_model::manager_places($id);
        $placeids = array_map('intval', array_column($places, 'id'));
        $caps = self::capabilities($id, $context);
        $eligible = $identity['source'] === 'assignment' && !$identity['conflicts']
            && in_array((int)$identity['staffplaceid'], $placeids, true) && accounts::is_business_account($id)
            && !empty($user->confirmed) && team_access::active_actor($id) && !$caps['admin'] && !$caps['hr'] && !$caps['executive'];
        return [$identity, $places, $caps, $eligible];
    }

    public static function audit(array $selected): array {
        global $CFG, $DB;
        $context = \context_system::instance();
        $catalog = people::position_map(structure::get(structure::NAME_STRUCTURE));
        $role = self::role_status($context);
        $rows = [];
        $found = [];
        foreach ($DB->get_records_select('user', 'deleted = 0 AND id > 1 AND mnethostid = :host',
                ['host' => $CFG->mnet_localhost_id], 'username ASC', 'id,username,confirmed,suspended') as $user) {
            $id = (int)$user->id;
            [$identity, $places, $caps, $eligible] = self::current($user, $context);
            $pos = $catalog[$identity['positionid']] ?? [];
            $ref = in_array($identity['positionid'], USTAR_RETAIL_REFERENCE, true);
            $requested = in_array($user->username, $selected, true);
            if ($requested) {
                $found[] = $user->username;
            }
            if (!$places && !$ref && !$requested && !$caps['viewteam'] && empty($pos['ishead'])) {
                continue;
            }
            $scoped = access_context::for_user($id);
            $brief = [];
            $managed = briefing::manager_departments($id);
            foreach (array_unique(array_column($places, 'departmentid')) as $department) {
                $template = briefing::template($department);
                $brief[$department] = [
                    'active_template' => !empty($template->active),
                    'editable_report' => isset($managed[$department])
                        && briefing::form($id, $department, briefing::report_week())['editable'],
                ];
            }
            $rows[] = [
                'username' => $user->username, 'userid' => $id,
                'retail_reference' => $ref, 'employment' => employment::resolve($id)['status'],
                'suspended' => (bool)$user->suspended, 'position' => $pos['name'] ?? '',
                'positionid' => $identity['positionid'], 'staffplaceid' => $identity['staffplaceid'],
                'identity_source' => $identity['source'], 'conflicts' => $identity['conflicts'],
                'manager_places' => array_map('intval', array_column($places, 'id')),
                'direct_system_role' => $role['id'] > 0 && $DB->record_exists('role_assignments', [
                    'roleid' => $role['id'], 'userid' => $id, 'contextid' => $context->id]),
                'capabilities' => $caps,
                'team_actions' => [
                    'staffing' => $caps['academy'] && $caps['viewteam'] && !empty(staffing_requests::manager_scope($id)['allowed']),
                    'retraining' => forced_retraining::can_manage($id),
                    'grade_approvals' => (bool)$places,
                ],
                'team_visible' => !empty($scoped['teamread']),
                'team_members' => count($scoped['scope']['userids'] ?? []),
                'briefing' => $brief,
                'can_grant_standard_role' => $eligible && $role['safe'] && (!$caps['academy'] || !$caps['viewteam']),
            ];
        }
        return ['mode' => 'audit', 'local_ustar' => (int)get_config('local_ustar', 'version'),
            'standard_role' => $role, 'missing_requested_logins' => array_values(array_diff($selected, $found)),
            'users' => $rows];
    }

    private static function role_status(\context_system $context): array {
        global $DB;
        $id = (int)$DB->get_field('role', 'id', ['shortname' => self::ROLE]);
        $grants = [];
        $unexpected = [];
        if ($id) {
            foreach ($DB->get_records('role_capabilities', ['roleid' => $id, 'permission' => CAP_ALLOW]) as $record) {
                if (!in_array($record->capability, self::ROLE_CAPS, true)) {
                    $unexpected[$record->capability] = $record->capability;
                }
                if ((int)$record->contextid === $context->id) {
                    $grants[] = $record->capability;
                }
            }
        }
        sort($grants);
        sort($unexpected);
        return ['id' => $id, 'shortname' => self::ROLE, 'system_grants' => $grants, 'extra_grants' => $unexpected,
            'safe' => !$unexpected && !array_diff(['local/ustar:use', 'local/ustar:viewteam'], $grants)];
    }

    public static function assign(array $selected): array {
        global $CFG, $DB, $USER;
        $context = \context_system::instance();
        if (!is_siteadmin($USER) || !$selected) {
            throw new \RuntimeException('CLI site administrator and explicit logins required.');
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('manager-workspace-roles', 10);
        if (!$lock) {
            throw new \RuntimeException('Manager role assignment is busy.');
        }
        try {
            $tx = $DB->start_delegated_transaction();
            $role = self::role_status($context);
            if (!$role['safe']) {
                throw new \RuntimeException('The existing USTAR Manager role does not match the standard grants.');
            }
            $changed = $unchanged = [];
            foreach ($selected as $login) {
                $user = $DB->get_record_sql('SELECT id, username, confirmed, suspended FROM {user}
                     WHERE username = :username AND mnethostid = :host AND deleted = 0 FOR UPDATE',
                    ['username' => $login, 'host' => $CFG->mnet_localhost_id], MUST_EXIST);
                $id = (int)$user->id;
                [, , $caps, $eligible] = self::current($user, $context);
                if (!$eligible) {
                    throw new \RuntimeException('No valid permanent management seat for ' . $login);
                }
                if ($caps['academy'] && $caps['viewteam']) {
                    $unchanged[] = $login;
                    continue;
                }
                if (!$DB->record_exists('role_assignments', [
                        'roleid' => $role['id'], 'userid' => $id, 'contextid' => $context->id])) {
                    role_assign($role['id'], $id, $context->id);
                }
                $effective = self::capabilities($id, $context);
                if (!$effective['academy'] || !$effective['viewteam'] || !access_context::for_user($id)['teamread']) {
                    throw new \RuntimeException('The manager permissions are still blocked for ' . $login);
                }
                people::log_action((int)$USER->id, $id, 'manager_role_granted', ['role' => self::ROLE, 'source' => 'owner_cli']);
                $changed[] = $login;
            }
            $tx->allow_commit();
            return ['granted' => $changed, 'already_has_access' => $unchanged];
        } catch (\Throwable $error) {
            if (isset($tx) && !$tx->is_disposed()) {
                $tx->rollback($error);
            }
            throw $error;
        } finally {
            $lock->release();
        }
    }
}

[$options, $unknown] = cli_get_params(['focus' => '', 'grant' => '']);
if ($unknown) {
    cli_error('Unknown options. Use --focus=<login> or --grant=<login1,login2>.');
}
$parse = static function(string $value): array {
    if ($value === '') {
        return [];
    }
    $logins = array_values(array_unique(array_map('trim', explode(',', $value))));
    if (!$logins || count($logins) > 100 || in_array('', $logins, true)) {
        throw new \RuntimeException('Provide up to 100 explicit logins.');
    }
    foreach ($logins as $login) {
        if (!preg_match('/\A[a-z0-9._@-]{1,100}\z/D', $login)) {
            throw new \RuntimeException('Invalid username.');
        }
    }
    return $logins;
};
\core\session\manager::set_user(get_admin());
try {
    if (!briefing::available()) {
        throw new \RuntimeException('The briefing workspace must be installed before auditing manager access.');
    }
    $selected = $parse((string)$options['focus']);
    $grant = $parse((string)$options['grant']);
    $result = $grant ? ['apply' => ustar_manager_workspace::assign($grant)] : [];
    echo json_encode($result + ustar_manager_workspace::audit(array_unique(array_merge($selected, $grant))),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (\Throwable $error) {
    cli_error($error->getMessage());
}
