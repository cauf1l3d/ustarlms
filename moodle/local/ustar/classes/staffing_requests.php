<?php
namespace local_ustar;

defined('MOODLE_INTERNAL') || die();

/**
 * Staffing request workflow: department head -> HRD -> execution.
 */
final class staffing_requests {
    public const TYPE_HIRE = 'hire';
    public const TYPE_TERMINATE = 'terminate';
    public const TYPE_REGISTRATION = 'registration';

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    /**
     * Department scope of a position-derived head.
     */
    public static function manager_scope(int $userid): array {
        if (team_access::active_actor($userid) && has_capability('local/ustar:requeststaff', \context_system::instance(), $userid)) {
            $scope = access_context::scope($userid);
            $st = structure::get(structure::NAME_STRUCTURE);
            $scope['positions'] = array_map(static fn($p) => ['id'=>(string)$p['id'], 'name'=>(string)$p['name']], array_values($st['positions'] ?? []));
            $scope['employees'] = [];
            foreach ($scope['userids'] ?? [] as $id) {
                if ((int)$id === $userid || is_siteadmin((int)$id)) { continue; }
                $person = org::person((int)$id);
                $scope['employees'][] = $person;
            }
            return $scope;
        }
        return organization_model::manager_scope($userid);
    }

    /**
     * Only positions which the canonical staffing model can assign at approval.
     * A delegated requeststaff scope may be broader than the active staff places.
     */
    public static function hire_positions(int $actorid, array $positions): array {
        $canonical = organization_model::manager_scope($actorid);
        if (empty($canonical['allowed'])) {
            return [];
        }
        $ids = array_column($canonical['positions'] ?? [], 'id');
        return array_values(array_filter($positions, static fn($position) =>
            in_array((string)$position['id'], $ids, true)));
    }

    private static function assert_hire_position(int $actorid, string $positionid): void {
        if (!self::hire_positions($actorid, [['id' => $positionid]])) {
            throw new \invalid_parameter_exception(
                'Для этой должности нет доступного штатного места в управленческом контуре инициатора. '
                . 'Заявку должен создать действующий руководитель соответствующего штатного места.');
        }
    }

    private static function require_manager(int $actorid): array {
        self::assert_actor($actorid);
        $context = \context_system::instance();
        require_capability('local/ustar:viewteam', $context);
        $scope = self::manager_scope($actorid);
        if (empty($scope['allowed'])) {
            throw new \required_capability_exception(
                $context,
                'local/ustar:viewteam',
                'nopermissions',
                ''
            );
        }
        return $scope;
    }

    private static function assert_actor(int $actorid): void {
        global $USER;
        if ((int)$USER->id !== $actorid || !team_access::active_actor($actorid)) {
            throw new \invalid_parameter_exception('Кадровое действие требует действующего текущего пользователя');
        }
        view_as::assert_writable();
    }

    /**
     * A decision currently executes immediately. A planned hire may start on
     * its requested day; termination must wait until the last working day has
     * ended. Interpret the date in the requester's timezone, which was used by
     * the date picker when the request was created.
     */
    private static function execution_window_open(\stdClass $request, ?\stdClass $requester = null,
            ?int $now = null): bool {
        global $DB;
        if (!in_array((string)$request->requesttype, [self::TYPE_HIRE, self::TYPE_TERMINATE], true)) {
            return true;
        }
        $requester = $requester ?: $DB->get_record('user',
            ['id' => (int)$request->requestedby, 'deleted' => 0], 'id,timezone');
        if (!$requester || (int)$request->requesteddate <= 0) {
            return false;
        }
        $timezone = (string)$requester->timezone;
        $requestedday = userdate((int)$request->requesteddate, '%Y-%m-%d', $timezone, false);
        $today = userdate($now ?? time(), '%Y-%m-%d', $timezone, false);
        return (string)$request->requesttype === self::TYPE_HIRE
            ? $requestedday <= $today : $requestedday < $today;
    }

