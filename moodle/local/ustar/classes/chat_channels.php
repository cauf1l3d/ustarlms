<?php
namespace local_ustar;

use core_message\api as messaging;
use local_ustar\task_workspace\discussion;

defined('MOODLE_INTERNAL') || die();

/** Publisher-only native conversations. Core membership exists only while the authorized writer sends. */
final class chat_channels {
    public const MARKER = 'local_ustar_channel';
    public const MEMBERS = 'local_ustar_channel_member';
    public const CREATE_PREFIX = 'ustar_channel_created_';

    public static function identify(int $id): bool {
        global $DB;
        return $DB->record_exists('message_conversations', [
            'id' => $id, 'itemtype' => self::MARKER, 'component' => null,
            'enabled' => messaging::MESSAGE_CONVERSATION_DISABLED, 'type' => messaging::MESSAGE_CONVERSATION_TYPE_GROUP,
            'contextid' => \context_system::instance()->id,
        ]);
    }

    public static function role(int $user, int $id): string {
        global $DB;
        if (!team_access::active_actor($user) || view_as::active()) {
            return '';
        }
        return (string)$DB->get_field(self::MEMBERS, 'role', ['userid' => $user, 'conversationid' => $id]);
    }

    public static function may_publish(int $user, int $id): bool {
        return in_array(self::role($user, $id), ['owner', 'editor'], true)
            && has_capability('moodle/site:sendmessage', \context_system::instance(), $user);
    }

