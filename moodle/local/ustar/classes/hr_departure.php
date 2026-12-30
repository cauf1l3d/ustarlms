<?php
namespace local_ustar;

defined('MOODLE_INTERNAL') || die();

/** One transition, called inside the HR or staffing transaction. */
final class hr_departure {
    private static function guard(int $id, int $actor): void {
        global $USER;
        view_as::assert_writable();
        $ctx = \context_system::instance();
        require_capability('local/ustar:hrmanage', $ctx);
        if ($actor <= 0 || $actor !== (int)$USER->id || $actor === $id
                || !accounts::is_business_account($id) || is_siteadmin($id)
                || has_capability('local/ustar:admin', $ctx, $id)) {
            throw new \required_capability_exception($ctx, 'local/ustar:hrmanage', 'nopermissions', '');
        }
    }

    public static function historical(\stdClass $user, array $state): bool {
        return empty($user->deleted) && !empty($user->suspended)
            && $state['status'] === employment::SUSPENDED && ($state['source'] ?? '') === 'hr_update';
    }

    private static function plan(\stdClass $user, int $actor): array {
        global $DB;
        $id = (int)$user->id;
        $state = employment::resolve($id);
        $historical = self::historical($user, $state);
        if (!$historical && ($user->deleted || $user->suspended || $state['status'] !== employment::ACTIVE)) {
            throw new \invalid_parameter_exception('Проверьте кадровый статус сотрудника.');
        }
        $rows = $DB->get_records('local_ustar_assignments',
            ['userid' => $id, 'status' => 'active'], 'id ASC');
        $now = time();
        $current = [];
        $future = 0;
        foreach ($rows as $row) {
            if ((int)$row->effectivefrom > $now) {
                $future++;
            } else if (empty($row->effectiveto) || (int)$row->effectiveto > $now) {
                $current[] = $row;
            }
        }
        if ($historical && (count($current) !== 1 || $current[0]->assignmenttype !== 'primary'
                || !empty($current[0]->autorenew))) {
            return ['manual' => true];
        }
        $tasks = $DB->get_records_select('local_ustar_learning_tasks',
            "assigneeid = :uid AND privacy = 'assigned' AND archivedat = 0
             AND status IN ('assigned','in_progress','in_review')",
            ['uid' => $id], 'id ASC', 'id,status,version,timemodified');
        $review = count(array_filter($tasks, static fn($t) => $t->status === 'in_review'));
        $revision = hash('sha256', json_encode([$actor, $id, $user->timemodified, $state,
            $rows, $current, $tasks], JSON_THROW_ON_ERROR));
        return ['historical' => $historical, 'places' => count($current), 'future' => $future,
            'work' => count($tasks) - $review, 'review' => $review, 'revision' => $revision];
    }

    public static function preview(int $id, int $actor): array {
        global $DB;
        self::guard($id, $actor);
        return self::plan($DB->get_record('user', ['id' => $id], '*', MUST_EXIST), $actor);
    }

    public static function confirm(int $id, int $actor, string $revision): void {
        global $DB;
        $tx = $DB->start_delegated_transaction();
        try {
            self::finish($id, $actor, $revision);
            $tx->allow_commit();
        } catch (\Throwable $e) {
            $tx->rollback($e);
        }
    }

    /** Null revision only for an already authorised, locked staffing approval. */
    public static function finish(int $id, int $actor, ?string $revision): void {
        global $CFG, $DB;
        if (!$DB->is_transaction_started()) {
            throw new \coding_exception('Missing HR transaction');
        }
        self::guard($id, $actor);
        $user = $DB->get_record_sql('SELECT * FROM {user} WHERE id=:uid AND deleted=0 FOR UPDATE',
            ['uid' => $id], MUST_EXIST);
        self::guard($id, $actor);
        if ($user->suspended && employment::resolve($id)['status'] === employment::TERMINATED) {
            if ($revision !== null) {
                return;
            }
            throw new \invalid_parameter_exception('Увольнение уже выполнено. Проверьте заявку.');
        }
        if ($revision !== null && $DB->record_exists('local_ustar_staff_requests', [
                'employeeid' => $id, 'requesttype' => staffing_requests::TYPE_TERMINATE,
                'status' => staffing_requests::STATUS_PENDING])) {
            throw new \invalid_parameter_exception('Завершите открытую кадровую заявку.');
        }
        $plan = self::plan($user, $actor);
        if (!empty($plan['manual']) || ($plan['historical'] && $revision === null) || $plan['future'] || ($revision !== null && !hash_equals($plan['revision'], $revision))) {
            throw new \invalid_parameter_exception('Обновите карточку и проверьте будущие назначения.');
        }
        require_once($CFG->dirroot . '/user/lib.php');
        if (!$plan['historical']) {
            user_update_user((object)['id' => $id, 'suspended' => 1], false, false);
        }
        $source = $revision === null ? 'staffing_termination' : 'hr_termination';
        if ($plan['historical']) {
            $source = 'hr_reconciliation';
        }
        employment::set_status($id, employment::TERMINATED, $actor, $source);
        organization_model::end_user_assignments($id, $source);
        people::set_position_id($id, '');
        if (organization_model::active_assignments($id)
                || ($plan['historical'] && $DB->record_exists('local_ustar_assignments',
                    ['userid' => $id, 'status' => 'active', 'assignmenttype' => 'primary']))) {
            throw new \invalid_parameter_exception('Остались действующие назначения.');
        }
        $job = new \local_ustar\task\revoke_departure();
        $job->set_component('local_ustar');
        $job->set_custom_data(['target' => $id, 'actor' => $actor]);
        if (!\core\task\manager::queue_adhoc_task($job)) {
            throw new \RuntimeException('departure_queue_failed');
        }
        $plan['revocation'] = 'queued';
        unset($plan['revision']);
        people::log_action($actor, $id, 'departure_impact', $plan + ['source' => $source]);
    }
}
