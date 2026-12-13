<?php
namespace local_ustar;

defined('MOODLE_INTERNAL') || die();

/** Private organization of existing conversations. Folders grant no chat access. */
final class chat_folders {
    public const PREF = 'ustar_chat_folders';

    public static function read(int $userid): array {
        global $DB;
        $value = $DB->get_field('user_preferences', 'value', ['userid' => $userid, 'name' => self::PREF]);
        $folders = json_decode($value ?: '{}', true) ?: [];
        foreach ($folders as &$folder) {
            $folder += ['color' => 'neutral', 'hidden' => false];
            $folder['color'] = workplace_color::get($folder['color']);
        }
        unset($folder);
        return $folders;
    }

    public static function change(int $userid, string $action, string $folder, int $conversationid, string $name, ?string $color = null, ?bool $hidden = null): string {
        communication::require_actor($userid);
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('chat-folders:' . $userid, 5);
        if (!$lock) {
            throw new chat_input_error('Папки заняты. Повторите действие.');
        }
        try {
            $folders = self::read($userid);
            if ($action === 'foldercreate' || $action === 'folderrename') {
                $name = trim($name);
                if ($name === '' || \core_text::strlen($name) > 32) {
                    throw new chat_input_error('Введите название папки до 32 символов.');
                }
                if ($action === 'foldercreate') {
                    if (count($folders) >= 12) {
                        throw new chat_input_error('Можно создать до 12 папок.');
                    }
                    $folder = bin2hex(random_bytes(6));
                    $folders[$folder] = ['ids' => []];
                } else if (!isset($folders[$folder])) {
                    throw new chat_input_error('Папка недоступна.');
                }
                $folders[$folder]['name'] = $name;
                if ($color !== null) {
                    $folders[$folder]['color'] = workplace_color::get($color);
                }
                if ($hidden !== null) {
                    $folders[$folder]['hidden'] = $hidden;
                }
            } else if (in_array($action, ['folderup', 'folderdown'], true) && isset($folders[$folder])) {
                $keys = array_keys($folders);
                $index = array_search($folder, array_map('strval', $keys), true);
                $next = $index + ($action === 'folderup' ? -1 : 1);
                if (isset($keys[$next])) {
                    [$keys[$index], $keys[$next]] = [$keys[$next], $keys[$index]];
                    $folders = array_replace(array_fill_keys($keys, []), $folders);
                }
            } else if ($action === 'folderdelete' && isset($folders[$folder])) {
                unset($folders[$folder]);
                $folder = '';
            } else if ($action === 'foldermove' && ($folder === '' || isset($folders[$folder]))) {
                communication::require_conversation($userid, $conversationid);
                foreach ($folders as &$entry) {
                    $entry['ids'] = array_values(array_diff($entry['ids'], [$conversationid]));
                }
                unset($entry);
                if ($folder !== '') {
                    if (count($folders[$folder]['ids']) >= 100) {
                        throw new chat_input_error('В папке может быть до 100 чатов.');
                    }
                    $folders[$folder]['ids'][] = $conversationid;
                }
            } else {
                throw new chat_input_error('Папка недоступна.');
            }
            set_user_preference(self::PREF, json_encode($folders, JSON_THROW_ON_ERROR), $userid);
            return $folder;
        } finally {
            $lock->release();
        }
    }
}
