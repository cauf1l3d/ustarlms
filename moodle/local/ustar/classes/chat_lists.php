<?php
namespace local_ustar;

use local_ustar\task_workspace\discussion;

defined('MOODLE_INTERNAL') || die();

/** Private pinned conversations. Reading the preference alone never grants access. */
final class chat_lists {
    public const PREF = 'ustar_chat_list_pins';
    private const LIMIT = 20;

    public static function pins(int $userid): array {
        global $DB;
        $raw = $DB->get_field('user_preferences', 'value', ['userid' => $userid, 'name' => self::PREF]);
        $data = json_decode($raw ?: '{}', true);
        $result = [];
        foreach (['dialogs', 'tasks'] as $tab) {
            $ids = $data[$tab] ?? [];
            $result[$tab] = is_array($ids) ? array_slice(array_values(array_filter(
                array_unique(array_map('intval', $ids)), static fn(int $id): bool => $id > 0)), 0, self::LIMIT) : [];
        }
        return $result;
    }

    public static function change(int $userid, int $conversationid, int $taskid, bool $pin): void {
        communication::require_actor($userid);
        if ($taskid) {
            if (!discussion::authorized_conversation($userid, $taskid)) {
                throw new chat_input_error('Чат задачи появится после первого сообщения.');
            }
        } else {
            communication::require_conversation($userid, $conversationid);
        }
        $key = $taskid ? 'tasks' : 'dialogs';
        $id = $taskid ?: $conversationid;
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('chat-list:' . $userid, 5);
        if (!$lock) {
            throw new chat_input_error('Не удалось обновить список чатов. Повторите действие.');
        }
        try {
            $pins = self::pins($userid);
            $remaining = array_values(array_diff($pins[$key], [$id]));
            if ($pin && $remaining === $pins[$key] && count($remaining) >= self::LIMIT) {
                throw new chat_input_error('Можно закрепить до 20 чатов во вкладке.');
            }
            $pins[$key] = $pin ? array_merge([$id], $remaining) : $remaining;
            set_user_preference(self::PREF, json_encode($pins, JSON_THROW_ON_ERROR), $userid);
        } finally {
            $lock->release();
        }
    }

    /** Resolve the displayed peer's business position through the canonical HR model. */
    public static function decorate_positions(array $rows): array {
        $ids = array_values(array_unique(array_filter(array_column($rows, 'peerid'))));
        if (!$ids) {
            return $rows;
        }
        $cache = \cache::make_from_params(\cache_store::MODE_APPLICATION, 'local_ustar', 'chatpeerposition', [], [
            'simplekeys' => true, 'ttl' => 60,
        ]);
        $positions = people::position_map(structure::get(structure::NAME_STRUCTURE));
        $identities = $cache->get_many($ids);
        $fresh = [];
        foreach ($ids as $id) {
            if (($identities[$id] ?? false) === false) {
                $identities[$id] = $fresh[$id] = people::position_id($id);
            }
        }
        if ($fresh) {
            $cache->set_many($fresh);
        }
        foreach ($rows as &$row) {
            $position = $identities[$row['peerid'] ?? 0] ?? '';
            $row['position'] = $positions[$position]['name'] ?? '';
        }
        return $rows;
    }
}