    public static function create_hire(int $actorid, array $input): int {
        global $DB;

        $scope = self::require_manager($actorid);
        $positionid = clean_param(trim((string)($input['positionid'] ?? '')), PARAM_ALPHANUMEXT);
        $firstname = clean_param(trim((string)($input['firstname'] ?? '')), PARAM_NOTAGS);
        $lastname = clean_param(trim((string)($input['lastname'] ?? '')), PARAM_NOTAGS);
        $comment = clean_param(trim((string)($input['comment'] ?? '')), PARAM_TEXT);
        $requesteddate = (int)($input['requesteddate'] ?? 0);

        if ($firstname === '' || $lastname === '' || $positionid === '' || $requesteddate <= 0) {
            throw new \invalid_parameter_exception('Заполните ФИО, должность и дату выхода');
        }

        $allowed = array_column($scope['positions'], 'id');
        if (!in_array($positionid, $allowed, true)) {
            throw new \invalid_parameter_exception('Должность должна находиться в вашем управленческом контуре');
        }

        self::assert_hire_position($actorid, $positionid);

        $structure = structure::get(structure::NAME_STRUCTURE);
        $positions = people::position_map($structure);
        $selectedposition = $positions[$positionid] ?? null;
        if (!$selectedposition) {
            throw new \invalid_parameter_exception('Должность не найдена');
        }
        $departmentid = (string)($selectedposition['department'] ?? '');
        if ($departmentid === '') {
            throw new \invalid_parameter_exception('У должности не определено подразделение');
        }

        $now = time();
        $request = (object)[
            'requesttype' => self::TYPE_HIRE,
            'departmentid' => $departmentid,
            'positionid' => $positionid,
            'employeeid' => null,
            'firstname' => $firstname,
            'lastname' => $lastname,
            'requesteddate' => $requesteddate,
            'comment' => $comment !== '' ? $comment : null,
            'reason' => null,
            'status' => self::STATUS_PENDING,
            'requestedby' => $actorid,
            'reviewedby' => null,
            'reviewcomment' => null,
            'createduserid' => null,
            'timecreated' => $now,
            'timemodified' => $now,
            'reviewedat' => null,
        ];

        $id = (int)$DB->insert_record('local_ustar_staff_requests', $request);
        people::log_action($actorid, null, 'staffing_hire_requested', [
            'requestid' => $id,
            'departmentid' => $departmentid,
            'positionid' => $positionid,
            'requesteddate' => $requesteddate,
        ]);
        return $id;
    }

    public static function create_termination(int $actorid, array $input): int {
        global $DB;

        $scope = self::require_manager($actorid);
        $employeeid = (int)($input['employeeid'] ?? 0);
        $reason = clean_param(trim((string)($input['reason'] ?? '')), PARAM_TEXT);
        $comment = clean_param(trim((string)($input['comment'] ?? '')), PARAM_TEXT);
        $requesteddate = (int)($input['requesteddate'] ?? 0);

        if ($employeeid <= 0 || $requesteddate <= 0 || $reason === '') {
            throw new \invalid_parameter_exception('Выберите сотрудника, дату и укажите причину');
        }
        if ($employeeid === $actorid) {
            throw new \invalid_parameter_exception('Нельзя создать заявку на увольнение самого себя');
        }

        $employee = $DB->get_record('user', ['id' => $employeeid, 'deleted' => 0], '*', MUST_EXIST);
        if (is_siteadmin($employee) || has_capability('local/ustar:admin', \context_system::instance(), $employeeid)) {
            throw new \required_capability_exception(
                \context_system::instance(),
                'local/ustar:viewteam',
                'nopermissions',
                ''
            );
        }

        $allowedusers = array_map('intval', $scope['userids'] ?? []);
        if (!in_array($employeeid, $allowedusers, true)) {
            throw new \invalid_parameter_exception('Можно подавать заявку только на сотрудника своего управленческого контура');
        }

        $structure = structure::get(structure::NAME_STRUCTURE);
        $positions = people::position_map($structure);
        $positionid = people::position_id($employeeid);
        $position = $positions[$positionid] ?? null;
        if (!$position) {
            throw new \invalid_parameter_exception('Должность сотрудника не найдена');
        }
        $departmentid = (string)($position['department'] ?? '');

        $now = time();
        $request = (object)[
            'requesttype' => self::TYPE_TERMINATE,
            'departmentid' => $departmentid,
            'positionid' => $positionid,
            'employeeid' => $employeeid,
            'firstname' => (string)$employee->firstname,
            'lastname' => (string)$employee->lastname,
            'requesteddate' => $requesteddate,
            'comment' => $comment !== '' ? $comment : null,
            'reason' => $reason,
            'status' => self::STATUS_PENDING,
            'requestedby' => $actorid,
            'reviewedby' => null,
            'reviewcomment' => null,
            'createduserid' => null,
            'timecreated' => $now,
            'timemodified' => $now,
            'reviewedat' => null,
        ];

        $id = (int)$DB->insert_record('local_ustar_staff_requests', $request);
        people::log_action($actorid, $employeeid, 'staffing_termination_requested', [
            'requestid' => $id,
            'departmentid' => $departmentid,
            'positionid' => $positionid,
            'requesteddate' => $requesteddate,
            'reason' => $reason,
        ]);
        return $id;
    }

