<?php
namespace local_ustar;
defined('MOODLE_INTERNAL') || die();

final class contributions {
    public const TABLE = 'local_ustar_contributions';
    public const TYPES = [
        'guide' => 'Знакомство с Академией',
        'interface' => 'Неудобная форма или кнопка',
        'minor' => 'Ошибка в работе раздела',
        'critical' => 'Критический сбой',
        'access' => 'Возможная проблема с доступом',
        'card' => 'Информационная или товарная карточка',
        'lesson' => 'Учебный материал',
        'course' => 'Курс из студии',
    ];
    private static function raw_rates(): string {
        global $DB;
        return (string)$DB->get_field('config_plugins', 'value', ['plugin'=>'local_ustar','name'=>'contribution_rates']);
    }

    public static function rates(): array {
        return (json_decode(self::raw_rates(), true)['rates'] ?? [])
            + array_combine(array_keys(self::TYPES), [5, 5, 10, 50, 40, 15, 30, 60]);
    }

    private static function atomic(string $name, callable $fn): void {
        global $DB;
        view_as::assert_writable();
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('contribution:' . $name, 10);
        if (!$lock) {
            throw new \moodle_exception('Повторите через минуту.');
        }
        try {
            $tx = $DB->start_delegated_transaction();
            try {
                $fn();
                $tx->allow_commit();
            } catch (\Throwable $e) {
                $tx->rollback($e);
            }
        } finally {
            $lock->release();
        }
    }

    /** Explicit delegation, deliberately independent of reward/tariff administration. */
    private static function raw_moderators(): string {
        global $DB;
        return (string)$DB->get_field('config_plugins', 'value',
            ['plugin'=>'local_ustar','name'=>'contribution_moderators_v1']);
    }

