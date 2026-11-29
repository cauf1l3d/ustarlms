<?php
namespace local_ustar;

use core_message\api as messaging;
use local_ustar\task_workspace\discussion;

defined('MOODLE_INTERNAL') || die();

/** Reply links, edit revisions and a shared pin for native chat messages. */
final class chat_actions {
    public const TABLE = 'local_ustar_chat_message';

    /** Call only after authorizing the conversation. */
    public static function visible(int $userid, int $conversationid, array $ids): array {
        global $DB;
        $ids = array_values(array_unique(array_filter($ids)));
        if (!$ids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'visible');
        return $DB->get_records_sql("SELECT m.id, m.conversationid, m.useridfrom, m.fullmessageformat, m.smallmessage
            FROM {messages} m WHERE m.id $in AND m.conversationid = :conversation AND NOT EXISTS (
                SELECT 1 FROM {message_user_actions} d WHERE d.messageid = m.id
                    AND d.userid = :actor AND d.action = :deleted)",
            $params + ['conversation' => $conversationid, 'actor' => $userid, 'deleted' => messaging::MESSAGE_ACTION_DELETED]);
    }

    public static function snippet(\stdClass $message): string {
        return shorten_text(trim(strip_tags($message->smallmessage)), 120);
    }

    /** Sending calls this inside its existing transaction and conversation lock. */
    public static function reply(int $userid, int $conversationid, int $replyto): void {
        if ($replyto && !self::visible($userid, $conversationid, [$replyto])) {
            throw new \invalid_parameter_exception('Исходное сообщение недоступно.');
        }
    }

    public static function mutate(int $userid, int $conversationid, int $taskid, string $action,
            int $messageid, string $text, int $expected): void {
        global $DB;
        communication::require_actor($userid, true);
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')
            ->get_lock($taskid ? 'learning-task:' . $taskid : 'chat:' . $conversationid, 10);
        if (!$lock) {
            throw new chat_input_error('Чат занят. Повторите действие.');
        }
        try {
            if ($taskid) {
                $conversationid = discussion::authorized_conversation($userid, $taskid);
            } else {
                communication::require_conversation($userid, $conversationid);
                if (!messaging::can_send_message_to_conversation($userid, $conversationid)) {
                    throw new chat_input_error('Изменение этого чата недоступно.');
                }
            }
            $message = self::visible($userid, $conversationid, [$messageid])[$messageid] ?? null;
            if (!$message) {
                throw new chat_input_error('Сообщение недоступно.');
            }
            $transaction = $DB->start_delegated_transaction();
            $meta = $DB->get_record(self::TABLE, ['messageid' => $messageid]);
            $changes = (object)['messageid' => $messageid, 'conversationid' => $conversationid];
            if ($action === 'edit') {
                $text = trim($text);
                if ((int)$message->useridfrom !== $userid || (int)$message->fullmessageformat !== (int)FORMAT_PLAIN) {
                    throw new chat_input_error('Редактировать можно только свои текстовые сообщения.');
                }
                if ($text === '' || \core_text::strlen($text) > 4000) {
                    throw new chat_input_error('Введите от 1 до 4000 символов.');
                }
                if ((int)($meta->revision ?? 0) !== $expected) {
                    throw new chat_input_error('Сообщение уже изменилось. Обновите историю.');
                }
                // Moodle 5.1 has no message edit writer. Keep the native plain-text fields coherent.
                $DB->update_record('messages', (object)['id' => $messageid,
                    'fullmessage' => $text, 'smallmessage' => $text, 'fullmessagehtml' => '']);
                $changes->revision = $expected + 1;
            } else if ($action === 'pin') {
                $DB->set_field(self::TABLE, 'pinned', 0, ['conversationid' => $conversationid, 'pinned' => 1]);
                $changes->pinned = 1;
            } else if ($action === 'unpin') {
                $changes->pinned = 0;
            } else {
                throw new \invalid_parameter_exception('Неизвестное действие с сообщением.');
            }
            if ($meta) {
                $changes->id = $meta->id;
                $DB->update_record(self::TABLE, $changes);
            } else {
                $DB->insert_record(self::TABLE, $changes);
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            if (isset($transaction)) { $transaction->rollback($e); }
            throw $e;
        } finally {
            $lock->release();
        }
    }

    /** Null means the pinned message is absent or hidden for this person. */
    public static function pinned(int $userid, int $conversationid): ?array {
        global $DB;
        $message = $DB->get_record_sql("SELECT m.id, m.smallmessage
            FROM {local_ustar_chat_message} e JOIN {messages} m ON m.id = e.messageid AND m.conversationid = e.conversationid
            WHERE e.conversationid = :conversation AND e.pinned = 1 AND NOT EXISTS (
                SELECT 1 FROM {message_user_actions} d WHERE d.messageid = m.id AND d.userid = :actor AND d.action = :deleted)",
            ['conversation' => $conversationid, 'actor' => $userid, 'deleted' => messaging::MESSAGE_ACTION_DELETED]);
        return $message ? ['id' => (int)$message->id, 'text' => self::snippet($message)] : null;
    }
}
