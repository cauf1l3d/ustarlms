<?php
namespace local_ustar;

defined('MOODLE_INTERNAL') || die();

/** Store a single small raster derivative per work group under its current access scope. */
final class chat_avatars {
    public const AREA = 'workchat_avatar';

    /** Call under the group lock after verifying management rights. */
    public static function change(int $userid, int $conversationid, array $uploads): void {
        $storage = get_file_storage();
        $ctx = \context_system::instance()->id;
        if (!$uploads) {
            $storage->delete_area_files($ctx, 'local_ustar', self::AREA, $conversationid);
            return;
        }
        if (count($uploads) !== 1 || $uploads[0]['size'] > 2 * 1024 * 1024) {
            throw new chat_input_error('Выберите одно изображение до 2 МБ.');
        }
        $upload = chat_files::validate($uploads)[0];
        if (!in_array($upload['mimetype'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new chat_input_error('Для аватара выберите JPG, PNG или WebP.');
        }
        [$width, $height] = getimagesize($upload['tmp']);
        if ($width > 4096 || $height > 4096 || $width * $height > 8000000) {
            throw new chat_input_error('Изображение слишком велико. Выберите файл меньшего разрешения.');
        }
        $source = @imagecreatefromstring(file_get_contents($upload['tmp']));
        $target = imagecreatetruecolor(128, 128);
        if (!$source || !$target) {
            throw new chat_input_error('Не удалось подготовить аватар.');
        }
        imagealphablending($target, false);
        imagesavealpha($target, true);
        $side = min($width, $height);
        imagecopyresampled($target, $source, 0, 0, intdiv($width - $side, 2),
            intdiv($height - $side, 2), 128, 128, $side, $side);
        ob_start();
        $ok = imagepng($target);
        $image = ob_get_clean();
        if (!$ok || !$image) {
            throw new chat_input_error('Не удалось подготовить аватар.');
        }
        $filename = hash('sha256', $image) . '.png';
        if (!$storage->file_exists($ctx, 'local_ustar', self::AREA, $conversationid, '/', $filename)) {
            $storage->delete_area_files($ctx, 'local_ustar', self::AREA, $conversationid);
            $storage->create_file_from_string(['contextid' => $ctx, 'component' => 'local_ustar',
                'filearea' => self::AREA, 'itemid' => $conversationid, 'filepath' => '/',
                'filename' => $filename, 'mimetype' => 'image/png', 'userid' => $userid], $image);
        }
    }

    /** Only conversation IDs already filtered by the reader can be supplied. */
    public static function urls(array $ids): array {
        global $DB;
        if (!$ids) {
            return [];
        }
        $ctx = \context_system::instance()->id;
        [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'avatar');
        $files = $DB->get_records_select('files', "itemid $in AND contextid = :ctx AND component = :plugin
            AND filearea = :area AND filename <> :directory", $params + [
                'ctx' => $ctx, 'plugin' => 'local_ustar', 'area' => self::AREA, 'directory' => '.'],
            'id DESC', 'itemid,filename');
        return array_map(static fn($file) => \moodle_url::make_pluginfile_url($ctx, 'local_ustar',
            self::AREA, $file->itemid, '/', $file->filename)->out(false), $files);
    }
}
