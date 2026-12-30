<?php
namespace local_ustar;

use core_message\api as messaging;
use local_ustar\briefing\meetings;
use local_ustar\task_workspace\{discussion, service, task_people};

defined('MOODLE_INTERNAL') || die();

/** In-app previews from the original message and notification records. */
final class workplace_attention {
    public const VERSION = '20261229-qa04.1';
    private const WINDOW = 120;
    private const LIMIT = 8;

    public static function allowed(int $actor): bool {
        return !view_as::active() && team_access::active_actor($actor)
            && has_capability('local/ustar:use', \context_system::instance(), $actor);
    }

    public static function counts(int $actor): array {
        global $CFG, $DB;
        $counts = communication::counts($actor) + ['tasks' => 0, 'taskchats' => 0];
        $workplace = service::available();
        if (empty($CFG->messaging)) {
            $counts['messages'] = 0;
        } else {
            $threads = self::unread_workplace_threads($actor, $workplace);
            $counts['messages'] += $threads['channels'];
            $counts['taskchats'] = $threads['taskchats'];
        }
        if ($workplace) {
            $type = $DB->sql_like('eventtype', ':taskkind');
            $counts['tasks'] = $DB->count_records_select('local_ustar_notifications',
                "userid = :taskreader AND status = 'unread' AND $type",
                ['taskreader' => $actor, 'taskkind' => $DB->sql_like_escape('task_') . '%']);
        }
        return $counts;
    }

    /** Initial task-chat badge, after any current thread read, without recounting ordinary dialogs. */
    public static function taskchat_count(int $actor): int {
        global $CFG;
        if (empty($CFG->messaging) || !self::allowed($actor) || !service::available()) {
            return 0;
        }
        return self::unread_workplace_threads($actor, true, false)['taskchats'];
    }

    private static function channels(int $actor): array {
        return ["SELECT c.id, 0 AS taskid
                   FROM {" . chat_channels::MEMBERS . "} cm
                   JOIN {message_conversations} c ON c.id = cm.conversationid
                  WHERE cm.userid = :channelreader AND c.component IS NULL AND c.itemtype = :channelmarker
                    AND c.type = :grouptype AND c.enabled = :disabled AND c.contextid = :channelcontext",
            ['channelreader' => $actor, 'channelmarker' => chat_channels::MARKER,
                'grouptype' => messaging::MESSAGE_CONVERSATION_TYPE_GROUP,
                'disabled' => messaging::MESSAGE_CONVERSATION_DISABLED, 'channelcontext' => \context_system::instance()->id]];
    }

