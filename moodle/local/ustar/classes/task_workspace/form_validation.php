<?php
namespace local_ustar\task_workspace;

defined('MOODLE_INTERNAL') || die();

final class form_validation {
    /** True only when a file was attempted for this command (including failed uploads). */
    public static function has_upload_attempt(string $action, array $files): bool {
        $fields = match ($action) {
            'create' => array_merge(['attachments'], array_map(static fn(int $i): string => 'inline_files_' . $i,
                range(0, inline_checklist::MAX_ITEMS - 1))),
            'checklist_add' => array_map(static fn(int $i): string => 'inline_files_' . $i,
                range(0, inline_checklist::MAX_ITEMS - 1)),
            'checklist_item' => ['itemattachments'],
            'checklist_item_photo' => ['itemproof'],
            'report' => ['attachments'],
            default => [],
        };
        foreach ($fields as $field) {
            foreach ((array)($files[$field]['error'] ?? []) as $error) {
                if (is_int($error) && $error !== UPLOAD_ERR_NO_FILE) {
                    return true;
                }
            }
        }
        return false;
    }
}
