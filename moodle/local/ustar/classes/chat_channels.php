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
    public const EDIT_ACTIONS = ['channelrename', 'channeladd', 'channelbulk', 'channelremove', 'channeledit', 'channelread'];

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
        $name = self::name($name);
        if (!preg_match('/\A[a-z0-9]{32}\z/D', $request)) {
            throw new chat_input_error('Повторно откройте форму создания канала.');
        }
        $pref = self::CREATE_PREFIX . $request;
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('channel-create:' . $actor . ':' . $request, 10);
        if (!$lock) { throw new chat_input_error('Канал создаётся. Повторите действие.'); }
        try {
            $previous = (int)$DB->get_field('user_preferences', 'value', ['name' => $pref, 'userid' => $actor]);
            if ($previous && self::identify($previous) && self::role($actor, $previous) === 'owner') {
                return $previous;
            }
            $members = self::eligible($actor, $members);
            $transaction = $DB->start_delegated_transaction();
            try {
                $channel = messaging::create_conversation(messaging::MESSAGE_CONVERSATION_TYPE_GROUP, [], $name,
                    messaging::MESSAGE_CONVERSATION_DISABLED, null, self::MARKER, $actor, \context_system::instance()->id);
                self::add_member((int)$channel->id, $actor, 'owner');
                self::add_readers((int)$channel->id, $members);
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

    private static function name(string $name): string {
        $name = trim(clean_param($name, PARAM_TEXT));
        if ($name === '' || \core_text::strlen($name) > 100) {
            throw new chat_input_error('Введите название канала длиной от 1 до 100 символов.');
        }
        return $name;
    }

    /** Current managerial appointments in the exact departments, without the reporting subtree. */
    private static function departments(int $actor): ?array {
        if (is_siteadmin($actor)) {
            return null;
        }
        $places = organization_model::manager_places($actor);
        if ($places) {
            return array_values(array_unique(array_filter(array_column($places, 'departmentid'))));
        }

        $identity = organization_identity::resolve($actor);
        $positions = people::position_map(structure::get(structure::NAME_STRUCTURE));
        if (empty($positions[$identity['positionid']]['ishead'])) {
            return null;
        }
        return $identity['source'] === 'legacy' && !$identity['conflicts'] && $identity['departmentid'] !== ''
            ? [$identity['departmentid']] : [];
    }

    private static function in_department(int $userid, ?array $departments): bool {
        if ($departments === null) {
            return true;
        }
        $identity = organization_identity::resolve($userid);
        return !$identity['conflicts'] && in_array($identity['departmentid'], $departments, true);
    }

    private static function can_invite(int $actor, int $userid, ?array $departments): bool {
        return accounts::participates($userid)
            && has_capability('local/ustar:use', \context_system::instance(), $userid)
            && self::in_department($userid, $departments)
            && ($departments !== null || is_siteadmin($actor) || messaging::can_send_message($userid, $actor));
    }

    private static function eligible(int $actor, array $members): array {
        global $DB;
        $members = array_values(array_diff(array_unique(array_map('intval', $members)), [$actor]));
        if (count($members) > chat_groups::MAX_MEMBERS) {
            throw new chat_input_error('За один раз можно выбрать до 100 коллег.');
        }
        $departments = self::departments($actor);
        foreach ($members as $id) {
            if (!self::can_invite($actor, $id, $departments)
                    || !$DB->record_exists('user', ['id' => $id, 'confirmed' => 1,
                        'deleted' => 0, 'suspended' => 0])) {
                throw new chat_input_error('Один из выбранных коллег недоступен для приглашения.');
            }
        }
        return $members;
    }

    private static function can_manage(int $actor, string $role): bool {
        return $role === 'owner' || ($role !== '' && is_siteadmin($actor));
    }

    private static function require_manager(int $actor, int $id): void {
        communication::require_actor($actor, true);
        if (!self::identify($id) || !self::can_manage($actor, self::role($actor, $id))) {
            throw new chat_access_exception('Управление этим каналом недоступно.');
        }
    }

    private static function roster(int $actor, int $id, string $query, ?array $departments): array {
        global $DB, $CFG;
        $params = ['actor' => $actor, 'guest' => $CFG->siteguest];
        $where = '';
        if ($id > 0) {
            $where .= ' AND NOT EXISTS (SELECT 1 FROM {' . self::MEMBERS . '} cm
                                         WHERE cm.userid = u.id AND cm.conversationid = :channel)';
            $params['channel'] = $id;
        }
        if ($query !== '') {
            $where .= ' AND ' . $DB->sql_like($DB->sql_fullname('u.firstname', 'u.lastname'), ':query', false);
            $params['query'] = '%' . $DB->sql_like_escape($query) . '%';
        }
        $fields = implode(', u.', \core_user\fields::get_name_fields());
        $people = $DB->get_recordset_sql("SELECT u.id, u.$fields FROM {user} u
            WHERE u.deleted = 0 AND u.suspended = 0 AND u.confirmed = 1
              AND u.id > 1 AND u.id <> :actor AND u.id <> :guest $where
            ORDER BY u.lastname, u.firstname, u.id", $params);
        $result = [];
        try {
            foreach ($people as $person) {
                if (self::can_invite($actor, (int)$person->id, $departments)) {
                    $result[] = ['id' => (int)$person->id, 'fullname' => fullname($person)];
                    if ($query !== '' && count($result) === 20) {
                        break;
                    }
                }
            }
        } finally {
            $people->close();
        }
        return $result;
    }

    public static function invite_candidates(int $actor, int $id, string $query): array {
        if ($id > 0) {
            self::require_manager($actor, $id);
        } else {
            communication::require_actor($actor, true);
        }
        $query = \core_text::substr(trim($query), 0, 120);
        if (\core_text::strlen($query) < 2) {
            return [];
        }
        return self::roster($actor, $id, $query, self::departments($actor));
    }

    private static function add_readers(int $id, array $users): int {
        global $DB;
        if ($users) {
            $DB->insert_records(self::MEMBERS, array_map(static fn(int $userid): array => [
                'conversationid' => $id, 'userid' => $userid, 'role' => 'reader',
            ], $users));
        }
        return count($users);
    }

    public static function change(int $actor, int $id, string $action, array $members, string $name = ''): string {
        global $DB;
        communication::require_actor($actor, $action !== 'channelleave');
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('chat:' . $id, 10);
        if (!$lock) {
            throw new chat_input_error('Канал занят. Повторите действие.');
        }
        try {
            $role = self::role($actor, $id);
            if ($action === 'channelleave' && self::identify($id) && $role !== '' && $role !== 'owner') {
                $DB->delete_records(self::MEMBERS, ['conversationid' => $id, 'userid' => $actor]);
                return '';
            }
            self::require_manager($actor, $id);
            $transaction = $DB->start_delegated_transaction();
            try {
                $notice = self::edit($actor, $id, $action, $members, $name);
                $transaction->allow_commit();
                return $notice;
            } catch (\Throwable $error) {
                $transaction->rollback($error);
            }
        } finally {
            $lock->release();
        }
    }

    private static function edit(int $actor, int $id, string $action, array $members, string $name): string {
        global $DB;
        if ($action === 'channelrename') {
            messaging::update_conversation_name($id, self::name($name));
            return 'Название сохранено.';
        }
        if ($action === 'channeladd' || $action === 'channelbulk') {
            if ($action === 'channelbulk') {
                $departments = self::departments($actor);
                if (!$departments && !is_siteadmin($actor)) {
                    throw new chat_access_exception('Массовое добавление доступно администратору и руководителям отдела.');
                }
                $new = array_column(self::roster($actor, $id, '', $departments), 'id');
            } else {
                $new = array_diff(self::eligible($actor, $members), self::member_ids($id));
            }
            $count = self::add_readers($id, $new);
            return $count ? 'Добавлено участников: ' . $count : 'Новых участников для добавления нет.';
        }

        $target = (int)($members[0] ?? 0);
        $conditions = ['conversationid' => $id, 'userid' => $target];
        $role = $DB->get_field(self::MEMBERS, 'role', $conditions);
        if ($target === $actor || !$role || $role === 'owner'
                || !self::in_department($target, self::departments($actor))) {
            throw new chat_input_error('Этот участник недоступен для изменения.');
        }
        if ($action === 'channelremove') {
            $DB->delete_records(self::MEMBERS, $conditions);
            return 'Участник удалён из канала.';
        }
        if (in_array($action, ['channeledit', 'channelread'], true)) {
            $DB->set_field(self::MEMBERS, 'role', $action === 'channeledit' ? 'editor' : 'reader', $conditions);
            return 'Роль участника сохранена.';
        }
        throw new chat_input_error('Неизвестное действие.');
    }

    public static function editor(int $actor, int $id): array {
        global $DB;
        self::require_manager($actor, $id);
        $members = $DB->get_records(self::MEMBERS, ['conversationid' => $id], 'id ASC');
        $names = task_workspace\service::names(array_column($members, 'userid'));
        $departments = self::departments($actor);
        $participants = [];
        $labels = ['owner' => 'Владелец', 'editor' => 'Редактор', 'reader' => 'Читатель'];
        foreach ($members as $member) {
            $userid = (int)$member->userid;
            $participants[] = ['id' => $userid, 'name' => $names[$userid] ?? 'Участник недоступен',
                'rolelabel' => $labels[$member->role], 'editor' => $member->role === 'editor',
                'caneditmember' => $userid !== $actor && $member->role !== 'owner'
                    && self::in_department($userid, $departments)];
        }
        return ['channelid' => $id, 'channelmembers' => $participants, 'membercount' => count($members),
            'channelname' => $DB->get_field('message_conversations', 'name', ['id' => $id], MUST_EXIST),
            'channelpost' => self::url($id, ['channelsettings' => 1])->out(false), 'sesskey' => sesskey(),
            'bulklabel' => is_siteadmin($actor) ? 'Добавить всех сотрудников'
                : ($departments ? 'Добавить сотрудников своего отдела' : '')];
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
                'ischannel' => true, 'timecreated' => (int)($last->timecreated ?? 0),
                'time' => $last ? userdate($last->timecreated, '%d.%m %H:%M') : '',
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
        $manage = self::can_manage($actor, $role)
            && has_capability('moodle/site:sendmessage', \context_system::instance(), $actor);
        $window = chat_history::window($actor, $id, 0, $before, null, !$before && !$focus && $query === '',
            true, $query, [], $focus);
        return $window + ['id' => $id, 'title' => $DB->get_field('message_conversations', 'name', ['id' => $id], MUST_EXIST),
            'cansend' => self::may_publish($actor, $id), 'ischannel' => true, 'managechannel' => $manage,
            'channelsettingsurl' => self::url($id, ['channelsettings' => 1])->out(false),
            'canleavechannel' => $role !== '' && $role !== 'owner', 'isolder' => $before > 0 || $focus > 0, 'issearch' => $query !== '',
            'olderurl' => self::url($id, ['find' => $query, 'before' => $window['oldest']])->out(false),
            'newerurl' => self::url($id, ['find' => $query])->out(false)];
    }
}
