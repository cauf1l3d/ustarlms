<?php
namespace local_ustar;

defined('MOODLE_INTERNAL') || die();

/** Files on Academy tasks and private notes, stored only through Moodle File API. */
final class task_files {
    public const ATTACHMENT = 'task_attachment';
    public const RESULT = 'task_result';
    public const CHECKLIST = 'task_checklist';
    public const ITEM_RESULT = 'task_checklist_result';
    public const CHECKLIST_SERIES = 'task_checklist_series';
    public const MAX_FILES = 10;
    private const MAX_TOTAL_BYTES = 100 * 1024 * 1024;

    public static function max_file_bytes(): int {
        global $CFG;
        // A conservative product limit; the site/PHP limit can only reduce it.
        $effective = (int)get_max_upload_file_size((int)($CFG->maxbytes ?? 0));
        return $effective > 0 ? min(50 * 1024 * 1024, $effective) : 50 * 1024 * 1024;
    }

    /** Normalise one browser multipart field. Invalid or partial uploads stop the command. */
    public static function uploaded(string $field = 'attachments'): array {
        $input = $_FILES[$field] ?? null;
        if (!$input) { return []; }
        if (!isset($input['name'], $input['tmp_name'], $input['error'], $input['size'])) {
            throw new \local_ustar\task_workspace\input_error('Некорректное вложение.');
        }
        $names = is_array($input['name']) ? $input['name'] : [$input['name']];
        if (count($names) > self::MAX_FILES) {
            throw new \local_ustar\task_workspace\input_error('Можно приложить не более 10 файлов.');
        }
        $out = [];
        $seen = [];
        $total = 0;
        foreach ($names as $key => $name) {
            $error = is_array($input['error']) ? ($input['error'][$key] ?? UPLOAD_ERR_NO_FILE) : $input['error'];
            if ($error === UPLOAD_ERR_NO_FILE) { continue; }
            if ($error !== UPLOAD_ERR_OK) {
                throw new \local_ustar\task_workspace\input_error('Не удалось загрузить вложение. Проверьте размер файла.');
            }
            $tmp = is_array($input['tmp_name']) ? ($input['tmp_name'][$key] ?? '') : $input['tmp_name'];
            $size = (int)(is_array($input['size']) ? ($input['size'][$key] ?? 0) : $input['size']);
            $filename = is_string($name) ? clean_param($name, PARAM_FILE) : '';
            $total += $size;
            if ($filename === '' || $filename === '.' || isset($seen[$filename])
                    || !is_string($tmp) || !is_uploaded_file($tmp)
                    || $size <= 0 || $size > self::max_file_bytes() || $total > self::MAX_TOTAL_BYTES
                    || filesize($tmp) !== $size) {
                throw new \local_ustar\task_workspace\input_error('Файл повреждён, слишком велик или его имя повторяется.');
            }
            $seen[$filename] = true;
            $out[] = ['filename' => $filename, 'tmp' => $tmp, 'size' => $size];
        }
        return $out;
    }

    /** Must be called by a scoped task command inside its database transaction. */
    public static function store(int $taskid, string $area, array $uploads, int $version = 0, string $fieldkey = ''): void {
        if (!$uploads) { return; }
        $checklist = in_array($area, [self::CHECKLIST, self::ITEM_RESULT], true);
        if ($taskid <= 0 || !in_array($area, [self::ATTACHMENT, self::RESULT, self::CHECKLIST, self::ITEM_RESULT], true)
                || (in_array($area, [self::RESULT, self::ITEM_RESULT], true) && $version <= 0)
                || ($checklist && !preg_match(task_workspace\inline_checklist::KEY_PATTERN, $fieldkey))) {
            throw new \coding_exception('Invalid task file destination');
        }
        $contextid = \context_system::instance()->id;
        $path = match ($area) {
            self::RESULT => '/v' . $version . '/',
            self::ITEM_RESULT => '/v' . $version . '/' . $fieldkey . '/',
            self::CHECKLIST => '/' . $fieldkey . '/',
            default => '/',
        };
        $storage = get_file_storage();
        foreach ($uploads as $upload) {
            if (is_array($upload) && ($upload['received']??null) instanceof \local_ustar\task_workspace\received_photo) {
                $file=$upload['received']->file();
                $record=['contextid'=>$contextid,'component'=>'local_ustar','filearea'=>$area,'itemid'=>$taskid,
                    'filepath'=>$path,'filename'=>$file->get_filename(),'source'=>$file->get_source()];
                if ($storage->get_file($contextid,'local_ustar',$area,$taskid,$path,$file->get_filename())) {
                    throw new \local_ustar\task_workspace\input_error('Фотография уже приложена.');
                }
                $storage->create_file_from_storedfile($record,$file);
                continue;
            }
            if (!is_array($upload) || empty($upload['tmp']) || !is_uploaded_file($upload['tmp'])
                    || empty($upload['filename']) || $upload['filename'] !== clean_param($upload['filename'], PARAM_FILE)
                    || (int)($upload['size'] ?? 0) > self::max_file_bytes()) {
                throw new \local_ustar\task_workspace\input_error('Недопустимое вложение.');
            }
            $record = [
                'contextid' => $contextid, 'component' => 'local_ustar', 'filearea' => $area,
                'itemid' => $taskid, 'filepath' => $path, 'filename' => $upload['filename'],
            ];
            if ($storage->get_file($contextid, 'local_ustar', $area,
                    $taskid, $path, $upload['filename'])) {
                throw new \local_ustar\task_workspace\input_error('Файл с таким именем уже приложен. Переименуйте его.');
            }
            $storage->create_file_from_pathname($record, $upload['tmp']);
        }
    }

