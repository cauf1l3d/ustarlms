<?php
namespace local_ustar;
defined('MOODLE_INTERNAL') || die();

/** Shared catalog only. Never infer HR, reporting, studio or learner rights. */
final class material_access {
    public const VIEW = 1;
    public const EDIT = 2;
    public const MANAGE = 3;

    public static function level(int $userid): int {
        foreach (['managematerialfiles' => self::MANAGE, 'editmaterialfiles' => self::EDIT, 'viewmaterialfiles' => self::VIEW] as $op => $level) {
            if (employee_roles::delegated($userid, $op)) {
                return $level;
            }
        }
        return 0;
    }

    public static function require_view(int $userid): void {
        if (!self::level($userid)) {
            require_capability('local/ustar:hr', \context_system::instance(), $userid);
        }
    }

    public static function can_download(int $versionid, int $userid): bool {
        global $DB;
        return self::level($userid) && $DB->record_exists_sql(
            'SELECT 1 FROM {local_ustar_content_versions} v
               JOIN {local_ustar_content} c ON c.id = v.contentid
              WHERE v.id = ? AND c.sourcekind = ?', [$versionid, content::SOURCE_FILE]);
    }

    public static function allows(int $userid, string $action): bool {
        $minimum = match ($action) {
            'createfolder', 'create_file_material', 'finalize_file_material', 'discard_new_file_material',
            'create_draft_file_version' => self::EDIT,
            'save', 'move', 'publish', 'unpublish', 'archive', 'restore', 'restore_archived', 'delete',
            'publish_file_version', 'discard_draft_file_version' => self::MANAGE,
            default => null,
        };
        return $minimum !== null && self::level($userid) >= $minimum;
    }
}
