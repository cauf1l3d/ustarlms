<?php
namespace local_ustar\task_workspace;

use local_ustar\{learning_tasks, team_access};

defined('MOODLE_INTERNAL') || die();

/** Explicit collaborators receive access to the task, with separate execution and observation roles. */
final class task_people {
    public const TABLE = 'local_ustar_task_people';

    public static function validate(int $actor, array $assignees, array $input): array {
        $people = [];
        foreach (['observer', 'coworker'] as $role) {
            foreach (array_unique(array_map('intval', $input[$role . 'ids'] ?? [])) as $id) {
                if (in_array($id, $assignees, true)) {
                    continue;
                }
                if ($id !== $actor && !learning_tasks::can_assign($actor, $id)) {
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
                \local_ustar\workflow_notifications::enqueue($userid, 'task_assigned',
                    $role === 'coworker' ? 'Вы соисполнитель задачи' : 'Вы наблюдатель задачи',
                    $title, '/local/ustar/tasks.php?taskid=' . $task, 'task-participant:' . $task . ':' . $userid);
            }
        }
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