    /** Versioned evidence only; never read the instruction area or the general result area. */
    public static function item_result_files(int $taskid, int $version, string $key = ''): array {
        if ($version <= 0 || ($key !== '' && !preg_match(task_workspace\inline_checklist::KEY_PATTERN, $key))) {
            return [];
        }
        $prefix = '/v' . $version . '/';
        $files = get_file_storage()->get_directory_files(\context_system::instance()->id, 'local_ustar',
            self::ITEM_RESULT, $taskid, $prefix . ($key !== '' ? $key . '/' : ''), $key === '', false);
        return array_values(array_filter($files, static function($file) use ($prefix, $key): bool {
            $path = $file->get_filepath();
            $field = trim(substr($path, strlen($prefix)), '/');
            return $path === $prefix . $field . '/' && preg_match(task_workspace\inline_checklist::KEY_PATTERN, $field)
                && ($key === '' || $field === $key);
        }));
    }

    /** Copy a version without deleting historical content. Exclusion is scoped to the edited item. */
    public static function copy_item_results(int $taskid, int $from, int $to, string $key = '', array $exclude = []): void {
        if (!$from || $from === $to) { return; }
        $storage = get_file_storage(); $contextid = \context_system::instance()->id;
        foreach (self::item_result_files($taskid, $from) as $file) {
            $field = trim(substr($file->get_filepath(), strlen('/v' . $from . '/')), '/');
            if ($field === $key && in_array((int)$file->get_id(), $exclude, true)) { continue; }
            $path = '/v' . $to . '/' . $field . '/';
            if ($storage->get_file($contextid, 'local_ustar', self::ITEM_RESULT, $taskid, $path, $file->get_filename())) { continue; }
            $storage->create_file_from_storedfile(['contextid' => $contextid, 'component' => 'local_ustar',
                'filearea' => self::ITEM_RESULT, 'itemid' => $taskid, 'filepath' => $path,
                'filename' => $file->get_filename()], $file);
        }
    }

    /** The caller supplies already-authorized item keys for a report snapshot. */
    public static function item_result_view(int $taskid, int $version, array $keys): array {
        if (!$keys) { return []; }
        $contextid = \context_system::instance()->id;
        $out = [];
        foreach (self::item_result_files($taskid, $version) as $file) {
            $field = trim(substr($file->get_filepath(), strlen('/v' . $version . '/')), '/');
            if (!in_array($field, $keys, true)) { continue; }
            $image = in_array($file->get_mimetype(), ['image/jpeg', 'image/png', 'image/webp'], true);
            $out[$field][] = ['fileid' => (int)$file->get_id(), 'name' => $file->get_filename(), 'image' => $image,
                'size' => (int)$file->get_filesize(), 'url' => \moodle_url::make_pluginfile_url($contextid, 'local_ustar',
                    self::ITEM_RESULT, $taskid, $file->get_filepath(), $file->get_filename(), !$image)->out(false)];
        }
        return $out;
    }

    /** Copy files between newly created assignments in the same write transaction. */
    public static function copy_assignment_attachments(int $sourceid, array $taskids): void {
        $contextid = \context_system::instance()->id;
        $storage = get_file_storage();
        foreach ($storage->get_area_files($contextid, 'local_ustar', self::ATTACHMENT, $sourceid, 'id', false) as $file) {
            foreach ($taskids as $id) {
                $storage->create_file_from_storedfile(['itemid' => $id], $file);
            }
        }
    }

    public static function check_limits(array $files): void {
        if (count($files) > self::MAX_FILES || array_sum(array_column($files, 'size')) > self::MAX_TOTAL_BYTES) {
            throw new \local_ustar\task_workspace\input_error('Допускается до 10 вложений общим объёмом до 100 МБ.');
        }
    }

    public static function fingerprints(array $uploads): array {
        return array_map(static fn(array $file): array => [$file['filename'], hash_file('sha256', $file['tmp'])], $uploads);
    }