    /**
     * Approve/reject a pending request. Hire credentials are accepted only in-memory
     * during HR approval and are never persisted in the request table.
     */
    public static function review(int $requestid, string $decision, int $actorid, array $input = []): array {
        self::assert_actor($actorid);
        global $DB, $CFG;

        if (!in_array($decision, [self::STATUS_APPROVED, self::STATUS_REJECTED], true)) {
            throw new \invalid_parameter_exception('Неизвестное решение');
        }

        view_as::assert_writable();
        global $USER;
        if ($actorid !== (int)$USER->id) { throw new \invalid_parameter_exception('Неверный автор решения'); }
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('staffing-review', 10);
        if (!$lock) { throw new \moodle_exception('Кадровая операция уже выполняется. Повторите попытку.'); }
        $registrationlock = null;
        try {
        $requeststub = $DB->get_record('local_ustar_staff_requests', ['id' => $requestid],
            'id,requesttype,employeeid', MUST_EXIST);
        if ((string)$requeststub->requesttype === self::TYPE_REGISTRATION) {
            $registrationlock = \core\lock\lock_config::get_lock_factory('local_ustar')
                ->get_lock('registration-request-' . (int)$requeststub->employeeid, 10);
            if (!$registrationlock) {
                throw new \moodle_exception('Заявка на регистрацию изменяется. Повторите решение.');
            }
        }
        $transaction = $DB->start_delegated_transaction();
        try {
        // Keep serialization through a possible outer channel receipt transaction.
        $request = $DB->get_record_sql('SELECT * FROM {local_ustar_staff_requests} WHERE id=:id FOR UPDATE',
            ['id' => $requestid], MUST_EXIST);
        if ((string)$request->requesttype === self::TYPE_REGISTRATION) {
            require_capability('local/ustar:approveregistration', \context_system::instance());
            require_capability('local/ustar:hrmanage', \context_system::instance());
        } else {
            require_capability('local/ustar:hrmanage', \context_system::instance());
        }
        if ((string)$request->status !== self::STATUS_PENDING) {
            if ((string)$request->requesttype === self::TYPE_REGISTRATION
                    && (string)$request->status === $decision) {
                $transaction->allow_commit();
                return ['requestid' => $requestid, 'status' => $decision,
                    'userid' => (int)$request->employeeid, 'createduserid' => null,
                    'idempotent' => true];
            }
            throw new \invalid_parameter_exception('Заявка уже обработана');
        }
        if ($decision === self::STATUS_APPROVED && !self::execution_window_open($request)) {
            throw new \invalid_parameter_exception((string)$request->requesttype === self::TYPE_TERMINATE
                ? 'Последний рабочий день ещё не завершён. Исполнение увольнения возможно со следующего дня.'
                : 'Дата выхода ещё не наступила. Немедленное назначение пока невозможно.');
        }

        $reviewcomment = clean_param(trim((string)($input['reviewcomment'] ?? '')), PARAM_TEXT);
        if ($decision === self::STATUS_REJECTED && $reviewcomment === '') {
            throw new \invalid_parameter_exception('При отклонении укажите причину');
        }

        $targetuserid = !empty($request->employeeid) ? (int)$request->employeeid : null;
        $createduserid = null;

        if ($decision === self::STATUS_APPROVED) {
            if ((string)$request->requesttype === self::TYPE_HIRE) {
                $username = clean_param(trim((string)($input['username'] ?? '')), PARAM_USERNAME);
                $email = clean_param(trim((string)($input['email'] ?? '')), PARAM_EMAIL);
                $password = (string)($input['password'] ?? '');
                if ($username === '' || $email === '' || $password === '') {
                    throw new \invalid_parameter_exception('Для одобрения найма укажите логин, email и временный пароль');
                }

                // The requester's canonical assignment may have changed since submission.
                self::assert_hire_position((int)$request->requestedby, (string)$request->positionid);

                $result = hr_people::save([
                    'userid' => 0,
                    'username' => $username,
                    'firstname' => (string)$request->firstname,
                    'lastname' => (string)$request->lastname,
                    'email' => $email,
                    'positionid' => (string)$request->positionid,
                    'accounttype' => accounts::TYPE_EMPLOYEE,
                    'suspended' => 0,
                    'password' => $password,
                ], $actorid, true);
                $createduserid = (int)$result['userid'];
                $targetuserid = $createduserid;

                organization_model::assign_hire(
                    $createduserid,
                    (string)$request->positionid,
                    (int)$request->requestedby
                );
                employment::set_status($createduserid, employment::ACTIVE, $actorid, 'staffing_hire');
                $assignmentresult = assignment::sync_user($createduserid);
                if (empty($assignmentresult['ok']) || ($assignmentresult['status'] ?? '') !== 'ready') {
                    throw new \moodle_exception('Не удалось назначить обучение новому сотруднику');
                }
            } else if ((string)$request->requesttype === self::TYPE_REGISTRATION) {
                $targetuserid = (int)$request->employeeid;
                if ($targetuserid <= 1 || employment::resolve($targetuserid)['status'] !== employment::PENDING) {
                    throw new \invalid_parameter_exception('Регистрация уже активирована или недоступна.');
                }
                $positionid = clean_param(trim((string)($input['positionid'] ?? $request->positionid)),
                    PARAM_ALPHANUMEXT);
                $positions = people::position_map(structure::get(structure::NAME_STRUCTURE));
                if ($positionid === '' || !isset($positions[$positionid])
                        || (string)$positions[$positionid]['department'] !== (string)$request->departmentid) {
                    throw new \invalid_parameter_exception('Выберите должность внутри заявленного подразделения.');
                }
                organization_model::assign_position_by_hr($targetuserid, $positionid, $actorid);
                people::set_position_id($targetuserid, $positionid);
                employment::approve_registration($targetuserid, $actorid, $positionid);

                // If the confirmed position has an explicit published ladder,
                // initialize the employee at its first grade in the same HR
                // transaction. Existing grade state is never overwritten.
                grade_promotion::assign_initial_if_bound(
                    $targetuserid,
                    $actorid,
                    'Автоматически при подтверждении регистрации'
                );

                // Pending users are omitted from reporting until employment is active.
                organization_model::rebuild_reporting();
                $request->positionid = $positionid;
                assignment::sync_user($targetuserid);
            } else if ((string)$request->requesttype === self::TYPE_TERMINATE) {
                require_once($CFG->dirroot . '/user/lib.php');
                $target = $DB->get_record('user', [
                    'id' => (int)$request->employeeid,
                    'deleted' => 0,
                ], '*', MUST_EXIST);
                if (is_siteadmin($target) || (int)$target->id === $actorid || has_capability(
                    'local/ustar:admin',
                    \context_system::instance(),
                    (int)$target->id
                )) {
                    throw new \required_capability_exception(
                        \context_system::instance(),
                        'local/ustar:hrmanage',
                        'nopermissions',
                        ''
                    );
                }

                hr_departure::finish((int)$target->id, $actorid, null);
                $targetuserid = (int)$target->id;
                people::log_action($actorid, $targetuserid, 'person_terminated', [
                    'requestid' => $requestid,
                    'lastday' => (int)$request->requesteddate,
                    'reason' => (string)$request->reason,
                ]);
            } else {
                throw new \invalid_parameter_exception('Неизвестный тип кадровой заявки');
            }
        }

        $now = time();
        $request->status = $decision;
        $request->reviewedby = $actorid;
        $request->reviewcomment = $reviewcomment !== '' ? $reviewcomment : null;
        $request->createduserid = $createduserid ?: null;
        $request->reviewedat = $now;
        $request->timemodified = $now;
        $DB->update_record('local_ustar_staff_requests', $request);

        people::log_action($actorid, $targetuserid, 'staffing_request_' . $decision, [
            'requestid' => $requestid,
            'requesttype' => (string)$request->requesttype,
            'departmentid' => (string)$request->departmentid,
            'positionid' => (string)$request->positionid,
            'createduserid' => $createduserid,
            'reviewcomment' => $reviewcomment,
        ]);

        if ((string)$request->requesttype === self::TYPE_REGISTRATION && $targetuserid) {
            target_core::notify([
                'userid' => $targetuserid,
                'severity' => 'normal',
                'eventtype' => 'registration_' . $decision,
                'subject' => $decision === self::STATUS_APPROVED
                    ? 'Должность подтверждена' : 'Заявка на должность отклонена',
                'message' => $decision === self::STATUS_APPROVED
                    ? 'Ваша должность подтверждена. Назначенный маршрут обучения уже доступен.'
                    : ('Причина: ' . $reviewcomment),
                'actionurl' => (new \moodle_url('/local/ustar/profile.php'))->out(false),
                'idempotencykey' => 'registration-' . $decision . ':' . $requestid,
            ]);

            if ($decision === self::STATUS_APPROVED) {
                $primary = organization_model::primary_assignment($targetuserid);
                $managerid = $primary
                    ? organization_model::manager_user_for_place((int)$primary->staffplaceid)
                    : 0;
                if ($managerid > 0 && $managerid !== $targetuserid
                        && team_access::active_actor($managerid)
                        && has_capability('local/ustar:viewteam', \context_system::instance(), $managerid)) {
                    $target = $DB->get_record(
                        'user',
                        ['id' => $targetuserid, 'deleted' => 0],
                        'id,firstname,lastname,firstnamephonetic,lastnamephonetic,middlename,alternatename',
                        IGNORE_MISSING
                    );
                    target_core::notify([
                        'userid' => $managerid,
                        'severity' => 'normal',
                        'eventtype' => 'registration_adaptation_ready',
                        'subject' => 'Сотрудник готов к назначению адаптации',
                        'message' => ($target ? fullname($target) : ('Сотрудник #' . $targetuserid))
                            . ' подтверждён HRD и добавлен в ваш контур. Назначьте адаптационный лист.',
                        'actionurl' => (new \moodle_url(
                            '/local/ustar/staffing.php',
                            ['requestid' => $requestid],
                            'request-' . $requestid
                        ))->out(false),
                        'idempotencykey' => 'registration-adaptation-ready:' . $requestid . ':' . $managerid,
                    ]);
                }
            }
        }

        $transaction->allow_commit();
        return [
            'requestid' => $requestid,
            'status' => $decision,
            'userid' => $targetuserid,
            'createduserid' => $createduserid,
        ];
        } catch (\Throwable $e) { $transaction->rollback($e); }
        } finally {
            if ($registrationlock) { $registrationlock->release(); }
            $lock->release();
        }
    }

