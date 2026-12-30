<?php
namespace local_ustar;

use core_message\api as messaging;
use local_ustar\task_workspace\discussion;

defined('MOODLE_INTERNAL') || die();

/**
 * USTAR presentation layer for Moodle core messaging/notifications.
 *
 * Conversation membership, visibility, deletion state, privacy and message
 * sending are delegated to Moodle's core_message API. USTAR owns only the
 * presentation layer.
 */
final class communication {
    public const ASSET_VERSION = '20261229-qa04.1';
    public const ATTACHMENT_PLACEHOLDER = 'Вложения';

    public static function counts(int $userid): array {
        global $DB;

        $targettable = $DB->get_manager()->table_exists(new \xmldb_table('local_ustar_notifications'));
        $unreadnotifications = (int)$DB->count_records_select(
            'notifications', 'useridto = :userid AND timeread IS NULL', ['userid' => $userid]);
        if ($targettable) {
            $unreadnotifications += (int)$DB->count_records('local_ustar_notifications',
                ['userid' => $userid, 'status' => 'unread']);
        }

        $unreadconversations = 0;
        try {
            $user = \core_user::get_user($userid, '*', MUST_EXIST);
            $unreadconversations = (int)\core_message\api::count_unread_conversations($user);
        } catch (\Throwable $e) {
            // The shell must remain renderable when messaging is disabled.
            $unreadconversations = 0;
        }

        return [
            'messages' => $unreadconversations,
            'notifications' => $unreadnotifications,
        ];
    }

    /**
     * Build a readable conversation title using data already filtered by core_message.
     */
    private static function conversation_title(object $conversation, int $userid): string {
        $title = trim((string)($conversation->name ?? ''));
        if ($title !== '') {
            return $title;
        }

        $names = [];
        foreach (($conversation->members ?? []) as $member) {
            if (!is_object($member)) {
                continue;
            }
            $memberid = (int)($member->id ?? 0);
            if ($memberid === $userid && count($conversation->members ?? []) > 1) {
                continue;
            }
            $fullname = trim((string)($member->fullname ?? ''));
            if ($fullname === '') {
                $fullname = trim((string)($member->firstname ?? '') . ' ' . (string)($member->lastname ?? ''));
            }
            if ($fullname !== '') {
                $names[] = $fullname;
            }
        }

        return $names ? implode(', ', $names) : 'Личные заметки';
    }

    /** Private communication always uses the real session identity. */
    public static function require_actor(int $userid, bool $write = false): void {
        global $USER, $CFG, $DB;
        $user = $DB->get_record('user', ['id' => $userid], 'id,deleted,suspended');
        if ((int)$USER->id !== $userid || !$user || $user->deleted || $user->suspended
                || empty($CFG->messaging) || view_as::active() || !employment::is_active($userid)) {
            throw new \local_ustar\chat_access_exception('Общение недоступно для текущей учётной записи.');
        }
        require_capability('local/ustar:use', \context_system::instance(), $userid);
        if ($write) { require_capability('moodle/site:sendmessage', \context_system::instance(), $userid); }
    }

    public static function conversations(int $userid, int $limit = 50, int $offset = 0): array {
        self::require_actor($userid);
        $limit = max(1, min(100, $limit));
        $records = \core_message\api::get_conversations($userid, max(0, $offset), $limit);

        $rows = [];
        foreach ($records as $conversation) {
            if (!is_object($conversation) || empty($conversation->id)) {
                continue;
            }

            $last = null;
            if (!empty($conversation->messages) && is_array($conversation->messages)) {
                $last = reset($conversation->messages);
            }

            $preview = '';
            $timecreated = 0;
            if (is_object($last)) {
                $preview = shorten_text(strip_tags((string)($last->text ?? '')), 96);
                $timecreated = (int)($last->timecreated ?? 0);
            }

            $unread = max(0, (int)($conversation->unreadcount ?? 0));
            $conversationid = (int)$conversation->id;
            $peer = self::direct_peer($conversation, $userid);
            $rows[] = [
                'id' => $conversationid,
                'title' => self::conversation_title($conversation, $userid),
                'preview' => $preview,
                'isgroup' => (int)$conversation->type === messaging::MESSAGE_CONVERSATION_TYPE_GROUP,
                'membercount' => (int)($conversation->membercount ?? 0),
                'avatarurl' => $conversation->imageurl ?: ($peer->profileimageurlsmall ?? ''),
                'peerid' => (int)($peer->id ?? 0),
                'timecreated' => $timecreated,
                'time' => $timecreated > 0 ? userdate($timecreated, '%d.%m %H:%M') : '',
                'unread' => $unread,
                'hasunread' => $unread > 0,
                'cansend' => !empty($conversation->cansendmessagetoconversation),
                'url' => (new \moodle_url('/local/ustar/messages.php', [
                    'conversationid' => $conversationid,
                ]))->out(false),
            ];
        }

        return self::group_avatars($rows);
    }

