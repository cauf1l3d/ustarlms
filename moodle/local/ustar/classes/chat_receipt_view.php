<?php
namespace local_ustar;

use core_message\api as messaging;
use local_ustar\task_workspace\discussion;

defined('MOODLE_INTERNAL') || die();

/** A projection of Moodle read actions for messages the viewer sent. */
final class chat_receipt_view {
    public static function states(int $userid, int $conversationid, array $ids): array {
        global $DB;
        if (!$ids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'receipt');
        $rows = $DB->get_records_sql("SELECT m.id, CASE WHEN EXISTS (
                SELECT 1 FROM {message_user_actions} a WHERE a.messageid = m.id
                    AND a.action = :read AND a.userid <> m.useridfrom) THEN 1 ELSE 0 END AS seen
            FROM {messages} m WHERE m.id $in AND m.useridfrom = :author AND m.conversationid = :conversation",
            $params + ['author' => $userid, 'conversation' => $conversationid, 'read' => messaging::MESSAGE_ACTION_READ]);
        return array_map(static fn($row) => (bool)$row->seen, $rows);
    }

    public static function details(int $userid, int $conversationid, int $taskid, int $messageid): array {
        global $DB;
        communication::require_actor($userid);
        if ($taskid) {
            $conversationid = discussion::authorized_conversation($userid, $taskid);
        } else {
            communication::require_conversation($userid, $conversationid);
        }
        $message = chat_actions::visible($userid, $conversationid, [$messageid])[$messageid] ?? null;
        if (!$message || (int)$message->useridfrom !== $userid) {
            throw new chat_access_exception('Сведения о прочтении доступны автору сообщения.');
        }
        $fields = 'u.' . implode(', u.', \core_user\fields::get_name_fields());
        $membertable = chat_channels::identify($conversationid) ? chat_channels::MEMBERS : 'message_conversation_members';
        $membership = $taskid ? '' : 'AND EXISTS (
            SELECT 1 FROM {' . $membertable . '} member
            WHERE member.conversationid = :conversation AND member.userid = a.userid)';
        $params = ['message' => $messageid, 'read' => messaging::MESSAGE_ACTION_READ, 'author' => $userid];
        if (!$taskid) {
            $params['conversation'] = $conversationid;
        }
        $rows = $DB->get_records_sql("SELECT a.userid, a.timecreated, $fields
            FROM {message_user_actions} a JOIN {user} u ON u.id = a.userid
            WHERE a.messageid = :message AND a.action = :read AND a.userid <> :author
                AND u.deleted = 0 AND u.suspended = 0 $membership
            ORDER BY a.timecreated DESC, a.userid", $params, 0, chat_groups::MAX_MEMBERS + 1);
        $readers = [];
        foreach ($rows as $row) {
            if ($taskid && !discussion::readable((int)$row->userid, $taskid)) {
                continue;
            }
            $readers[] = ['name' => fullname($row), 'time' => userdate((int)$row->timecreated, '%d.%m.%Y %H:%M')];
        }
        return ['readers' => array_slice($readers, 0, chat_groups::MAX_MEMBERS),
            'limited' => count($rows) > chat_groups::MAX_MEMBERS];
    }
}