    public static function list_for(int $viewerid): array {
        global $DB;

        $context = \context_system::instance();
        $ishr = has_capability('local/ustar:hrmanage', $context, $viewerid);
        $canapproveregistration = $ishr
            && has_capability('local/ustar:approveregistration', $context, $viewerid);
        $scope = self::manager_scope($viewerid);
        if (!$ishr && !$canapproveregistration && empty($scope['allowed'])) {
            return [];
        }

        if ($ishr || $canapproveregistration) {
            $records = $DB->get_records('local_ustar_staff_requests', [], 'timecreated DESC');
        } else {
            $departmentids = array_values(array_filter((array)($scope['departmentids'] ?? []),
                static fn($id): bool => is_string($id) && $id !== ''));
            if (!$departmentids) {
                return [];
            }
            [$insql, $inparams] = $DB->get_in_or_equal($departmentids, SQL_PARAMS_NAMED, 'manageddept');
            $records = $DB->get_records_select('local_ustar_staff_requests',
                'departmentid ' . $insql, $inparams, 'timecreated DESC');
        }

        $structure = structure::get(structure::NAME_STRUCTURE);
        $positions = people::position_map($structure);
        $departments = people::department_map($structure);
        $rows = [];
        foreach ($records as $record) {
            $requester = $DB->get_record('user', ['id' => (int)$record->requestedby],
                'id,firstname,lastname,timezone', IGNORE_MISSING);
            $reviewer = !empty($record->reviewedby)
                ? $DB->get_record('user', ['id' => (int)$record->reviewedby], 'id,firstname,lastname', IGNORE_MISSING)
                : null;
            $status = (string)$record->status;
            $type = (string)$record->requesttype;
            $isregistration = $type === self::TYPE_REGISTRATION;

            $adaptation = null;
            if (in_array($type, [self::TYPE_HIRE, self::TYPE_REGISTRATION], true)
                    && $status === self::STATUS_APPROVED) {
                $adaptation = adaptation_service::for_staffing_request((int)$record->id);
            }
            $adaptationoffer = (!$adaptation || (string)$adaptation->status === adaptation_service::STATUS_CANCELLED)
                ? adaptation_service::assignment_offer($record, $viewerid)
                : null;

            // Registration approval stays HRD-only. After approval the record is
            // handed off to the canonical direct manager solely for adaptation.
            if ($isregistration && !$canapproveregistration) {
                $ownsadaptation = $adaptation && (int)$adaptation->managerid === $viewerid;
                if ($status !== self::STATUS_APPROVED || (!$adaptationoffer && !$ownsadaptation)) {
                    continue;
                }
            }

            $applicant = $isregistration && !empty($record->employeeid)
                ? $DB->get_record('user', ['id' => (int)$record->employeeid, 'deleted' => 0],
                    'id,username,email', IGNORE_MISSING) : null;
            $departmentpositions = [];
            if ($isregistration) {
                foreach ($positions as $position) {
                    if ((string)($position['department'] ?? '') === (string)$record->departmentid) {
                        $departmentpositions[] = [
                            'id' => (string)$position['id'], 'name' => (string)$position['name'],
                            'selected' => (string)$record->positionid === (string)$position['id'],
                        ];
                    }
                }
            }

            $adaptationcard = $adaptation ? adaptation_service::manager_card($adaptation, $viewerid) : null;
            $canassignadaptation = $adaptationoffer !== null;
            $canreview = $status === self::STATUS_PENDING
                && ((!$isregistration && $ishr) || ($isregistration && $canapproveregistration));
            $canapprove = $canreview && self::execution_window_open($record, $requester ?: null);
            $rows[] = [
                'id' => (int)$record->id,
                'type' => $type,
                'ishire' => $type === self::TYPE_HIRE,
                'isterminate' => $type === self::TYPE_TERMINATE,
                'isregistration' => $isregistration,
                'registrationusername' => $applicant ? (string)$applicant->username : '',
                'registrationemail' => $applicant ? (string)$applicant->email : '',
                'typelabel' => $type === self::TYPE_HIRE ? 'Приём сотрудника'
                    : ($isregistration ? 'Подтверждение регистрации' : 'Увольнение сотрудника'),
                'department' => (string)($departments[(string)$record->departmentid]['name'] ?? $record->departmentid),
                'position' => (string)($positions[(string)$record->positionid]['name'] ?? 'Должность выбирает HRD'),
                'departmentpositions' => $departmentpositions,
                'hasdepartmentpositions' => !empty($departmentpositions),
                'fullname' => trim((string)$record->lastname . ' ' . (string)$record->firstname),
                'employeeid' => (int)($record->employeeid ?? 0),
                'requesteddate' => userdate((int)$record->requesteddate, '%d.%m.%Y',
                    $requester ? (string)$requester->timezone : 99),
                'comment' => (string)($record->comment ?? ''),
                'hascomment' => trim((string)($record->comment ?? '')) !== '',
                'reason' => (string)($record->reason ?? ''),
                'hasreason' => trim((string)($record->reason ?? '')) !== '',
                'status' => $status,
                'pending' => $status === self::STATUS_PENDING,
                'approved' => $status === self::STATUS_APPROVED,
                'rejected' => $status === self::STATUS_REJECTED,
                'statuslabel' => $status === self::STATUS_PENDING ? 'На согласовании' : ($status === self::STATUS_APPROVED ? 'Одобрено' : 'Отклонено'),
                'requester' => $requester ? trim((string)$requester->lastname . ' ' . (string)$requester->firstname) : ('#' . (int)$record->requestedby),
                'reviewer' => $reviewer ? trim((string)$reviewer->lastname . ' ' . (string)$reviewer->firstname) : '',
                'hasreviewer' => (bool)$reviewer,
                'reviewcomment' => (string)($record->reviewcomment ?? ''),
                'hasreviewcomment' => trim((string)($record->reviewcomment ?? '')) !== '',
                'timecreated' => userdate((int)$record->timecreated, '%d.%m.%Y %H:%M'),
                'createduserid' => (int)($record->createduserid ?? 0),
                'requesteddateiso' => $adaptationoffer
                    ? (string)$adaptationoffer['startdate']
                    : userdate((int)$record->requesteddate, '%Y-%m-%d',
                        $requester ? (string)$requester->timezone : 99, false),
                'canassignadaptation' => $canassignadaptation,
                'hasadaptation' => (bool)$adaptationcard,
                'adaptation' => $adaptationcard,
                'canreview' => $canreview,
                'canapprove' => $canapprove,
                'approvalnotready' => $canreview && !$canapprove
                    ? ($type === self::TYPE_TERMINATE
                        ? 'Исполнение возможно после последнего рабочего дня.'
                        : 'Исполнение возможно в дату выхода или позже.') : '',
            ];
        }
        usort($rows, static function(array $a, array $b): int {
            if ($a['pending'] !== $b['pending']) {
                return $a['pending'] ? -1 : 1;
            }
            return $b['id'] <=> $a['id'];
        });
        return $rows;
    }
}
