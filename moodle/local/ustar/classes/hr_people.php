<?php
namespace local_ustar;

defined('MOODLE_INTERNAL') || die();

/**
 * USTAR HR People domain service.
 *
 * Owns employee create/update + position assignment +
 * immediate Learning Assignment synchronization.
 */
class hr_people {

    public static function save(
        array $input,
        int $actorid,
        bool $deferstaffplace = false
    ): array {
        global $DB, $CFG, $USER;
        view_as::assert_writable();
        if ($actorid <= 0 || $actorid !== (int)$USER->id) {
            throw new \invalid_parameter_exception('Неверный автор кадровой операции');
        }

        $context =
            \context_system::instance();

        require_capability(
            'local/ustar:hrmanage',
            $context
        );


        $userid =
            (int)($input['userid'] ?? 0);

        $username =
            clean_param(
                trim(
                    (string)($input['username'] ?? '')
                ),
                PARAM_USERNAME
            );

        $firstname =
            clean_param(
                trim(
                    (string)($input['firstname'] ?? '')
                ),
                PARAM_NOTAGS
            );

        $lastname =
            clean_param(
                trim(
                    (string)($input['lastname'] ?? '')
                ),
                PARAM_NOTAGS
            );

        $email =
            clean_param(
                trim(
                    (string)($input['email'] ?? '')
                ),
                PARAM_EMAIL
            );

        $positionid =
            clean_param(
                trim(
                    (string)($input['positionid'] ?? '')
                ),
                PARAM_ALPHANUMEXT
            );

        $suspended =
            !empty($input['suspended']);

        $password =
            (string)($input['password'] ?? '');


        $accounttype =
            clean_param(
                trim(
                    (string)(
                        $input['accounttype']
                        ?? accounts::TYPE_EMPLOYEE
                    )
                ),
                PARAM_ALPHANUMEXT
            );

        if (!in_array($accounttype, accounts::types(), true)) {
            throw new \invalid_parameter_exception(
                'Неизвестный тип учётной записи USTAR'
            );
        }

        if ($accounttype !== accounts::TYPE_EMPLOYEE) {
            throw new \invalid_parameter_exception(
                'HR может создавать и изменять только кадровые учётные записи сотрудников'
            );
        }


        if (
            $username === ''
            ||
            $firstname === ''
            ||
            $lastname === ''
            ||
            $email === ''
        ) {
            throw new \invalid_parameter_exception(
                'Заполните логин, имя, фамилию и email'
            );
        }


        /*
         * Validate USTAR position.
         */
        $structure =
            structure::get(
                structure::NAME_STRUCTURE
            );

        $positionmap = [];

        foreach (
            $structure['positions'] ?? []
            as $position
        ) {
            $positionmap[
                $position['id']
            ] = $position;
        }


        if (
            $positionid !== ''
            &&
            !isset(
                $positionmap[$positionid]
            )
        ) {
            throw new \invalid_parameter_exception(
                'Неизвестная должность USTAR'
            );
        }


        /*
         * Unique username/email.
         */
        $existingusername =
            $DB->get_record(
                'user',
                [
                    'username' =>
                        $username,

                    'mnethostid' =>
                        $CFG->mnet_localhost_id,

                    'deleted' =>
                        0,
                ],
                'id'
            );

        if (
            $existingusername
            &&
            (int)$existingusername->id !== $userid
        ) {
            throw new \invalid_parameter_exception(
                'Такой логин уже существует'
            );
        }


        $existingemail =
            $DB->get_record(
                'user',
                [
                    'email' =>
                        $email,

                    'deleted' =>
                        0,
                ],
                'id'
            );

        if (
            $existingemail
            &&
            (int)$existingemail->id !== $userid
        ) {
            throw new \invalid_parameter_exception(
                'Такой email уже используется'
            );
        }


        require_once(
            $CFG->dirroot
            .
            '/user/lib.php'
        );


        $transaction = $DB->start_delegated_transaction();
        try {
        if ($userid > 0) {

            $target = $DB->get_record_sql(
                'SELECT * FROM {user} WHERE id=:uid AND deleted=0 FOR UPDATE',
                ['uid' => $userid], MUST_EXIST);

            /*
             * HR must not mutate platform administrators,
             * themselves, or protected USTAR admins.
             */
            if (
                !accounts::is_business_account($userid)
                ||
                is_siteadmin($target)
                ||
                (int)$target->id === $actorid
                ||
                has_capability(
                    'local/ustar:admin',
                    $context,
                    $target->id
                )
            ) {
                throw new \required_capability_exception(
                    $context,
                    'local/ustar:hrmanage',
                    'nopermissions',
                    ''
                );
            }


            if ($suspended || $target->suspended || !employment::is_active($userid)) {
                throw new \invalid_parameter_exception(
                    'Для увольнения используйте отдельное подтверждение. Для возврата требуется кадровая проверка.');
            }
            $oldposition =
                people::position_id(
                    $userid
                );


            $oldaccounttype =
                accounts::type_of(
                    $userid
                );


            user_update_user(
                (object)[
                    'id' =>
                        $userid,

                    'username' =>
                        $username,

                    'firstname' =>
                        $firstname,

                    'lastname' =>
                        $lastname,

                    'email' =>
                        $email,

                    'suspended' =>
                        $suspended
                            ? 1
                            : 0,
                ],
                false,
                false
            );


            organization_model::assign_position_by_hr(
                $userid,
                $positionid,
                $actorid
            );

            people::set_position_id(
                $userid,
                $positionid
            );

            $identity = organization_identity::resolve($userid);
            // A person who has never held a staff place has no assignment
            // conflict. After an earlier appointment, the resolver records
            // the ended primary as an explicit unassigned state.
            $conflicts = $identity['conflicts'];
            $validunassigned = $positionid === '' && (string)$identity['positionid'] === ''
                && ($conflicts === [] || $conflicts === ['no_active_primary_assignment']);
            $validassigned = $positionid !== '' && (string)$identity['positionid'] === $positionid
                && $conflicts === [];
            if (!$validunassigned && !$validassigned) {
                throw new \moodle_exception('Кадровое назначение не отражено в оргструктуре. Изменение отменено; проверьте штатное место сотрудника.');
            }


            accounts::set_type(
                $userid,
                $accounttype
            );

            employment::set_status(
                $userid,
                employment::ACTIVE,
                $actorid,
                'hr_update'
            );


            if ($oldaccounttype !== $accounttype) {
                people::log_action(
                    $actorid,
                    $userid,
                    'account_type_changed',
                    [
                        'oldaccounttype' => $oldaccounttype,
                        'accounttype' => $accounttype,
                    ]
                );
            }


            people::log_action(
                $actorid,
                $userid,
                'person_updated',
                [
                    'oldpositionid' =>
                        $oldposition,

                    'positionid' =>
                        $positionid,

                    'suspended' =>
                        $suspended,


                    'oldaccounttype' =>
                        $oldaccounttype,

                    'accounttype' =>
                        $accounttype,
                ]
            );


            $savedid =
                $userid;

        } else {

            if ($suspended) {
                throw new \invalid_parameter_exception('Нельзя уволить сотрудника при создании.');
            }
            if ($password === '') {
                throw new \invalid_parameter_exception(
                    'Для нового сотрудника нужен временный пароль'
                );
            }


            $user =
                (object)[
                    'auth' =>
                        'manual',

                    'confirmed' =>
                        1,

                    'mnethostid' =>
                        $CFG->mnet_localhost_id,

                    'username' =>
                        $username,

                    'password' =>
                        $password,

                    'firstname' =>
                        $firstname,

                    'lastname' =>
                        $lastname,

                    'email' =>
                        $email,

                    'suspended' =>
                        $suspended
                            ? 1
                            : 0,
                ];


            $savedid =
                (int)user_create_user(
                    $user,
                    true,
                    false
                );


            set_user_preference(
                'auth_forcepasswordchange',
                1,
                $savedid
            );


            if (!$deferstaffplace) {
                organization_model::assign_position_by_hr(
                    $savedid,
                    $positionid,
                    $actorid
                );
            }

            people::set_position_id(
                $savedid,
                $positionid
            );

            if (!$deferstaffplace) {
                $identity = organization_identity::resolve($savedid);
                if ($identity['conflicts']
                        || (string)$identity['positionid'] !== $positionid) {
                    throw new \moodle_exception('Кадровое назначение не отражено в оргструктуре. Создание сотрудника отменено.');
                }
            }


            accounts::set_type(
                $savedid,
                $accounttype
            );

            employment::set_status(
                $savedid,
                employment::ACTIVE,
                $actorid,
                'hr_create'
            );


            people::log_action(
                $actorid,
                $savedid,
                'person_created',
                [
                    'positionid' =>
                        $positionid,

                    'accounttype' =>
                        $accounttype,
                ]
            );
        }


        $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }

        // Staffing assigns a manager-scoped place before synchronizing learning.
        if ($deferstaffplace) {
            return ['userid' => $savedid, 'assignment' => ['ok' => true,
                'status' => 'pending_staffplace', 'enrolled' => []]];
        }

        /*
         * Immediate learning assignment based on canonical identity.
         *
         * A temporary course configuration problem must not
         * roll back the employee identity itself.
         */
        try {

            $assignmentresult =
                assignment::sync_user(
                    $savedid
                );


            people::log_action(
                $actorid,
                $savedid,
                'assignment_synced',
                [
                    'positionid' =>
                        $positionid,

                    'status' =>
                        $assignmentresult[
                            'status'
                        ] ?? '',

                    'enrolled' =>
                        array_values(
                            array_map(
                                static fn($course) =>
                                    (int)$course['id'],
                                $assignmentresult[
                                    'enrolled'
                                ] ?? []
                            )
                        ),
                ]
            );

        } catch (\Throwable $e) {

            $assignmentresult = [
                'ok' =>
                    false,

                'status' =>
                    'sync_error',

                'message' =>
                    $e->getMessage(),

                'enrolled' =>
                    [],
            ];


            people::log_action(
                $actorid,
                $savedid,
                'assignment_sync_failed',
                [
                    'positionid' =>
                        $positionid,

                    'message' =>
                        $e->getMessage(),
                ]
            );
        }


        return [
            'userid' =>
                $savedid,

            'assignment' =>
                $assignmentresult,
        ];
    }
}
