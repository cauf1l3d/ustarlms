<?php
namespace local_ustar\task_workspace;

use local_ustar\{learning_tasks, team_access};

defined('MOODLE_INTERNAL') || die();

/** Explicit collaborators receive access to the task, with separate execution and observation roles. */
final class task_people {
    public const TABLE = 'local_ustar_task_people';
    private const CHECKLIST = 'checklist';

    public static function validate(int $actor, array $assignees, array $input, bool $peer = false): array {
        $people = [];
        foreach (['observer', 'coworker'] as $role) {
            foreach (array_unique(array_map('intval', $input[$role . 'ids'] ?? [])) as $id) {
                if (in_array($id, $assignees, true)) {
                    continue;
                }
                if ($id !== $actor && !self::eligible($actor, $id, $peer)) {
                    service::deny();
                }
                $people[$id] = $role;
            }
        }
        if (count($people) > 30) {
            throw new \invalid_parameter_exception('Выберите до 30 соисполнителей и наблюдателей.');
        }
        return $people;
    }

    public static function insert(int $task, array $people, string $title): void {
        global $DB;
        if ($people) {
            $records = [];
            foreach ($people as $userid => $role) {
                $records[] = (object)['taskid' => $task, 'userid' => $userid, 'role' => $role];
            }
            $DB->insert_records(self::TABLE, $records);
            foreach ($people as $userid => $role) {
                $subject = match ($role) {
                    'coworker' => 'Вы соисполнитель задачи',
                    self::CHECKLIST => 'Вам назначена роль в чек-листе',
                    default => 'Вы наблюдатель задачи',
                };
                \local_ustar\workflow_notifications::enqueue($userid, 'task_assigned',
                    $subject, $title, '/local/ustar/tasks.php?taskid=' . $task, 'task-participant:' . $task . ':' . $userid);
            }
        }
    }

    private static function eligible(int $actor, int $userid, bool $peer): bool {
        return $peer ? service::can_pick_peer($actor, $userid) : learning_tasks::can_assign($actor, $userid);
    }

    public static function validate_checklist(int $actor, array $users, bool $peer = false): void {
        foreach ($users as $id) {
            if ($id !== $actor && !self::eligible($actor, $id, $peer)) {
                service::deny();
            }
        }
    }

    /** Reconcile only the task visibility granted by checklist items. Explicit task roles keep precedence. */
    public static function sync_checklist(int $taskid, int $assigneeid, int $assignerid, string $title, array $users): void {
        global $DB;
        $wanted = array_values(array_diff($users, [$assigneeid, $assignerid]));
        $current = $DB->get_records_menu(self::TABLE, ['taskid' => $taskid], '', 'userid,role');
        foreach (array_diff(array_keys($current, self::CHECKLIST, true), $wanted) as $userid) {
            $DB->delete_records(self::TABLE, ['taskid' => $taskid, 'userid' => $userid, 'role' => self::CHECKLIST]);
        }
        self::insert($taskid, array_fill_keys(array_diff($wanted, array_keys($current)), self::CHECKLIST), $title);
    }

    public static function has(int $task, int $actor, string $role = ''): bool {
        global $DB;
        $conditions = ['taskid' => $task, 'userid' => $actor];
        if ($role !== '') {
            $conditions['role'] = $role;
        }
        return $DB->record_exists(self::TABLE, $conditions);
    }

    public static function can_execute(\stdClass $task, int $actor): bool {
        return (int)$task->assigneeid === $actor || (team_access::active_actor($actor)
            && self::has((int)$task->id, $actor, 'coworker'));
    }
}
