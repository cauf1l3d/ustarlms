<?php
namespace local_ustar\task_workspace;

defined('MOODLE_INTERNAL') || die();

/** Ordered questions with one level of subitems in an inline task checklist. */
final class inline_checklist {
    public const MAX_ITEMS = 40;

    public static function definition(array $labels, array $depths): array {
        if (count($labels) !== count($depths) || count($labels) > self::MAX_ITEMS) {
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
        }
        return $fields;
    }
}