    public static function moderator_ids(): array {
        $data = json_decode(self::raw_moderators(), true);
        $ids = $data['ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > 30) {
            return [];
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 1) {
                return [];
            }
        }
        return array_values(array_unique($ids));
    }

    public static function moderator_revision(): string {
        return hash('sha256', self::raw_moderators());
    }

    private static function eligible_moderator(int $id): bool {
        global $DB;
        return $id > 1 && !isguestuser($id)
            && (bool)$DB->get_record('user', ['id'=>$id, 'deleted'=>0, 'suspended'=>0, 'confirmed'=>1], 'id')
            && has_capability('local/ustar:use', \context_system::instance(), $id)
            && (is_siteadmin($id) || accounts::participates($id));
    }

    public static function can_moderate(int $actor): bool {
        if (view_as::active() || \core\session\manager::is_loggedinas()) {
            return false;
        }
        if (reward_control::can_manage($actor)) {
            return true;
        }
        return in_array($actor, self::moderator_ids(), true) && self::eligible_moderator($actor);
    }

    private static function assert_moderator(int $actor): void {
        global $USER;
        if ($actor !== (int)$USER->id || !self::can_moderate($actor)) {
            throw new \required_capability_exception(\context_system::instance(), 'local/ustar:admin', 'nopermissions', '');
        }
    }

    /** Only the existing reward owner may delegate or revoke; no role is assigned. */
    public static function configure_moderators(string $input, string $revision): void {
        global $USER;
        $actor = (int)$USER->id;
        reward_control::assert_manager($actor);
        if (\core\session\manager::is_loggedinas()) {
            throw new \moodle_exception('Завершите вход от имени другого пользователя.');
        }
        if (strlen($input) > 600) {
            throw new \invalid_parameter_exception('Не более 30 модераторов.');
        }
        $parts = preg_split('/[\s,;]+/', trim($input), -1, PREG_SPLIT_NO_EMPTY);
        if (count($parts) > 30) {
            throw new \invalid_parameter_exception('Не более 30 модераторов.');
        }
        $ids = [];
        foreach ($parts as $part) {
            if (!ctype_digit($part) || $part !== (string)(int)$part || (int)$part <= 1) {
                throw new \invalid_parameter_exception('Укажите числовые ID действующих учётных записей.');
            }
            $ids[] = (int)$part;
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        // Share the existing rates/decision lock. Revocation and decisions
        // are serialized; a request waiting on the lock rechecks authorization.
        self::atomic('rates', function() use ($actor, $ids, $revision) {
            reward_control::assert_manager($actor);
            if (\core\session\manager::is_loggedinas() || !hash_equals(self::moderator_revision(), $revision)) {
                throw new \invalid_parameter_exception('Список изменился. Обновите страницу.');
            }
            foreach ($ids as $id) {
                if (!self::eligible_moderator($id)) {
                    throw new \invalid_parameter_exception('Недоступная учётная запись: ID '.$id);
                }
            }
            $before = self::moderator_ids();
            if ($before === $ids && self::raw_moderators() !== '') {
                return;
            }
            if (!set_config('contribution_moderators_v1',
                    json_encode(['ids'=>$ids,'actor'=>$actor,'time'=>time()], JSON_THROW_ON_ERROR), 'local_ustar')) {
                throw new \moodle_exception('Не удалось сохранить список модераторов.');
            }
            people::log_action($actor, null, 'contribution_moderators_changed', ['before'=>$before,'after'=>$ids]);
        });
    }

    public static function configure(array $rates, string $revision): void {
        global $USER;
        reward_control::assert_manager((int)$USER->id);
        self::atomic('rates', function() use ($rates, $revision, $USER) {
            if ($revision !== self::revision() || array_keys($rates) !== array_keys(self::TYPES)
                    || min($rates) < 0 || max($rates) > 10000 || array_filter($rates, fn($v) => !is_int($v))) {
                throw new \invalid_parameter_exception('Обновите страницу и проверьте суммы.');
            }
            set_config('contribution_rates', json_encode(['rates'=>$rates, 'actor'=>$USER->id, 'time'=>time()]), 'local_ustar');
        });
    }

    public static function revision(): string {
        return hash('sha256', self::raw_rates());
    }

    public static function materials(): array {
        global $DB, $USER;
        if (!course_studio::can_author((int)$USER->id) && !material_studio::can_manage((int)$USER->id)) {
            return [];
        }
        return $DB->get_records_sql_menu("SELECT c.id, c.title FROM {local_ustar_content} c
            JOIN {local_ustar_content_blueprints} b ON b.contentid=c.id
            WHERE c.owneruserid=? AND c.status IN ('draft','published') ORDER BY c.title, c.id", [$USER->id]);
    }

    private static function version(int $id, int $uid): int {
        global $DB;
        $version = $DB->get_field_sql("SELECT b.sourceversion FROM {local_ustar_content_blueprints} b
            JOIN {local_ustar_content} c ON c.id=b.contentid
            WHERE c.id=? AND c.owneruserid=? AND c.status IN ('draft','published') FOR UPDATE", [$id,$uid]);
        if ($version === false) {
            throw new \invalid_parameter_exception('Материал удалён или сменил владельца.');
        }
        return (int)$version;
    }

    public static function submit(string $type, string $body, int $materialid = 0, array $uploads = []): void {
        global $DB, $USER;
        $uid = (int)$USER->id;
        require_capability('local/ustar:use', \context_system::instance());
        $body = trim($body);
        if (!accounts::participates($uid) || !isset(self::TYPES[$type]) || $type === 'guide'
                || \core_text::strlen($body) < 12 || \core_text::strlen($body) > 3000) {
            throw new \invalid_parameter_exception('Проверьте категорию и описание (12–3000 символов).');
        }
        if ($materialid && (!in_array($type, ['lesson','course','card'], true) || !isset(self::materials()[$materialid]))) {
            throw new \invalid_parameter_exception('Выберите собственный материал и категорию учебного контента.');
        }
        self::atomic('user'.$uid, function() use ($DB, $uid, $type, $body, $materialid, $uploads) {
            $version = $materialid ? self::version($materialid, $uid) : 0;
            $key = hash('sha256', $materialid ? 'material:'.$materialid.':'.$version
                : $uid . ':' . \core_text::strtolower(preg_replace('/\s+/u', ' ', $body)));
            if ($DB->record_exists(self::TABLE, ['requestkey'=>$key])) {
                return;
            }
            if ($materialid && $DB->record_exists_select(self::TABLE,
                    "materialid=? AND status IN ('approved','pending')", [$materialid])) {
                throw new \invalid_parameter_exception('По этому материалу уже есть открытая или одобренная заявка.');
            }
            if ($DB->count_records(self::TABLE, ['userid'=>$uid,'status'=>'pending']) >= 10) {
                throw new \invalid_parameter_exception('Дождитесь проверки открытых заявок.');
            }
            $id = self::insert($uid, $type, $key, $body, 'pending', 0, $materialid, $version);
            $types = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp','pdf'=>'application/pdf'];
            if (count($uploads)>5) {
                throw new \invalid_parameter_exception('Приложите не более пяти файлов.');
            }
            foreach ($uploads as $file) {
                $ext = strtolower(pathinfo($file['filename'], PATHINFO_EXTENSION));
                if (!isset($types[$ext]) || !is_uploaded_file($file['tmp']) || filesize($file['tmp'])>10485760
                        || (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp']) !== $types[$ext]) {
                    throw new \invalid_parameter_exception('Допустимы JPG, PNG, WebP и PDF до 10 МБ каждый.');
                }
                get_file_storage()->create_file_from_pathname(['contextid'=>\context_system::instance()->id,
                    'component'=>'local_ustar','filearea'=>'initiative','itemid'=>$id,'userid'=>$uid,
                    'filepath'=>'/','filename'=>$file['filename']], $file['tmp']);
            }
        });
    }

    private static function insert(int $uid, string $type, string $key, string $body, string $status, int $coins, int $materialid = 0, int $version = 0): int {
        global $DB;
        return $DB->insert_record(self::TABLE, (object)['userid'=>$uid,'category'=>$type,'requestkey'=>$key,'materialid'=>$materialid,'sourceversion'=>$version,
            'description'=>$body,'status'=>$status,'decision'=>'','coins'=>$coins,'timecreated'=>time(),'timemodified'=>time()]);
    }

    public static function finish_guide(): void {
        global $DB, $USER;
        $uid = (int)$USER->id;
        if (!academy_guide::role() || !accounts::participates($uid)) {
            return;
        }
        self::atomic('user'.$uid, function() use ($DB, $uid) {
            $key = hash('sha256', 'guide:'.$uid);
            if (!$DB->record_exists(self::TABLE, ['requestkey'=>$key])) {
                $coins = self::rates()['guide'];
                $id = self::insert($uid, 'guide', $key, 'Вводный курс', 'approved', $coins);
                self::credit($uid, $id, $coins, 'guide', 0);
            }
        });
    }

    private static function credit(int $uid, int $id, int $coins, string $type, int $actor): void {
        if ($coins && !economy::post($uid, $coins, 'work_reward', 'contribution:'.$id,
                'contribution', (string)$id, self::TYPES[$type], $actor)) {
            throw new \moodle_exception('Начисление не подтверждено.');
        }
    }

    public static function decide(int $id, string $type, string $note, bool $approve, string $revision): void {
        global $USER, $DB;
        $actor = (int)$USER->id;
        self::assert_moderator($actor);
        self::atomic('rates', function() use ($actor, $DB, $id, $type, $note, $approve, $revision) {
            self::assert_moderator($actor);
            $row = $DB->get_record_sql('SELECT * FROM {local_ustar_contributions} WHERE id = ? FOR UPDATE', [$id], MUST_EXIST);
            if ($row->status !== 'pending' || (int)$row->userid === $actor || !isset(self::TYPES[$type])
                    || $type === 'guide' || !trim($note) || \core_text::strlen($note)>1000 || $revision !== self::revision()
                    || ($approve && !accounts::participates((int)$row->userid))) {
                throw new \invalid_parameter_exception('Проверьте решение, участника и актуальность тарифов.');
            }
            if ($approve && $row->materialid && (!in_array($type, ['card','lesson','course'], true)
                    || self::version((int)$row->materialid, (int)$row->userid) !== (int)$row->sourceversion)) {
                throw new \invalid_parameter_exception('Проверьте категорию и версию материала. Для новой версии отклоните старую заявку.');
            }
            $row->category = $type;
            $row->decision = $note;
            $row->status = $approve ? 'approved' : 'rejected';
            $row->coins = $approve ? self::rates()[$type] : 0;
            $row->timemodified = time();
            $DB->update_record(self::TABLE, $row);
            self::credit((int)$row->userid, $id, $row->coins, $type, $actor);
        });
    }
}