    private static function direct_peer(object $conversation, int $userid): ?object {
        if ((int)$conversation->type !== messaging::MESSAGE_CONVERSATION_TYPE_INDIVIDUAL) {
            return null;
        }
        foreach ($conversation->members as $member) {
            if ((int)$member->id !== $userid) {
                return $member;
            }
        }
        return null;
    }

    public static function groups_by_title(int $userid, string $query, int $offset): array {
        global $DB;
        self::require_actor($userid);
        if (\core_text::strlen($query) < 2) {
            return [];
        }
        $like = $DB->sql_like('c.name', ':grouptitle', false);
        $groups = $DB->get_records_sql("SELECT c.id, c.name, (SELECT COUNT(1) FROM {message_conversation_members} g
             WHERE g.conversationid = c.id) AS membercount FROM {message_conversations} c
             WHERE c.type = :grouptype AND c.enabled = :active AND $like AND EXISTS (
                SELECT 1 FROM {message_conversation_members} m WHERE m.conversationid = c.id AND m.userid = :actor)
          ORDER BY c.name, c.id", ['grouptype' => messaging::MESSAGE_CONVERSATION_TYPE_GROUP,
                'active' => messaging::MESSAGE_CONVERSATION_ENABLED, 'actor' => $userid,
                'grouptitle' => '%' . $DB->sql_like_escape($query) . '%'], $offset, chat_history::PAGE_SIZE + 1);
        $previews = chat_history::previews($userid, array_keys($groups));
        $rows = [];
        foreach ($groups as $group) {
            $preview = $previews[$group->id] ?? null;
            $unread = $preview && (bool)$preview->hasunread;
            $rows[] = ['id' => (int)$group->id, 'title' => $group->name, 'isgroup' => true, 'membercount' => (int)$group->membercount,
                'url' => self::conversation_url((int)$group->id)->out(false),
                'preview' => $preview ? shorten_text(strip_tags($preview->smallmessage), 96) : '',
                'time' => $preview ? userdate((int)$preview->timecreated, '%d.%m %H:%M') : '',
                'hasunread' => $unread, 'unread' => 'Новое'];
        }
        return self::group_avatars($rows);
    }

    private static function group_avatars(array $rows): array {
        $avatars = chat_avatars::urls(array_column(array_filter($rows, static fn($row) => $row['isgroup']), 'id'));
        foreach ($rows as &$row) {
            $row['avatarurl'] = $avatars[$row['id']] ?? ($row['avatarurl'] ?? '');
        }
        return $rows;
    }

    public static function folder_conversations(int $userid, array $ids, int $offset, string $query): array {
        global $DB;
        self::require_actor($userid);
        if (!$ids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'folder');
        $groups = $DB->get_records_sql("SELECT c.id, c.name, c.type,
                (SELECT COUNT(1) FROM {message_conversation_members} g WHERE g.conversationid = c.id) AS membercount,
                (SELECT MIN(d.userid) FROM {message_conversation_members} d
                    WHERE d.conversationid = c.id AND d.userid <> :actor) AS peer
            FROM {message_conversations} c
            WHERE c.id $in AND c.enabled = :active AND EXISTS (
                SELECT 1 FROM {message_conversation_members} cm WHERE cm.conversationid = c.id AND cm.userid = :member)",
            $params + ['actor' => $userid, 'member' => $userid, 'active' => messaging::MESSAGE_CONVERSATION_ENABLED]);
        $previews = chat_history::previews($userid, array_keys($groups));
        $people = \core_message\helper::get_member_info($userid, array_unique(array_column(array_filter($groups,
            static fn($chat) => (int)$chat->type === messaging::MESSAGE_CONVERSATION_TYPE_INDIVIDUAL), 'peer')));
        $rows = [];
        foreach ($groups as $chat) {
            $group = (int)$chat->type === messaging::MESSAGE_CONVERSATION_TYPE_GROUP;
            $person = !$group ? ($people[$chat->peer] ?? null) : null;
            $preview = $previews[$chat->id] ?? null;
            $name = $person->fullname ?? ($chat->name ?: 'Личные заметки');
            $time = (int)($preview->timecreated ?? 0);
            $rows[] = ['id' => (int)$chat->id, 'title' => $name, 'isgroup' => $group, 'membercount' => (int)$chat->membercount,
                'avatarurl' => $person->profileimageurlsmall ?? '', 'peerid' => (int)($person->id ?? 0), 'preview' => $preview ? shorten_text(strip_tags($preview->smallmessage), 96) : '',
                'timecreated' => $time, 'time' => $time ? userdate($time, '%d.%m %H:%M') : '',
                'hasunread' => $preview && (bool)$preview->hasunread, 'unread' => 'Новое'];
        }
        if ($query !== '') {
            $term = self::position_search_term($query);
            $rows = array_filter(chat_lists::decorate_positions($rows), static fn(array $row): bool =>
                \core_text::strpos(\core_text::strtolower($row['title']), \core_text::strtolower($query)) !== false
                || ($term !== '' && \core_text::strpos(self::position_search_term($row['position'] ?? ''), $term) !== false));
        }
        usort($rows, static fn($a, $b) => [$b['timecreated'], $b['id']] <=> [$a['timecreated'], $a['id']]);
        return self::group_avatars(array_slice($rows, $offset, chat_history::PAGE_SIZE + 1));
    }

    public static function require_conversation(int $userid, int $conversationid): void {
        global $DB;
        self::require_actor($userid);
        $ordinary = $DB->record_exists('message_conversations', ['id' => $conversationid,
            'enabled' => messaging::MESSAGE_CONVERSATION_ENABLED]);
        $readable = $ordinary ? messaging::is_user_in_conversation($userid, $conversationid)
            : chat_channels::identify($conversationid) && chat_channels::role($userid, $conversationid) !== '';
        if (!$readable) {
            throw new \local_ustar\chat_access_exception('Чат недоступен.');
        }
    }

    public static function can_send(int $actor, int $conversation): bool {
        global $DB;
        if (chat_channels::identify($conversation)) {
            return chat_channels::may_publish($actor, $conversation);
        }
        return $DB->record_exists('message_conversations', [
            'id' => $conversation, 'enabled' => messaging::MESSAGE_CONVERSATION_ENABLED])
            && messaging::can_send_message_to_conversation($actor, $conversation);
    }

    public static function conversation_url(int $conversationid, array $params = []): \moodle_url {
        if ($conversationid && chat_channels::identify($conversationid)) {
            return chat_channels::url($conversationid, $params);
        }
        return new \moodle_url('/local/ustar/messages.php', $params + ['conversationid' => $conversationid]);
    }

    public static function conversation(int $userid, int $conversationid, int $offset = 0, int $before = 0,
            string $query = '', int $focus = 0): array {
        self::require_conversation($userid, $conversationid);
        if (chat_channels::identify($conversationid)) {
            return chat_channels::thread($userid, $conversationid, $before, $query, $focus);
        }
        $offset = max(0, min(100000, $offset));
        $conversation = messaging::get_conversation($userid, $conversationid,
            false, false, chat_groups::MAX_MEMBERS, 0, 1, 0, true);
        $members = [];
        foreach ($conversation->members as $member) {
            $members[(int)$member->id] = [
                'id' => (int)$member->id, 'fullname' => (string)$member->fullname,
                'removable' => (int)$member->id !== $userid,
            ];
        }
        $latest = !$offset && !$before && !$focus && $query === '';
        $window = chat_history::window($userid, $conversationid, $before ? 0 : $offset, $before, null, false, false, $query, [], $focus);
        if ($latest && messaging::can_mark_all_messages_as_read($userid, $conversationid)) {
            messaging::mark_all_messages_as_read($userid, $conversationid);
        }
        $params = $query === '' ? [] : ['find' => $query];
        return $window + [
            'id' => $conversationid, 'title' => self::conversation_title($conversation, $userid),
            'cansend' => !empty($conversation->cansendmessagetoconversation),
            'isgroup' => (int)$conversation->type === messaging::MESSAGE_CONVERSATION_TYPE_GROUP,
            'avatarurl' => chat_avatars::urls([$conversationid])[$conversationid] ?? (self::direct_peer($conversation, $userid)->profileimageurlsmall ?? ''),
            'members' => array_values($members), 'membercount' => (int)$conversation->membercount,
            'canmanage' => chat_groups::can_manage($userid, $conversationid),
            'isolder' => $offset > 0 || $before > 0 || $focus > 0, 'issearch' => $query !== '',
            'olderurl' => self::conversation_url($conversationid, $params + ['before' => $window['oldest']])->out(false),
            'newerurl' => self::conversation_url($conversationid, $params)->out(false),
        ];
    }

    public static function update(int $userid, int $conversationid, array $known, bool $read, array $revisions = [], array $quotes = []): array {
        self::require_conversation($userid, $conversationid);
        $channel = chat_channels::identify($conversationid);
        $window = chat_history::window($userid, $conversationid, 0, 0, $known, $read, $channel, '', $revisions, 0, $quotes);
        return $window + ['cansend' => $channel ? chat_channels::may_publish($userid, $conversationid)
            : messaging::can_send_message_to_conversation($userid, $conversationid),
            'olderurl' => self::conversation_url($conversationid, ['before' => $window['oldest']])->out(false)];
    }

    public static function send(int $userid, int $conversationid, string $message, array $uploads = [], string $requestid = '',
            int $taskid = 0, int $replyto = 0, int $feedpostid = 0, bool $autochannel = false): int {
        global $DB;
        self::require_actor($userid, true);
        $message = trim($message);
        if (($message === '' && !$uploads && !$feedpostid) || \core_text::strlen($message) > 4000) {
            throw new \invalid_parameter_exception('Напишите до 4000 символов или приложите файл.');
        }
        if ($requestid !== '' && !preg_match('/^[a-zA-Z0-9_-]{16,80}$/D', $requestid)) {
            throw new \invalid_parameter_exception('Некорректный идентификатор отправки.');
        }
        if ($uploads) {
            // Avoid scanning or hashing files for a destination the sender cannot access.
            // The locked checks below still decide whether the message can be committed.
            if ($taskid) {
                discussion::authorized_conversation($userid, $taskid);
            } else {
                self::require_conversation($userid, $conversationid);
                if (!self::can_send($userid, $conversationid)) {
                    throw new chat_input_error('Отправка в этот чат недоступна.');
                }
            }
            $uploads = chat_files::validate($uploads);
        }
        $recipient = $taskid ? 'task:' . $taskid : $conversationid;
        $payload = [$recipient, $message,
            array_map(static fn($file) => [$file['filename'], hash_file('sha256', $file['tmp'])], $uploads)];
        if ($replyto) {
            $payload[] = $replyto;
        }
        if ($feedpostid) {
            $payload[] = ['post' => $feedpostid, 'auto' => $autochannel];
        }
        $fingerprint = hash('sha256', json_encode($payload));
        $factory = \core\lock\lock_config::get_lock_factory('local_ustar');
        $chatlock = $factory->get_lock($taskid ? 'learning-task:' . $taskid : 'chat:' . $conversationid, 10);
        if (!$chatlock) { throw new \invalid_parameter_exception('Чат занят. Повторите отправку.'); }
        $actorlock = null;
        try {
            $actorlock = $factory->get_lock('chat-send:' . $userid, 10);
            if (!$actorlock) { throw new \invalid_parameter_exception('Отправка уже выполняется.'); }
            $channel = !$taskid && chat_channels::identify($conversationid);
            if (!$taskid && !self::can_send($userid, $conversationid)) {
                throw new chat_input_error('Отправка в этот чат недоступна.');
            }
            if ($feedpostid) {
                chat_feed_links::validate($userid, $conversationid, $feedpostid, $autochannel);
                if ($autochannel) {
                    $sent = $DB->get_field(chat_feed_links::TABLE, 'messageid',
                        ['postid' => $feedpostid, 'autochannelid' => $conversationid]);
                    if ($sent) {
                        return (int)$sent;
                    }
                }
            }
            $transaction = $DB->start_delegated_transaction();
            if ($taskid) {
                $conversationid = discussion::prepare_send($userid, $taskid);
            }
            // A bounded retry receipt is presentation metadata, not a parallel message store.
            $pref = $DB->get_field('user_preferences', 'value', ['userid' => $userid, 'name' => 'ustar_chat_receipts']);
            $receipts = json_decode($pref ?: '{}', true) ?: [];
            if ($requestid !== '' && isset($receipts[$requestid])) {
                if ($receipts[$requestid]['hash'] !== $fingerprint) {
                    throw new \invalid_parameter_exception('Эта отправка уже использована для другого сообщения.');
                }
                $id = (int)$receipts[$requestid]['id'];
                $transaction->allow_commit();
                return $id;
            }
            chat_actions::reply($userid, $conversationid, $replyto);
            // Native previews and providers see only a safe placeholder for linked publications.
            $body = $message !== '' ? $message : ($feedpostid ? chat_feed_links::PLACEHOLDER : self::ATTACHMENT_PLACEHOLDER);
            $id = match (true) {
                (bool)$taskid => discussion::send_native($userid, $conversationid, $body),
                $channel => chat_channels::send_native($userid, $conversationid, $body),
                default => (int)messaging::send_message_to_conversation($userid, $conversationid, $body, FORMAT_PLAIN)->id,
            };
            chat_files::store($id, $userid, $uploads);
            if ($feedpostid) {
                $DB->insert_record(chat_feed_links::TABLE, (object)['messageid' => $id, 'postid' => $feedpostid,
                    'autochannelid' => $autochannel ? $conversationid : null]);
            }
            if ($replyto) {
                $DB->insert_record(chat_actions::TABLE, (object)['messageid' => $id,
                    'conversationid' => $conversationid, 'replyto' => $replyto]);
            }
            if ($requestid !== '') {
                $receipts[$requestid] = ['id' => $id, 'hash' => $fingerprint];
                set_user_preference('ustar_chat_receipts', json_encode(array_slice($receipts, -30, null, true)), $userid);
            }
            webpush::enqueue($id, $userid, $conversationid, $taskid);
            $transaction->allow_commit();
            return $id;
        } catch (\Throwable $e) {
            if (isset($transaction)) { $transaction->rollback($e); }
            throw $e;
        } finally {
            if ($actorlock) { $actorlock->release(); }
            $chatlock->release();
        }
    }

    public static function start(int $userid, int $otheruserid, string $message = ''): int {
        self::require_actor($userid, true);
        $target = \core_user::get_user($otheruserid, 'id,deleted,suspended', MUST_EXIST);
        if ($target->deleted || $target->suspended || !employment::is_active($otheruserid)) {
            throw new \invalid_parameter_exception('Сотрудник недоступен для общения.');
        }

        if ($userid === $otheruserid) {
            $conversation = \core_message\api::get_self_conversation($userid);
            if (!$conversation) {
                throw new \moodle_exception('Unable to create self conversation.');
            }
            $conversationid = (int)$conversation->id;
        } else {
            if (!\core_message\api::can_send_message($otheruserid, $userid)) {
                throw new \moodle_exception('You cannot message this user.');
            }
            $conversationid = \core_message\api::get_conversation_between_users([$userid, $otheruserid]);
            if (!$conversationid) {
                $conversation = \core_message\api::create_conversation(
                    \core_message\api::MESSAGE_CONVERSATION_TYPE_INDIVIDUAL,
                    [$userid, $otheruserid]
                );
                $conversationid = (int)$conversation->id;
            }
        }

        if (trim($message) !== '') {
            self::send($userid, (int)$conversationid, $message);
        }

        return (int)$conversationid;
    }

    public static function search_users(int $userid, string $query): array {
        self::require_actor($userid);
        $query = \core_text::substr(trim($query), 0, 120);
        if (\core_text::strlen($query) < 2) {
            return [];
        }

        global $DB, $CFG;
        $context = \context_system::instance();
        $rows = [];
        // Search the employee directory before filtering for contact permission.
        // Core's first page can be consumed by contacts or non-employees.
        $fullname = $DB->sql_fullname('u.firstname', 'u.lastname');
        $condition = $DB->sql_like($fullname, ':query', false);
        $fields = implode(', u.', \core_user\fields::get_name_fields());
        $people = $DB->get_recordset_sql("SELECT u.id, u.$fields FROM {user} u
            WHERE u.deleted = 0 AND u.suspended = 0 AND u.confirmed = 1
              AND u.id > 1 AND u.id <> :actor AND u.id <> :guest AND $condition
            ORDER BY u.lastname, u.firstname, u.id",
            ['actor' => $userid, 'guest' => $CFG->siteguest,
             'query' => '%' . $DB->sql_like_escape($query) . '%']);
        try {
            foreach ($people as $person) {
                $id = (int)$person->id;
                if (!self::search_recipient_allowed($userid, $id, $context)) {
                    continue;
                }
                $rows[$id] = ['id' => $id, 'peerid' => $id, 'fullname' => fullname($person),
                    'initials' => ui::initials($person->firstname, $person->lastname)];
                if (count($rows) === 20) {
                    break;
                }
            }
        } finally {
            $people->close();
        }

        $structure = structure::get(structure::NAME_STRUCTURE);
        $positions = people::position_map($structure);
        $departments = people::department_map($structure);
        $term = self::position_search_term($query);
        $positionids = array_keys(array_filter($positions, static fn(array $position): bool => $term !== ''
            && (\core_text::strpos(self::position_search_term($position['name']), $term) !== false
                || \core_text::strpos(self::position_search_term((string)($departments[$position['department'] ?? '']['name'] ?? '')), $term) !== false)));
        if ($positionids && count($rows) < 20) {
            foreach (self::position_candidates($userid, $positionids) as $id => $person) {
                if (isset($rows[$id]) || !self::search_recipient_allowed($userid, $id, $context)) {
                    continue;
                }
                $positionid = people::position_id($id);
                if (!in_array($positionid, $positionids, true)) {
                    continue;
                }
                $details = \core_message\helper::search_get_user_details($person, ['fullname']);
                if (empty($details['fullname']) && !messaging::is_contact($userid, $id)) {
                    continue;
                }
                $rows[$id] = ['id' => $id, 'peerid' => $id, 'fullname' => $details['fullname'] ?? fullname($person),
                    'initials' => ui::initials($person->firstname, $person->lastname)];
                if (count($rows) === 20) {
                    break;
                }
            }
        }
        return chat_lists::decorate_positions(array_values(array_slice($rows, 0, 20)));
    }

    public static function department_users(int $userid, string $departmentid): array {
        self::require_actor($userid, true);
        $structure = structure::get(structure::NAME_STRUCTURE);
        $departments = people::department_map($structure);
        if (!isset($departments[$departmentid])) {
            throw new \invalid_parameter_exception('Выберите отдел.');
        }
        $positions = array_keys(array_filter(people::position_map($structure),
            static fn(array $position): bool => (string)($position['department'] ?? '') === $departmentid));
        $result = [];
        if (!$positions) {
            return [];
        }
        foreach (self::position_candidates($userid, $positions, chat_groups::MAX_MEMBERS + 1) as $id => $person) {
            if (!self::search_recipient_allowed($userid, $id, \context_system::instance())
                    || !in_array(people::position_id($id), $positions, true)) {
                continue;
            }
            $result[] = ['id' => $id, 'fullname' => fullname($person)];
            if (count($result) >= chat_groups::MAX_MEMBERS) {
                throw new \invalid_parameter_exception('Слишком много участников. Выберите коллег вручную.');
            }
        }
        return $result;
    }

    private static function position_search_term(string $value): string {
        return trim(preg_replace('/[\p{Z}\s\p{Pd}]+/u', ' ', str_replace('ё', 'е', \core_text::strtolower($value))));
    }

    private static function search_recipient_allowed(int $actor, int $recipient, \context_system $context): bool {
        global $DB;
        return $DB->record_exists('user', ['id' => $recipient, 'deleted' => 0, 'suspended' => 0, 'confirmed' => 1])
            && employment::is_active($recipient) && has_capability('local/ustar:use', $context, $recipient)
            && messaging::can_send_message($recipient, $actor);
    }

    /** Bound roster candidates before applying canonical identity and Moodle visibility checks. */
    private static function position_candidates(int $userid, array $positions, int $limit = 80): array {
        global $DB, $CFG;
        [$assigned, $assignedparams] = $DB->get_in_or_equal($positions, SQL_PARAMS_NAMED, 'assigned');
        [$legacy, $legacyparams] = $DB->get_in_or_equal($positions, SQL_PARAMS_NAMED, 'legacy');
        $names = implode(', u.', \core_user\fields::get_name_fields());
        $now = time();
        return $DB->get_records_sql("SELECT u.id, u.deleted, u.confirmed, u.suspended, u.auth, u.mnethostid, u.$names
              FROM {user} u
             WHERE u.id > 1 AND u.id <> :actor AND u.id <> :guest AND u.deleted = 0 AND u.suspended = 0 AND u.confirmed = 1
               AND (EXISTS (SELECT 1 FROM {local_ustar_assignments} a JOIN {local_ustar_staff_places} p ON p.id = a.staffplaceid
                             WHERE a.userid = u.id AND a.assignmenttype = 'primary' AND a.status = 'active'
                               AND (a.effectivefrom = 0 OR a.effectivefrom <= :starttime)
                               AND (a.effectiveto IS NULL OR a.effectiveto = 0 OR a.effectiveto > :endtime)
                               AND p.active = 1 AND p.positionid $assigned)
                OR (NOT EXISTS (SELECT 1 FROM {local_ustar_assignments} h WHERE h.userid = u.id)
                    AND EXISTS (SELECT 1 FROM {user_info_data} d JOIN {user_info_field} f ON f.id = d.fieldid
                                 WHERE d.userid = u.id AND f.shortname = 'ustar_position'
                                   AND TRIM(d.data) $legacy)))
          ORDER BY u.lastname, u.firstname, u.id", $assignedparams + $legacyparams
            + ['actor' => $userid, 'guest' => $CFG->siteguest, 'starttime' => $now, 'endtime' => $now], 0, $limit);
    }

    /** Resolve an existing task notice using the same current object visibility as task discussions. */
    public static function task_notification_target(int $userid, object $record): ?\stdClass {
        $event = (string)($record->eventtype ?? '');
        if (!str_starts_with($event, 'task_') || !learning_tasks::available()) {
            return null;
        }
        $address = (string)($record->actionurl ?? '');
        $path = (string)parse_url($address, PHP_URL_PATH);
        parse_str((string)parse_url($address, PHP_URL_QUERY), $params);
        $id = str_ends_with($path, '/local/ustar/tasks.php') && isset($params['taskid']) && is_scalar($params['taskid'])
            && ctype_digit((string)$params['taskid']) ? (int)$params['taskid'] : 0;
        if (!$id) {
            // Legacy links contain only a tab; the stored event key names the exact task.
            $key = (string)($record->idempotencykey ?? '');
            $pattern = match ($event) {
                'task_assigned' => '/\Atask-assigned:([1-9][0-9]*)\z/',
                'task_revised' => '/\Atask-revised:([1-9][0-9]*):[0-9]+\z/',
                'task_reassigned' => '/\Atask-reassigned-old:([1-9][0-9]*):[0-9]+\z/',
                'task_sent_for_review' => '/\Atask-review:([1-9][0-9]*):[0-9]+\z/',
                default => null,
            };
            if ($pattern && preg_match($pattern, $key, $match)) {
                $id = (int)$match[1];
            } else if (preg_match('/\Atask-event:([1-9][0-9]*):([a-z_]+):[0-9]+\z/', $key, $match)
                    && $match[2] === $event) {
                $id = (int)$match[1];
            }
        }
        return $id ? discussion::readable($userid, $id) : null;
    }

    public static function notifications(int $userid, int $limit = 100, ?array $before = null): array {
        global $DB, $USER;
        $limit = max(1, min(200, $limit));
        // Merge both inboxes in (time DESC, id DESC, source ASC) order. New arrivals cannot shift older pages.
        $page = static function(string $source) use ($DB, $userid, $limit, $before): array {
            $local = $source === 'local';
            $where = $local ? 'userid = ?' : 'useridto = ?';
            $params = [$userid];
            if ($before) {
                $op = strcmp($source, $before['source']) > 0 ? '<=' : '<';
                $where .= " AND (timecreated < ? OR (timecreated = ? AND id {$op} ?))";
                array_push($params, $before['time'], $before['time'], $before['id']);
            }
            return $DB->get_records_select($local ? 'local_ustar_notifications' : 'notifications',
                $where, $params, 'timecreated DESC, id DESC', '*', 0, $limit);
        };
        $rows = [];
        $canack = (int)($USER->id ?? 0) === $userid && connect\notification_acknowledgement::available();
        if ($DB->get_manager()->table_exists(new \xmldb_table('local_ustar_notifications'))) {
            $records = $page('local');
            // The key ties legacy notification rows to an exact request and
            // recipient. Fetch all candidates at once, then verify the type.
            $registrationids = [];
            foreach ($records as $record) {
                if ((string)$record->eventtype === 'registration_requested'
                        && preg_match('/^registration-requested:([1-9][0-9]*):' . $userid . '$/',
                            (string)$record->idempotencykey, $match)) {
                    $registrationids[] = (int)$match[1];
                }
            }
            $requests = [];
            if ($registrationids) {
                $requests = $DB->get_records_list('local_ustar_staff_requests', 'id',
                    array_values(array_unique($registrationids)));
            }
            $departmentmap = $registrationids
                ? people::department_map(structure::get(structure::NAME_STRUCTURE)) : [];
            $canreview = has_capability('local/ustar:hrmanage', \context_system::instance(), $userid)
                && has_capability('local/ustar:approveregistration', \context_system::instance(), $userid)
                && team_access::active_actor($userid);
            foreach ($records as $record) {
                $actionurl = clean_param((string)$record->actionurl, PARAM_URL);
                $message = (string)$record->message;
                if ($task = self::task_notification_target($userid, $record)) {
                    $actionurl = (new \moodle_url('/local/ustar/tasks.php', ['taskid' => (int)$task->id], 'uw-detail'))->out(false);
                }
                $eventlabel = (string)$record->eventtype === 'registration_requested'
                    ? 'Регистрация сотрудника' : 'Уведомление Академии';
                if ((string)$record->eventtype === 'registration_requested') {
                    $actionurl = '';
                    $message = 'Заявка на регистрацию сотрудника.';
                    if ($canreview && preg_match('/^registration-requested:([1-9][0-9]*):' . $userid . '$/',
                            (string)$record->idempotencykey, $match)) {
                        $requestid = (int)$match[1];
                        $request = $requests[$requestid] ?? null;
                        if ($request && (string)$request->requesttype === staffing_requests::TYPE_REGISTRATION) {
                            $metadata = json_decode((string)($record->metadatajson ?? ''), true);
                            $snapshot = is_array($metadata) && (int)($metadata['version'] ?? 0) === 1
                                && (int)($metadata['requestid'] ?? 0) === $requestid
                                && (string)($metadata['departmentid'] ?? '') === (string)$request->departmentid
                                ? trim((string)($metadata['departmentname'] ?? '')) : '';
                            $department = $snapshot !== '' ? $snapshot
                                : (string)($departmentmap[(string)$request->departmentid]['name']
                                    ?? 'Подразделение недоступно');
                            $fullname = trim((string)$request->lastname . ' ' . (string)$request->firstname);
                            $message = ($fullname !== '' ? $fullname : 'Сотрудник')
                                . ' указал подразделение «' . $department . '» для подтверждения HRD.';
                            $actionurl = (new \moodle_url('/local/ustar/staffing.php',
                                ['requestid' => $requestid], 'request-' . $requestid))->out(false);
                        }
                    }
                }
                $unread = (string)$record->status === 'unread';
                $acknowledged = (string)$record->status === 'acknowledged';
                $rows[] = [
                    'id' => (int)$record->id,
                    'source' => 'local',
                    'timecreated' => (int)$record->timecreated,
                    'subject' => (string)$record->subject,
                    'message' => shorten_text(strip_tags($message), 220),
                    'eventlabel' => $eventlabel,
                    'severity' => (string)$record->severity,
                    'unread' => $unread,
                    'read' => !$unread,
                    'acknowledged' => $acknowledged,
                    'canack' => $canack && in_array((string)$record->status, ['unread', 'read'], true),
                    'acktime' => $acknowledged && (int)$record->ackat > 0
                        ? userdate((int)$record->ackat, '%d.%m.%Y %H:%M') : '',
                    'time' => userdate((int)$record->timecreated, '%d.%m.%Y %H:%M'),
                    'hasurl' => $actionurl !== '',
                    'url' => $actionurl,
                    'urlname' => 'Открыть действие',
                ];
            }
        }

        $records = $page('moodle');

        foreach ($records as $record) {
            $contexturl = clean_param((string)$record->contexturl, PARAM_URL);
            $rows[] = [
                'id' => (int)$record->id,
                'source' => 'moodle',
                'timecreated' => (int)$record->timecreated,
                'subject' => trim((string)$record->subject) ?: 'Уведомление',
                'message' => shorten_text(strip_tags((string)($record->smallmessage ?: $record->fullmessage)), 220),
                'eventlabel' => 'Уведомление Академии',
                'unread' => empty($record->timeread),
                'read' => !empty($record->timeread),
                'acknowledged' => false,
                'canack' => false,
                'acktime' => '',
                'time' => userdate((int)$record->timecreated, '%d.%m.%Y %H:%M'),
                'hasurl' => $contexturl !== '',
                'url' => $contexturl,
                'urlname' => trim((string)$record->contexturlname) ?: 'Открыть',
            ];
        }
        usort($rows, static fn(array $a, array $b): int =>
            $b['timecreated'] <=> $a['timecreated'] ?: $b['id'] <=> $a['id'] ?: strcmp($a['source'], $b['source']));
        return array_slice($rows, 0, $limit);
    }

    public static function mark_notification(int $userid, int $notificationid, string $source = 'local'): void {
        global $DB;
        if (!in_array($source, ['local', 'moodle'], true)) {
            throw new \invalid_parameter_exception('Unknown notification source');
        }
        if ($source === 'local') {
            if (!$DB->get_manager()->table_exists(new \xmldb_table('local_ustar_notifications'))) {
                throw new \invalid_parameter_exception('Local notifications are unavailable');
            }
            $DB->get_record('local_ustar_notifications', ['id' => $notificationid, 'userid' => $userid], 'id', MUST_EXIST);
            // Reading never downgrades a concurrently committed acknowledgement.
            $DB->execute('UPDATE {local_ustar_notifications} SET status = :readstatus, timemodified = :modified
                WHERE id = :id AND userid = :userid AND status = :unread',
                ['readstatus' => 'read', 'modified' => time(), 'id' => $notificationid,
                    'userid' => $userid, 'unread' => 'unread']);
            return;
        }
        $record = $DB->get_record(
            'notifications',
            ['id' => $notificationid, 'useridto' => $userid],
            '*',
            MUST_EXIST
        );
        if (empty($record->timeread)) {
            \core_message\api::mark_notification_as_read($record);
        }
    }

    public static function mark_all_notifications(int $userid): void {
        global $DB;
        if ($DB->get_manager()->table_exists(new \xmldb_table('local_ustar_notifications'))) {
            $DB->set_field_select(
                'local_ustar_notifications', 'timemodified', time(), 'userid = :userid AND status = :status',
                ['userid' => $userid, 'status' => 'unread']
            );
            $DB->set_field_select(
                'local_ustar_notifications', 'status', 'read', 'userid = :userid AND status = :status',
                ['userid' => $userid, 'status' => 'unread']
            );
        }
        \core_message\api::mark_all_notifications_as_read($userid);
    }
}
