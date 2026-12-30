<?php
namespace local_ustar;

use local_ustar\task_workspace\{service, calendar, task_people};

defined('MOODLE_INTERNAL') || die();

/** Exceptional replacement. Never changes the author or recipient of earlier work. */
final class departure_tasks {
    private static function guard(int $actor): void {
        global $USER;
        if ($actor < 2 || (int)$USER->id !== $actor || !is_siteadmin($actor)) {
            service::deny();
        }
        service::actor($actor);
    }

    private static function route(\stdClass $t, int $actor): string {
        global $DB;
        if ($t->privacy !== 'assigned' || $t->tasktype !== 'assigned' || !empty($t->archivedat)
                || !in_array($t->status, ['assigned', 'in_progress', 'in_review'], true)
                || !service::can_view_record($t, $actor)) {
            service::deny();
        }
        $old = (int)$t->assigneeid;
        if (!$DB->record_exists('user', ['id' => $old, 'suspended' => 1, 'deleted' => 0])
                || !accounts::is_business_account($old)
                || employment::resolve($old)['status'] !== employment::TERMINATED) {
            service::deny();
        }
        if ($t->status === 'in_review') {
            return 'На проверке. Авторство отчёта сохранено.';
        }
        $m = service::meta((int)$t->id);
        if (!$m || $m->kind !== 'task' || !empty($t->relatedid) || !empty($t->relatedtype)
                || !empty($m->parentid) || !empty($m->projectid) || !empty($m->peerassignment)
                || !empty($m->templateversionid) || !empty($m->submittedat)
                || !in_array(trim((string)($m->checklistjson ?? '')), ['', '[]'], true)
                || !service::assignment_can_change((int)$t->id, $m)
                || $DB->record_exists(task_people::TABLE, ['taskid' => $t->id])
                || $DB->record_exists('local_ustar_task_meta', ['parentid' => $t->id])) {
            return 'Нужна отдельная проверка связей, участников или отчётов.';
        }
        return '';
    }

    public static function queue(int $id, int $actor): array {
        global $DB;
        self::guard($actor);
        $tasks = $DB->get_records_select('local_ustar_learning_tasks',
            "assigneeid = :uid AND privacy = 'assigned' AND tasktype = 'assigned' AND archivedat = 0
             AND status IN ('assigned','in_progress','in_review')",
            ['uid' => $id], 'id ASC');
        $rows = [];
        foreach ($tasks as $task) {
            if (!service::can_view_record($task, $actor)) {
                continue;
            }
            $reason = self::route($task, $actor);
            $rows[] = ['id' => $task->id, 'title' => $task->title, 'version' => $task->version,
                'url' => (new \moodle_url('/local/ustar/tasks.php', ['taskid' => $task->id]))->out(false),
                'reason' => $reason, 'allowed' => $reason === ''];
        }
        if (!$rows) {
            return [];
        }
        $ids = array_filter(learning_tasks::assignment_recipients($actor),
            static fn($uid) => learning_tasks::can_assign($actor, $uid));
        $names = service::names($ids);
        asort($names);
        $options = [];
        foreach ($names as $uid => $name) {
            $options[] = ['uid' => $uid, 'name' => $name];
        }
        return ['rows' => $rows, 'recipients' => $options, 'zone' => service::policy_for($actor)['timezone']];
    }

    public static function replace(int $actor, int $old, int $id, int $version, int $recipient,
            string $title, string $description, string $date, string $clock): int {
        global $DB;
        self::guard($actor);
        if ($recipient <= 1 || $recipient === $old || $recipient === $actor || $version < 1
                || trim($title) === '' || trim($description) === '') {
            throw new \invalid_parameter_exception('Проверьте исполнителя и поручение.');
        }
        $lock = service::lock('learning-task:' . $id);
        try {
            $tx = $DB->start_delegated_transaction();
            try {
                $task = $DB->get_record_sql('SELECT * FROM {local_ustar_learning_tasks} WHERE id=:id FOR UPDATE',
                    ['id' => $id], MUST_EXIST);
                foreach ([min($old, $recipient), max($old, $recipient)] as $uid) {
                    $DB->get_record_sql('SELECT id FROM {user} WHERE id=:uid FOR UPDATE', ['uid' => $uid], MUST_EXIST);
                }
                self::guard($actor);
                if ((int)$task->assigneeid !== $old || (int)$task->version !== $version
                        || self::route($task, $actor) !== '' || !learning_tasks::can_assign($actor, $recipient)) {
                    service::deny();
                }
                $policy = service::policy_for($actor);
                if (calendar::timestamp($date, $clock, $policy['timezone']) <= time()) {
                    throw new \invalid_parameter_exception('Нужен новый срок в будущем.');
                }
                $meta = service::meta($id);
                $new = service::create($actor, $recipient, compact('title', 'description', 'date', 'clock', 'policy')
                    + ['kind' => 'task', 'kpiweight' => (int)$meta->kpiweight, 'requirephoto' => (int)$meta->requirephoto]);
                if ($new <= 0 || $new === $id) {
                    throw new \coding_exception('Missing successor task');
                }
                $task->status = 'cancelled';
                $task->cancelledat = $task->timemodified = time();
                $task->version++;
                $DB->update_record('local_ustar_learning_tasks', $task);
                service::after_transition($task, 'cancel', $actor);
                service::event($id, $actor, 'task_cancelled', ['comment' => 'Создано новое поручение после увольнения.']);
                people::log_action($actor, $old, 'departure_replacement',
                    ['original' => $id, 'version' => $version, 'successor' => $new, 'recipient' => $recipient]);
                $tx->allow_commit();
                return $new;
            } catch (\Throwable $e) {
                $tx->rollback($e);
                throw $e;
            }
        } finally {
            $lock->release();
        }
    }
}
