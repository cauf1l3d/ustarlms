<?php
namespace local_ustar;

use core_message\api as messaging;
use local_ustar\task_workspace\discussion;

defined('MOODLE_INTERNAL') || die();

/** Chat-specific delivery and coarse foreground activity. */
final class chat_preferences {
    public const TASK_MUTE = 'ustar_muted_task_';
    public const PRESENCE = 'ustar_chat_presence';

    public static function muted(int $user, int $conversation, int $task = 0): bool {
        global $DB;
        // Do not consult a web-session preference cache from a delivery worker.
        return $task ? $DB->record_exists('user_preferences', ['userid' => $user, 'name' => self::TASK_MUTE . $task])
            : ($conversation > 0 && messaging::is_conversation_muted($user, $conversation));
    }

    public static function set_muted(int $user, int $conversation, int $task, bool $mute): void {
        communication::require_actor($user);
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')
            ->get_lock("chat-mute:$user:$conversation:$task", 5);
        if (!$lock) {
            throw new chat_input_error('Не удалось сохранить настройку. Повторите действие.');
        }
        try {
            if ($task) {
                discussion::authorized_conversation($user, $task);
                if ($mute) {
                    set_user_preference(self::TASK_MUTE . $task, '1', $user);
                } else {
                    unset_user_preference(self::TASK_MUTE . $task, $user);
                }
                return;
            }
            communication::require_conversation($user, $conversation);
            if (self::muted($user, $conversation) !== $mute) {
                if ($mute) {
                    messaging::mute_conversation($user, $conversation);
                } else {
                    messaging::unmute_conversation($user, $conversation);
                }
            }
        } finally {
            $lock->release();
        }
    }

    public static function record_activity(int $user): void {
        global $DB;
        communication::require_actor($user);
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('chat-presence:' . $user, 0);
        if (!$lock) {
            return;
        }
        try {
            $now = time();
            $last = (int)$DB->get_field('user_preferences', 'value', ['userid' => $user, 'name' => self::PRESENCE]);
            if ($now - $last >= 45) {
                set_user_preference(self::PRESENCE, (string)$now, $user);
            }
        } finally {
            $lock->release();
        }
    }

    /** Call only for peers of direct conversations already visible to the current actor. */
    public static function presence(array $peers): array {
        global $DB;
        $peers = array_values(array_unique(array_filter(array_map('intval', $peers))));
        if (!$peers) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($peers, SQL_PARAMS_NAMED, 'presencepeer');
        $rows = $DB->get_records_sql("SELECT p.userid, p.value FROM {user_preferences} p JOIN {user} u ON u.id = p.userid
            WHERE p.name = :pref AND p.userid $in AND u.deleted = 0 AND u.suspended = 0",
            $params + ['pref' => self::PRESENCE]);
        $result = [];
        foreach ($rows as $row) {
            $time = (int)$row->value;
            if ($time > 0 && employment::is_active((int)$row->userid)) {
                $result[$row->userid] = time() - $time < 120 ? 'В сети' : 'Последний заход: ' . userdate($time, '%d.%m %H:%M');
            }
        }
        return $result;
    }

    public static function direct_presence(int $actor, int $conversation): string {
        global $DB;
        $peer = $DB->get_field_sql("SELECT m.userid FROM {message_conversation_members} m
            JOIN {message_conversations} c ON c.id = m.conversationid
            WHERE c.type = :direct AND c.id = :chat AND m.userid <> :actor",
            ['direct' => messaging::MESSAGE_CONVERSATION_TYPE_INDIVIDUAL, 'chat' => $conversation, 'actor' => $actor]);
        return self::presence([(int)$peer])[$peer] ?? '';
    }
}
