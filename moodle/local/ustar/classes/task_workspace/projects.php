<?php
namespace local_ustar\task_workspace;

use local_ustar\{learning_tasks, team_access, workplace_color};

defined('MOODLE_INTERNAL') || die();

/** Project membership groups existing tasks and never grants access to private notes. */
final class projects {
    public const TABLE = 'local_ustar_projects';
    public const MEMBERS = 'local_ustar_project_members';
    public const STATUSES = ['active' => 'В работе', 'completed' => 'Завершён', 'archived' => 'В архиве'];

    public static function list(int $actor, string $status = '', int $offset = 0, int $limit = 50, string $color = '',
            bool $colorsort = false): array {
        global $DB;
        if (!team_access::active_actor($actor)) {
            return [];
        }
        $where = 'WHERE (p.ownerid = :owner OR EXISTS (SELECT 1 FROM {local_ustar_project_members} pm
            WHERE pm.projectid = p.id AND pm.userid = :member))';
        $params = ['owner' => $actor, 'member' => $actor];
        if ($status !== '') {
            $where .= ' AND p.status = :status';
            $params['status'] = $status;
        }
        if (workplace_color::filter($color) !== '') {
            $where .= ' AND p.labelcolor = :labelcolor';
            $params['labelcolor'] = $color;
        }
        $order = ($colorsort ? 'p.labelcolor, ' : '') . 'p.title, p.id';
        return $DB->get_records_sql("SELECT p.* FROM {local_ustar_projects} p $where
            ORDER BY $order", $params, max(0, $offset), $limit);
    }

    public static function get(int $id, int $actor): \stdClass {
        global $DB;
        if (!team_access::active_actor($actor)) {
            service::deny();
        }
        $row = $DB->get_record_sql('SELECT p.*, pm.role AS memberrole FROM {local_ustar_projects} p
            LEFT JOIN {local_ustar_project_members} pm ON pm.projectid = p.id AND pm.userid = :member
            WHERE p.id = :id AND (p.ownerid = :owner OR pm.id IS NOT NULL)',
            ['id' => $id, 'member' => $actor, 'owner' => $actor]);
        if (!$row) {
            service::deny();
        }
        return $row;
    }

    public static function roster(\stdClass $project): array {
        global $DB;
        $roles = $DB->get_records_menu(self::MEMBERS, ['projectid' => $project->id], 'userid', 'userid,role');
        return [(int)$project->ownerid => 'owner'] + $roles;
    }

    public static function can_edit(\stdClass $project, int $actor): bool {
        return (int)$project->ownerid === $actor || ($project->memberrole ?? '') === 'moderator';
    }

    public static function assert_assignment(int $projectid, int $actor, array $userids): void {
        if (!$projectid) {
            return;
        }
        $project = self::get($projectid, $actor);
        if ($project->status !== 'active' || array_diff($userids, array_keys(self::roster($project)))) {
            throw new \invalid_parameter_exception('Для задачи выберите активный проект и его участников.');
        }
    }

    public static function save(int $actor, int $id, int $revision, array $input, array $members, array $moderators): int {
        global $DB;
        service::actor($actor);
        if (!$id && !service::can_manage($actor)) {
            service::deny();
        }
        $title = trim($input['title']);
        $description = trim($input['description']);
        $status = $input['status'];
        $start = $input['startdate'];
        $end = $input['enddate'];
        if ($title === '' || \core_text::strlen($title) > 160 || \core_text::strlen($description) > 10000
                || !isset(self::STATUSES[$status]) || ($start && $end && $start > $end)) {
            throw new \invalid_parameter_exception('Проверьте название, описание и период проекта.');
        }
        foreach (array_filter([$start, $end]) as $date) {
            calendar::timestamp($date, '00:00', 'Europe/Moscow');
        }
        $lock = service::lock('workplace-project:' . ($id ?: 'new:' . $actor));
        try {
            $project = $id ? self::get($id, $actor) : null;
            if ($project && !self::can_edit($project, $actor)) {
                service::deny();
            }
            if ($project && (int)$project->revision !== $revision) {
                throw new \moodle_exception('Проект изменился. Откройте актуальную версию проекта.');
            }
            $roster = [];
            $owner = !$project || (int)$project->ownerid === $actor;
            // Under the project lock, compare final roles, including dual selections.
            $existing = $owner && $project
                ? $DB->get_records(self::MEMBERS, ['projectid' => $id], '', 'userid,id,role') : [];
            if ($owner) {
                foreach (['member' => $members, 'moderator' => $moderators] as $role => $ids) {
                    foreach (array_unique(array_map('intval', $ids)) as $userid) {
                        if ($userid === $actor) {
                            continue;
                        }
                        $roster[$userid] = $role;
                    }
                }
                if (count($roster) > 100) {
                    throw new \invalid_parameter_exception('В проект можно добавить до 100 участников.');
                }
            }
            foreach ($roster as $userid => $role) {
                if (($existing[$userid]->role ?? null) !== $role && !learning_tasks::can_assign($actor, $userid)) {
                    service::deny();
                }
            }
            if (!$owner && $status !== $project->status) {
                service::deny();
            }
            $record = (object)['title' => $title, 'description' => $description, 'status' => $status,
                'startdate' => $start, 'enddate' => $end, 'revision' => $revision + 1, 'timemodified' => time(),
                'labelcolor' => workplace_color::get($input['labelcolor'] ?? $project->labelcolor ?? null)];
            $transaction = $DB->start_delegated_transaction();
            if ($project) {
                $record->id = $id;
                $DB->update_record(self::TABLE, $record);
            } else {
                $record->ownerid = $actor;
                $record->timecreated = $record->timemodified;
                $record->revision = 1;
                $id = $DB->insert_record(self::TABLE, $record);
            }
            if ($owner) {
                foreach ($existing as $userid => $member) {
                    if (!isset($roster[$userid])) {
                        $DB->delete_records(self::MEMBERS, ['id' => $member->id]);
                    } else if ($member->role !== $roster[$userid]) {
                        $DB->set_field(self::MEMBERS, 'role', $roster[$userid], ['id' => $member->id]);
                    }
                }
                foreach (array_diff_key($roster, $existing) as $userid => $role) {
                    $DB->insert_record(self::MEMBERS, (object)['projectid' => $id, 'userid' => $userid, 'role' => $role]);
                }
            }
            $transaction->allow_commit();
            return $id;
        } finally {
            $lock->release();
        }
    }
}
