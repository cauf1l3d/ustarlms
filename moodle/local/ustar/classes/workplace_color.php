<?php
namespace local_ustar;

defined('MOODLE_INTERNAL') || die();

/** Semantic palette shared by work items and personal chat folders. */
final class workplace_color {
    public const OPTIONS = [
        'neutral' => 'Без цвета', 'blue' => 'Синий', 'teal' => 'Бирюзовый',
        'green' => 'Зелёный', 'amber' => 'Янтарный', 'red' => 'Красный', 'violet' => 'Фиолетовый',
    ];

    public static function get(?string $value): string {
        return isset(self::OPTIONS[$value ?? '']) ? $value : 'neutral';
    }

    public static function filter(string $value): string {
        return isset(self::OPTIONS[$value]) ? $value : '';
    }

    public static function attributes(?string $value): string {
        $color = self::get($value);
        return $color === 'neutral' ? '' : ' data-work-color="' . $color . '"';
    }
}