    private static function unread(int $actor): array {
        return ["m.useridfrom <> :sender AND NOT EXISTS (
            SELECT 1 FROM {message_user_actions} a WHERE a.messageid = m.id
                AND a.userid = :actor AND a.action IN (:readmark, :deletedmark))",
            ['sender' => $actor, 'actor' => $actor, 'readmark' => messaging::MESSAGE_ACTION_READ,
                'deletedmark' => messaging::MESSAGE_ACTION_DELETED]];
    }

    private static function workplace_scope(int $actor, bool $workplace, bool $includechannels = true): array {
        global $DB;
        $parts = [];
        $params = [];
        if ($includechannels && $DB->get_manager()->table_exists(new \xmldb_table(chat_channels::MEMBERS))) {
            [$channels, $params] = self::channels($actor);
            $parts[] = $channels;
        }
        if ($workplace) {
            // Match the same explicit audience as a task chat push and recheck object access below.
            $parts[] = "SELECT c.id, t.id AS taskid FROM {message_conversations} c
                  JOIN {local_ustar_learning_tasks} t ON t.id = c.itemid
                 WHERE c.component IS NULL AND c.itemtype = :taskmarker AND c.type = :taskgroup
                   AND c.enabled = :taskdisabled AND c.contextid = :taskcontext
                   AND t.privacy = :privacy AND t.archivedat = 0
                   AND (t.assigneeid = :assignee OR t.assignerid = :assigner OR EXISTS (
                       SELECT 1 FROM {" . task_people::TABLE . "} tp WHERE tp.taskid = t.id AND tp.userid = :participant))";
            $params += ['taskmarker' => discussion::ITEMTYPE, 'taskgroup' => messaging::MESSAGE_CONVERSATION_TYPE_GROUP,
                'taskdisabled' => messaging::MESSAGE_CONVERSATION_DISABLED, 'taskcontext' => \context_system::instance()->id,
                'privacy' => learning_tasks::PRIVACY_ASSIGNED, 'assignee' => $actor, 'assigner' => $actor, 'participant' => $actor];
        }
        return [implode(' UNION ALL ', $parts), $params];
    }

    private static function unread_workplace_threads(int $actor, bool $workplace, bool $includechannels = true): array {
        global $DB;
        $counts = ['channels' => 0, 'taskchats' => 0];
        [$scope, $params] = self::workplace_scope($actor, $workplace, $includechannels);
        if ($scope === '') {
            return $counts;
        }
        // Match the high-water read behavior used in the channel and task inboxes.
        $rows = $DB->get_records_sql("SELECT allowed.id, allowed.taskid
              FROM ($scope) allowed
              JOIN LATERAL (SELECT m.id FROM {messages} m
                    WHERE m.conversationid = allowed.id AND m.useridfrom <> :sender AND NOT EXISTS (
                        SELECT 1 FROM {message_user_actions} d WHERE d.messageid = m.id
                            AND d.userid = :deletedreader AND d.action = :deletedmark)
                    ORDER BY m.timecreated DESC, m.id DESC LIMIT 1) latest ON TRUE
             WHERE NOT EXISTS (SELECT 1 FROM {message_user_actions} r WHERE r.messageid = latest.id
                                  AND r.userid = :reader AND r.action = :readmark)",
            $params + ['sender' => $actor, 'deletedreader' => $actor, 'deletedmark' => messaging::MESSAGE_ACTION_DELETED,
                'reader' => $actor, 'readmark' => messaging::MESSAGE_ACTION_READ]);
        foreach ($rows as $row) {
            if (!$row->taskid) {
                $counts['channels']++;
            } else if (discussion::readable($actor, (int)$row->taskid)) {
                $counts['taskchats']++;
            }
        }
        return $counts;
    }

    private static function messages(int $actor, int $since): array {
        global $DB, $CFG;
        if (empty($CFG->messaging)) {
            return [];
        }
        $scope = "SELECT c.id, 0 AS taskid FROM {message_conversation_members} cm
                    JOIN {message_conversations} c ON c.id = cm.conversationid
                   WHERE cm.userid = :member AND c.enabled = :enabled";
        $params = ['member' => $actor, 'enabled' => messaging::MESSAGE_CONVERSATION_ENABLED];
        [$workplace, $workparams] = self::workplace_scope($actor, service::available());
        if ($workplace !== '') {
            $scope .= " UNION ALL $workplace";
            $params += $workparams;
        }
        [$unread, $actions] = self::unread($actor);
        $rows = $DB->get_records_sql("SELECT lastmessage.id, allowed.id AS conversationid, allowed.taskid,
                   lastmessage.useridfrom, lastmessage.smallmessage, lastmessage.timecreated
              FROM ($scope) allowed
              JOIN LATERAL (SELECT m.id, m.useridfrom, m.smallmessage, m.timecreated FROM {messages} m
                    WHERE m.conversationid = allowed.id AND m.timecreated >= :since AND $unread
                    ORDER BY m.timecreated DESC, m.id DESC LIMIT 1) lastmessage ON TRUE
             ORDER BY lastmessage.timecreated DESC, lastmessage.id DESC",
            $params + $actions + ['since' => $since], 0, self::LIMIT);
        if (!$rows) {
            return [];
        }
        $names = service::names(array_column($rows, 'useridfrom'));
        $events = [];
        foreach ($rows as $row) {
            $conversation = (int)$row->conversationid;
            $task = (int)$row->taskid;
            if (($task && !discussion::readable($actor, $task)) || chat_preferences::muted($actor, $conversation, $task)) {
                continue;
            }
            $events[] = [
                'key' => 'message-' . $row->id, 'kind' => 'message', 'label' => $task ? 'Чат задачи' : 'Сообщение',
                'title' => self::plain($names[$row->useridfrom] ?? 'Сообщение', 90),
                'text' => self::plain((string)$row->smallmessage, 155) ?: 'Открыть сообщение',
                'created' => (int)$row->timecreated, 'conversation' => $conversation, 'task' => $task,
                'url' => ($task ? discussion::url($task) : new \moodle_url('/local/ustar/messages.php',
                    ['conversationid' => $conversation]))->out(false),
            ];
        }
        return $events;
    }

    private static function plain(string $text, int $limit): string {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        return \core_text::strlen($text) > $limit ? \core_text::substr($text, 0, $limit - 1) . '…' : $text;
    }

    private static function local_event(int $actor, object $record): array {
        $kind = match (true) {
            str_starts_with($record->eventtype, 'task_') => 'task',
            str_starts_with($record->eventtype, 'meeting_') => 'meeting',
            default => 'notice',
        };
        $label = ['task' => 'Задачи', 'meeting' => 'Встреча', 'notice' => 'Академия'][$kind];
        $title = $kind === 'notice' ? 'Новое уведомление' : $record->subject;
        $text = '';
        $url = new \moodle_url('/local/ustar/notifications.php');
        parse_str((string)parse_url((string)$record->actionurl, PHP_URL_QUERY), $query);
        if ($kind === 'task') {
            $task = communication::task_notification_target($actor, $record);
            if ($task) {
                $text = $task->title;
                $url = new \moodle_url('/local/ustar/tasks.php', ['taskid' => (int)$task->id], 'uw-detail');
            }
        } else if ($kind === 'meeting' && !empty($query['meetingid'])) {
            $id = (int)$query['meetingid'];
            try {
                $meeting = meetings::detail($actor, $id)['meeting'];
                $text = $meeting->title . ' · ' . userdate((int)$meeting->startat, '%d.%m %H:%M');
                $url = new \moodle_url('/local/ustar/tasks.php', ['view' => 'meetings', 'meetingid' => $id]);
            } catch (\required_capability_exception $error) {
                // The recipient may have since been removed, so keep the original generic notice.
            }
        }
        return [
            'key' => 'local-' . $record->id, 'kind' => $kind, 'label' => $label, 'title' => self::plain($title, 95),
            'text' => self::plain($text, 155), 'noticeid' => (int)$record->id, 'source' => 'local',
            'created' => (int)$record->timecreated, 'url' => $url->out(false),
        ];
    }

    public static function recent(int $actor, int $since): array {
        global $DB;
        $since = max(time() - self::WINDOW, $since);
        $events = self::messages($actor, $since);
        if ($DB->get_manager()->table_exists(new \xmldb_table('local_ustar_notifications'))) {
            $local = $DB->get_records_select('local_ustar_notifications',
                "userid = :actor AND status = 'unread' AND timecreated >= :since",
                ['actor' => $actor, 'since' => $since], 'timecreated DESC, id DESC',
                'id,eventtype,subject,actionurl,idempotencykey,timecreated', 0, self::LIMIT);
            foreach ($local as $record) {
                $events[] = self::local_event($actor, $record);
            }
        }
        $native = $DB->get_records_select('notifications',
            'useridto = :actor AND timeread IS NULL AND timecreated >= :since',
            ['actor' => $actor, 'since' => $since], 'timecreated DESC, id DESC',
            'id,subject,timecreated', 0, self::LIMIT);
        foreach ($native as $notice) {
            $events[] = [
                'key' => 'moodle-' . $notice->id, 'kind' => 'notice', 'label' => 'Академия',
                'title' => self::plain((string)$notice->subject, 95) ?: 'Новое уведомление', 'text' => '',
                'noticeid' => (int)$notice->id, 'source' => 'moodle',
                'created' => (int)$notice->timecreated, 'url' => (new \moodle_url('/local/ustar/notifications.php'))->out(false),
            ];
        }
        usort($events, static fn(array $a, array $b): int => $b['created'] <=> $a['created']);
        return array_slice($events, 0, self::LIMIT);
    }
}
