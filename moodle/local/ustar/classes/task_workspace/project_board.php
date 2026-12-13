<?php
namespace local_ustar\task_workspace;

use local_ustar\workplace_color;

defined('MOODLE_INTERNAL') || die();

/** Project stages organize existing tasks independently of workflow status. */
final class project_board {
    public const MAX_STAGES = 10;
    private const DEFAULTS = [
        'todo' => ['title' => 'Запланировано', 'color' => 'neutral'],
        'doing' => ['title' => 'В работе', 'color' => 'blue'],
        'done' => ['title' => 'Завершено', 'color' => 'green'],
    ];

    public static function stages(\stdClass $project): array {
        return json_decode($project->boardjson ?? 'null', true, 32, JSON_THROW_ON_ERROR) ?: self::DEFAULTS;
    }

    /** Assumes the workspace query aliases t (task) and m (metadata). */
    public static function effective_stage_sql(): string {
        return "CASE WHEN m.projectstage <> 'auto' THEN m.projectstage
            WHEN t.status IN ('completed','cancelled') THEN 'done'
            WHEN t.status IN ('in_progress','in_review') THEN 'doing' ELSE 'todo' END";
    }

    public static function can_move(\stdClass $project, array $task, int $actor): bool {
        return $project->status === 'active' && !\local_ustar\view_as::active()
            && (projects::can_edit($project, $actor) || $task['assigneeid'] === $actor || $task['assignerid'] === $actor);
    }

    public static function configure(int $actor, int $id, int $revision, string $action, string $stage,
            string $title, string $color): void {
        global $DB;
        service::actor($actor);
        $lock = service::lock('workplace-project:' . $id);
        try {
            $project = self::current($id, $actor, $revision);
            if (!projects::can_edit($project, $actor) || $project->status !== 'active') {
                service::deny();
            }
            $stages = self::stages($project);
            $remove = false;
            if ($action === 'project_stage_add' || $action === 'project_stage_edit') {
                $title = trim($title);
                if ($title === '' || \core_text::strlen($title) > 60) {
                    throw new \invalid_parameter_exception('Введите название колонки до 60 символов.');
                }
                if ($action === 'project_stage_add' && count($stages) < self::MAX_STAGES) {
                    $stage = 'c' . bin2hex(random_bytes(6));
                } else if ($action !== 'project_stage_edit' || !isset($stages[$stage])) {
                    throw new \invalid_parameter_exception('Колонка недоступна или превышен лимит.');
                }
                $stages[$stage] = ['title' => $title, 'color' => workplace_color::get($color)];
            } else if (isset($stages[$stage])) {
                switch ($action) {
                    case 'project_stage_left':
                    case 'project_stage_right':
                        $keys = array_keys($stages);
                        $index = array_search($stage, $keys, true);
                        $target = $index + ($action === 'project_stage_left' ? -1 : 1);
                        if (!isset($keys[$target])) {
                            return;
                        }
                        [$keys[$index], $keys[$target]] = [$keys[$target], $keys[$index]];
                        $stages = array_replace(array_fill_keys($keys, []), $stages);
                        break;
                    case 'project_stage_remove':
                        if (isset(self::DEFAULTS[$stage])) {
                            throw new \invalid_parameter_exception('Базовую колонку можно переименовать или переместить.');
                        }
                        unset($stages[$stage]);
                        $remove = true;
                        break;
                    default:
                        throw new \invalid_parameter_exception('Неизвестное изменение доски.');
                }
            } else {
                throw new \invalid_parameter_exception('Колонка недоступна.');
            }
            $tx = $DB->start_delegated_transaction();
            if ($remove) {
                $DB->set_field('local_ustar_task_meta', 'projectstage', 'todo', ['projectid' => $id, 'projectstage' => $stage]);
            }
            $DB->update_record(projects::TABLE, (object)['id' => $id, 'revision' => $revision + 1,
                'boardjson' => service::json($stages), 'timemodified' => time()]);
            $tx->allow_commit();
        } finally {
            $lock->release();
        }
    }

    public static function move(int $actor, int $id, int $revision, int $taskid, int $version, string $stage): void {
        global $DB;
        service::actor($actor);
        $tasklock = service::lock('learning-task:' . $taskid);
        $projectlock = null;
        try {
            $projectlock = service::lock('workplace-project:' . $id);
            $project = self::current($id, $actor, $revision);
            $task = $DB->get_record('local_ustar_learning_tasks', ['id' => $taskid], '*', MUST_EXIST);
            $meta = service::meta($taskid);
            if (!$meta || (int)$meta->projectid !== $id || $task->archivedat || !service::can_view_record($task, $actor)
                    || !self::can_move($project, ['assigneeid' => (int)$task->assigneeid, 'assignerid' => (int)$task->assignerid], $actor)) {
                service::deny();
            }
            if (!isset(self::stages($project)[$stage]) || (int)$task->version !== $version) {
                throw new \invalid_parameter_exception('Данные доски или задачи изменились. Обновите страницу.');
            }
            if ($meta->projectstage === $stage) {
                return;
            }
            $tx = $DB->start_delegated_transaction();
            $DB->set_field('local_ustar_task_meta', 'projectstage', $stage, ['id' => $meta->id]);
            $DB->update_record('local_ustar_learning_tasks', (object)['id' => $taskid,
                'version' => $version + 1, 'timemodified' => time()]);
            service::event($taskid, $actor, 'project_stage_changed', ['project' => $id, 'from' => $meta->projectstage, 'to' => $stage]);
            $tx->allow_commit();
        } finally {
            $projectlock?->release();
            $tasklock->release();
        }
    }

    private static function current(int $id, int $actor, int $revision): \stdClass {
        $project = projects::get($id, $actor);
        if ((int)$project->revision !== $revision) {
            throw new \invalid_parameter_exception('Доска проекта изменилась. Обновите страницу.');
        }
        return $project;
    }
}