    /** One read for the selected task, grouped by the stable checklist field key. */
    public static function checklist_files(int $taskid): array {
        $contextid = \context_system::instance()->id;
        $out = [];
        foreach (get_file_storage()->get_area_files($contextid, 'local_ustar', self::CHECKLIST, $taskid, 'id', false) as $file) {
            $key = trim($file->get_filepath(), '/');
            $image = in_array($file->get_mimetype(), ['image/jpeg', 'image/png', 'image/webp'], true);
            $out[$key][$file->get_id()] = [
                'name' => $file->get_filename(), 'image' => $image, 'size' => (int)$file->get_filesize(),
                'url' => \moodle_url::make_pluginfile_url($contextid, 'local_ustar', self::CHECKLIST,
                    $taskid, $file->get_filepath(), $file->get_filename(), !$image)->out(false),
            ];
        }
        return $out;
    }

    /** Called under the task lock. Removal can address files of this item only. */
    public static function edit_checklist_files(int $taskid, string $key, array $uploads, array $removeids): void {
        if (!$uploads && !$removeids) {
            return;
        }
        $storage = get_file_storage();
        $contextid = \context_system::instance()->id;
        $files = $storage->get_directory_files($contextid, 'local_ustar', self::CHECKLIST, $taskid,
            '/' . $key . '/', false, false);
        $current = [];
        foreach ($files as $file) {
            $current[$file->get_id()] = $file;
        }
        if (array_diff($removeids, array_keys($current))) {
            throw new \local_ustar\task_workspace\input_error('Проверьте выбранные вложения пункта.');
        }
        $remaining = array_diff_key($current, array_flip($removeids));
        self::check_limits(array_merge($uploads, array_map(static fn(\stored_file $file): array =>
            ['size' => (int)$file->get_filesize()], $remaining)));
        foreach (array_intersect_key($current, array_flip($removeids)) as $file) {
            $file->delete();
        }
        self::store($taskid, self::CHECKLIST, $uploads, fieldkey: $key);
    }

    /** Batch assignments and recurring series reuse the Moodle file pool without re-reading the upload. */
    public static function copy_checklist_files(int $sourceid, string $sourcearea, array $targets, string $targetarea): void {
        if (!$targets) {
            return;
        }
        $contextid = \context_system::instance()->id;
        $storage = get_file_storage();
        foreach ($storage->get_area_files($contextid, 'local_ustar', $sourcearea, $sourceid, 'id', false) as $file) {
            foreach ($targets as $id) {
                $storage->create_file_from_storedfile(['filearea' => $targetarea, 'itemid' => $id], $file);
            }
        }
    }

    /** Only the selected task loads its file list. ACL is checked again by pluginfile. */
    public static function list_for(int $taskid, int $actorid): array {
        learning_tasks::view($taskid, $actorid);
        global $DB;
        $contextid = \context_system::instance()->id;
        $modern = \local_ustar\task_workspace\service::meta($taskid);
        $task = $DB->get_record('local_ustar_learning_tasks', ['id' => $taskid]);
        $versions = $modern ? $DB->get_records('local_ustar_task_reports', ['taskid' => $taskid] +
            ((int)$task->assigneeid !== $actorid ? ['status' => 'final'] : []), 'taskversion DESC', 'id,taskversion', 0, 50) : [];
        $visible = array_column(array_values($versions), 'taskversion');
        $out = [];
        foreach ([self::ATTACHMENT => 'Вложение', self::RESULT => 'Результат'] as $area => $label) {
            $where = 'contextid=:ctx AND component=:component AND filearea=:area AND itemid=:task AND filename<>:directory';
            $params = ['ctx' => $contextid, 'component' => 'local_ustar', 'area' => $area, 'task' => $taskid, 'directory' => '.'];
            if ($modern && $area === self::RESULT) {
                if (!$visible) { continue; }
                [$insql, $inparams] = $DB->get_in_or_equal(array_map(static fn($v) => '/v' . $v . '/', $visible), SQL_PARAMS_NAMED, 'reportpath');
                $where .= ' AND filepath ' . $insql; $params += $inparams;
            }
            $fields = 'id,filename,filesize,mimetype,filepath,referencefileid';
            foreach ($DB->get_records_select('files', $where, $params, 'timecreated DESC, id DESC', $fields, 0, 250) as $file) {
                $image = in_array($file->mimetype, ['image/jpeg', 'image/png', 'image/webp'], true);
                $size = (int)$file->filesize;
                // Task uploads are local. Retain File API size synchronisation for external references.
                if ($file->referencefileid) {
                    $stored = get_file_storage()->get_file_by_id($file->id);
                    if ($stored) {
                        $size = (int)$stored->get_filesize();
                    }
                }
                $out[] = [
                    'fileid' => (int)$file->id, 'name' => $file->filename, 'label' => $label,
                    'size' => $size, 'image' => $image,
                    'version' => preg_match('~^/v(\d+)/$~', $file->filepath, $match) ? (int)$match[1] : 0,
                    'url' => \moodle_url::make_pluginfile_url($contextid, 'local_ustar', $area,
                        $taskid, $file->filepath, $file->filename, !$image)->out(false),
                ];
            }
        }
        return $out;
    }

    public static function delete_note_files(int $taskid): void {
        $storage = get_file_storage();
        $contextid = \context_system::instance()->id;
        $storage->delete_area_files($contextid, 'local_ustar', self::ATTACHMENT, $taskid);
    }
}