    public static function member_ids(int $id): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_select(self::MEMBERS, 'userid', 'conversationid = :channel', ['channel' => $id]));
    }

    public static function create(int $actor, string $name, array $members, string $request): int {
        global $DB;
        communication::require_actor($actor, true);
        $name = trim(clean_param($name, PARAM_TEXT));
        if ($name === '' || \core_text::strlen($name) > 100 || !preg_match('/\A[a-z0-9]{32}\z/D', $request)) {
            throw new chat_input_error('Введите название канала и повторно откройте форму при ошибке.');
        }
        $members = self::eligible($actor, $members);
        $pref = self::CREATE_PREFIX . $request;
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('channel-create:' . $actor . ':' . $request, 10);
        if (!$lock) { throw new chat_input_error('Канал создаётся. Повторите действие.'); }
        try {
            $previous = (int)$DB->get_field('user_preferences', 'value', ['name' => $pref, 'userid' => $actor]);
            if ($previous && self::identify($previous) && self::role($actor, $previous) === 'owner') {
                return $previous;
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                $channel = messaging::create_conversation(messaging::MESSAGE_CONVERSATION_TYPE_GROUP, [], $name,
                    messaging::MESSAGE_CONVERSATION_DISABLED, null, self::MARKER, $actor, \context_system::instance()->id);
                self::add_member((int)$channel->id, $actor, 'owner');
                foreach ($members as $userid) {
                    self::add_member((int)$channel->id, $userid, 'reader');
                }
                set_user_preference($pref, (string)$channel->id, $actor);
                $transaction->allow_commit();
                return (int)$channel->id;
            } catch (\Throwable $error) {
                $transaction->rollback($error);
            }
        } finally {
            $lock->release();
        }
    }

    private static function add_member(int $id, int $userid, string $role): void {
        global $DB;
        $DB->insert_record(self::MEMBERS, (object)['conversationid' => $id, 'userid' => $userid, 'role' => $role]);
    }

    private static function eligible(int $actor, array $members): array {
        $members = array_values(array_diff(array_unique(array_map('intval', $members)), [$actor]));
        if (count($members) >= chat_groups::MAX_MEMBERS) {
            throw new chat_input_error('В канале может быть не более 100 участников.');
        }
        foreach ($members as $id) {
            if (!accounts::participates($id) || !has_capability('local/ustar:use', \context_system::instance(), $id)
                    || !messaging::can_send_message($id, $actor)) {
                throw new chat_input_error('Один из выбранных участников недоступен.');
            }
        }
        return $members;
    }

    public static function change(int $actor, int $id, string $action, array $members): void {
        global $DB;
        communication::require_actor($actor, $action !== 'channelleave');
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('chat:' . $id, 10);
        if (!$lock) { throw new chat_input_error('Канал занят. Повторите действие.'); }
        try {
            $role = self::role($actor, $id);
            if ($action === 'channelleave' && self::identify($id) && $role !== '' && $role !== 'owner') {
                $DB->delete_records(self::MEMBERS, ['conversationid' => $id, 'userid' => $actor]);
                return;
            }
            if (!self::identify($id) || $role !== 'owner') {
                throw new chat_access_exception('Управление этим каналом недоступно.');
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                if ($action === 'channeladd') {
                    $existing = self::member_ids($id);
                    $new = array_diff(self::eligible($actor, $members), $existing);
                    if (count($existing) + count($new) > chat_groups::MAX_MEMBERS) {
                        throw new chat_input_error('В канале может быть не более 100 участников.');
                    }
                    foreach ($new as $userid) {
                        self::add_member($id, $userid, 'reader');
                    }
                } else {
                    $target = (int)($members[0] ?? 0);
                    $conditions = ['conversationid' => $id, 'userid' => $target];
                    if ($target === $actor || !$DB->record_exists(self::MEMBERS, $conditions)) {
                        throw new chat_input_error('Выберите участника канала.');
                    }
                    if ($action === 'channelremove') {
                        $DB->delete_records(self::MEMBERS, $conditions);
                    } else if (in_array($action, ['channeledit', 'channelread'], true)) {
                        $DB->set_field(self::MEMBERS, 'role', $action === 'channeledit' ? 'editor' : 'reader', $conditions);
                    } else {
                        throw new chat_input_error('Неизвестное действие.');
                    }
                }
                $transaction->allow_commit();
            } catch (\Throwable $error) {
                $transaction->rollback($error);
            }
        } finally {
            $lock->release();
        }
    }

    public static function send_native(int $actor, int $channel, string $body): int {
        global $DB;
        if ($DB->record_exists('message_conversation_members', ['conversationid' => $channel])) {
            throw new \coding_exception('Unexpected permanent channel conversation membership.');
        }
        return discussion::send_native($actor, $channel, $body);
    }

    public static function list_for(int $actor, string $query = '', int $offset = 0, bool $editors = false): array {
        global $DB;
        communication::require_actor($actor);
        $params = ['actor' => $actor, 'marker' => self::MARKER, 'disabled' => messaging::MESSAGE_CONVERSATION_DISABLED];
        $where = $editors ? " AND m.role IN ('owner','editor')" : '';
        if ($query !== '') {
            $where .= ' AND ' . $DB->sql_like('c.name', ':query', false);
            $params['query'] = '%' . $DB->sql_like_escape($query) . '%';
        }
        $rows = $DB->get_records_sql('SELECT c.id, c.name FROM {message_conversations} c
            JOIN {' . self::MEMBERS . '} m ON m.conversationid = c.id
            WHERE m.userid = :actor AND c.itemtype = :marker AND c.enabled = :disabled' . $where
            . ' ORDER BY c.timemodified DESC, c.id DESC', $params, $offset, chat_history::PAGE_SIZE + 1);
        $previews = $editors ? [] : chat_history::previews($actor, array_keys($rows), true);
        $output = [];
        foreach ($rows as $id => $row) {
            $last = $previews[$id] ?? null;
            $output[] = ['id' => (int)$id, 'title' => $row->name, 'url' => self::url((int)$id)->out(false),
                'preview' => $last ? shorten_text(strip_tags($last->smallmessage), 96) : 'Канал',
                'hasunread' => !empty($last->hasunread), 'unread' => 'Новое'];
        }
        return $output;
    }

    public static function url(int $id, array $params = []): \moodle_url {
        return new \moodle_url('/local/ustar/messages.php', $params + ['channels' => 1, 'conversationid' => $id ?: null]);
    }

    public static function thread(int $actor, int $id, int $before, string $query, int $focus): array {
        global $DB;
        $role = self::role($actor, $id);
        $manage = $role === 'owner';
        $participants = [];
        if ($manage) {
            $members = $DB->get_records(self::MEMBERS, ['conversationid' => $id]);
            $names = \local_ustar\task_workspace\service::names(array_column($members, 'userid'));
            foreach ($members as $member) {
                if ((int)$member->userid === $actor) { continue; }
                $participants[] = ['id' => (int)$member->userid, 'name' => $names[$member->userid] ?? 'Участник недоступен',
                    'editor' => $member->role === 'editor'];
            }
        }
        $window = chat_history::window($actor, $id, 0, $before, null, !$before && !$focus && $query === '',
            true, $query, [], $focus);
        return $window + ['id' => $id, 'title' => $DB->get_field('message_conversations', 'name', ['id' => $id], MUST_EXIST),
            'cansend' => self::may_publish($actor, $id), 'ischannel' => true, 'managechannel' => $manage,
            'channelmembers' => $participants, 'canleavechannel' => !$manage, 'isolder' => $before > 0 || $focus > 0, 'issearch' => $query !== '',
            'olderurl' => self::url($id, ['find' => $query, 'before' => $window['oldest']])->out(false),
            'newerurl' => self::url($id, ['find' => $query])->out(false)];
    }
}
