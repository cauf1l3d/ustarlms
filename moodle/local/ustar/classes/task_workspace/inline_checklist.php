<?php
namespace local_ustar\task_workspace;

use local_ustar\task_files;

defined('MOODLE_INTERNAL') || die();

/** Ordered questions with one level of subitems in an inline task checklist. */
final class inline_checklist {
    public const MAX_ITEMS = 40;
    public const KEY_PATTERN = '/\Afield_[1-9][0-9]{0,3}\z/D';

    public static function definition(array $labels, array $depths, array $settings = [], string $zone = 'Europe/Moscow'): array {
        if (count($labels) !== count($depths) || count($labels) > self::MAX_ITEMS
                || ($settings && count($labels) !== count($settings))) {
            throw new \invalid_parameter_exception('Проверьте список пунктов. Допускается до 40 пунктов и подпунктов.');
        }
        if (!$labels) {
            return [];
        }
        $items = [];
        $numbers = [];
        $root = $child = 0;
        foreach ($labels as $index => $label) {
            $depth = $depths[$index] ?? -1;
            if ($depth === 0) {
                $root++;
                $child = 0;
            } else if ($depth === 1 && $root > 0) {
                $child++;
            } else {
                throw new \invalid_parameter_exception('Подпункт должен идти после основного пункта.');
            }
            $items[] = ['label' => $label, 'required' => true];
            $numbers[] = $child ? $root . '.' . $child : (string)$root;
        }
        $fields = policy::definition($items);
        foreach ($fields as $index => &$field) {
            $field['number'] = $numbers[$index];
            $field['depth'] = $depths[$index];
            if (isset($settings[$index])) {
                $field += self::settings($settings[$index], $zone);
            }
        }
        return $fields;
    }

    /** A local date/time uses the same timezone as the task. Empty values are optional. */
    public static function settings(array $input, string $zone): array {
        $assigneeid = (int)($input['assigneeid'] ?? 0);
        $observerid = (int)($input['observerid'] ?? 0);
        if ($assigneeid < 0 || $observerid < 0 || ($assigneeid && $assigneeid === $observerid)) {
            throw new \invalid_parameter_exception('Выберите разных сотрудников для исполнения и наблюдения за пунктом.');
        }
        $due = (string)($input['due'] ?? '');
        $dueat = 0;
        if ($due !== '') {
            if (!preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2})T([0-9]{2}:[0-9]{2})\z/', $due, $parts)) {
                throw new \invalid_parameter_exception('Укажите дату и время исполнения пункта.');
            }
            $dueat = calendar::timestamp($parts[1], $parts[2], $zone);
            if ($dueat <= 0) {
                throw new \invalid_parameter_exception('Укажите корректный срок пункта.');
            }
        }
        return ['assigneeid' => $assigneeid, 'observerid' => $observerid, 'dueat' => $dueat];
    }

    public static function users(array $fields): array {
        $users = [];
        foreach ($fields as $field) {
            foreach (['assigneeid', 'observerid'] as $key) {
                if (!empty($field[$key])) {
                    $users[(int)$field[$key]] = true;
                }
            }
        }
        return array_keys($users);
    }

    public static function validate_uploads(array $fields, array $uploads, array $taskuploads = []): void {
        if (array_diff_key($uploads, $fields)) {
            throw new \invalid_parameter_exception('Вложения должны относиться к существующему пункту.');
        }
        if ($uploads) {
            task_files::check_limits(array_merge($taskuploads, ...array_values($uploads)));
        }
    }

    /** Preserve each item's local time when a recurring task moves to another calendar day. */
    public static function occurrence(array $fields, string $anchor, string $day, string $zone): array {
        $timezone = calendar::timezone($zone);
        $offset = (new \DateTimeImmutable($anchor, $timezone))->diff(new \DateTimeImmutable($day, $timezone))->format('%r%a');
        foreach ($fields as &$field) {
            if (!empty($field['dueat'])) {
                $field['dueat'] = (new \DateTimeImmutable('@' . $field['dueat']))->setTimezone($timezone)
                    ->modify($offset . ' days')->getTimestamp();
            }
        }
        return $fields;
    }

    /** Whole-task reports preserve check marks made through the assigned item's own action. */
    public static function report_answers(array $fields, array $answers, array $saved): array {
        foreach ($fields as $field) {
            if (!empty($field['assigneeid'])) {
                $answers[$field['key']] = $saved[$field['key']] ?? 0;
            }
        }
        return $answers;
    }
}
