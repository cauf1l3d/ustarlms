<?php
namespace local_ustar;

use local_ustar\task_workspace\discussion;

defined('MOODLE_INTERNAL') || die();

/** One explicit reaction per participant, without changing the native message. */
final class chat_reactions {
    public const TABLE = 'local_ustar_chat_reaction';
    public const OPTIONS = ['👍' => 'Нравится', '❤️' => 'Сердце', '😂' => 'Смешно', '🔥' => 'Огонь', '👏' => 'Аплодисменты', '😮' => 'Удивление'];

    public static function set(int $actor, int $conversation, int $task, int $message, string $reaction): void {
        global $DB;
        communication::require_actor($actor);
        if ($reaction !== '' && !array_key_exists($reaction, self::OPTIONS)) {
            throw new chat_input_error('Выберите доступную реакцию.');
        }
        $factory = \core\lock\lock_config::get_lock_factory('local_ustar');
        $lock = $factory->get_lock($task ? 'learning-task:' . $task : 'chat:' . $conversation, 10);
        if (!$lock) {
            throw new chat_input_error('Переписка сейчас меняется. Повторите действие.');
        }
        try {
            if ($task) {
                $conversation = discussion::authorized_conversation($actor, $task);
            } else {
                communication::require_conversation($actor, $conversation);
            }
            if (!chat_actions::visible($actor, $conversation, [$message])) {
                throw new chat_access_exception('Сообщение недоступно.');
            }
            $key = ['messageid' => $message, 'userid' => $actor];
            $existing = $DB->get_record(self::TABLE, $key);
            if ($reaction === '') {
                $DB->delete_records(self::TABLE, $key);
            } else if (!$existing) {
                $DB->insert_record(self::TABLE, (object)($key + ['reaction' => $reaction]));
            } else if ($existing->reaction !== $reaction) {
                $DB->set_field(self::TABLE, 'reaction', $reaction, ['id' => $existing->id]);
            }
        } finally {
            $lock->release();
        }
    }

    /** Input is the already authorized visible message window. */
    public static function states(int $actor, array $ids): array {
        global $DB;
        if (!$ids) {
            return [];
        }
        [$messages, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'reactmessage');
        $records = $DB->get_recordset_sql("SELECT r.messageid, r.reaction, COUNT(*) AS total,
                 MAX(CASE WHEN r.userid = :viewer THEN 1 ELSE 0 END) AS mine
            FROM {" . self::TABLE . "} r
            WHERE r.messageid $messages GROUP BY r.messageid, r.reaction", $params + ['viewer' => $actor]);
        $states = [];
        try {
            foreach ($records as $row) {
                if (isset(self::OPTIONS[$row->reaction])) {
                    $states[(int)$row->messageid][] = ['emoji' => $row->reaction, 'count' => (int)$row->total,
                        'label' => self::OPTIONS[$row->reaction], 'mine' => (bool)$row->mine];
                }
            }
        } finally {
            $records->close();
        }
        return $states;
    }
}
