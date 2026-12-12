<?php
namespace local_ustar\briefing;

use local_ustar\task_workspace\calendar;
use local_ustar\workplace_color;

defined('MOODLE_INTERNAL') || die();

/** Meeting options and their common date interpretation for booking and preflight. */
final class meeting_options {
    public const REMINDERS = [0 => 'Без напоминания', 5 => 'За 5 минут', 15 => 'За 15 минут',
        30 => 'За 30 минут', 60 => 'За час', 1440 => 'За сутки'];

    public static function read(?\stdClass $row): array {
        return ($row && !empty($row->optionsjson) ? service::decode($row->optionsjson) : []) + self::defaults();
    }

    private static function defaults(): array {
        return ['zone' => service::ZONE, 'allday' => false, 'important' => false, 'place' => '', 'url' => '',
            'busy' => true, 'private' => false, 'reminder' => 0, 'rsvp' => false, 'color' => 'neutral'];
    }

    public static function validate(array $input): array {
        $options = self::defaults();
        $options['zone'] = (string)($input['zone'] ?? service::ZONE);
        if (!in_array($options['zone'], \DateTimeZone::listIdentifiers(), true)) {
            throw new input_error('Укажите часовой пояс IANA, например Europe/Moscow.');
        }
        foreach (['allday', 'important', 'busy', 'private', 'rsvp'] as $name) {
            $options[$name] = (bool)($input[$name] ?? $options[$name]);
        }
        $options['place'] = trim((string)($input['place'] ?? ''));
        $options['url'] = trim((string)($input['url'] ?? ''));
        if (\core_text::strlen($options['place']) > 200 || strlen($options['url']) > 1000) {
            throw new input_error('Слишком длинное название места или ссылка.');
        }
        if ($options['url'] !== '') {
            $parts = parse_url($options['url']);
            if (!filter_var($options['url'], FILTER_VALIDATE_URL) || !is_array($parts)
                    || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
                    || isset($parts['user']) || isset($parts['pass'])) {
                throw new input_error('Укажите ссылку на встречу с http:// или https://.');
            }
        }
        $options['reminder'] = (int)($input['reminder'] ?? 0);
        if (!isset(self::REMINDERS[$options['reminder']])) {
            throw new input_error('Выберите время напоминания из списка.');
        }
        $options['color'] = workplace_color::get($input['color'] ?? null);
        return $options;
    }

    public static function from_request(): array {
        return self::validate([
            'zone' => optional_param('meetingzone', service::ZONE, PARAM_RAW_TRIMMED),
            'allday' => optional_param('meetingallday', false, PARAM_BOOL),
            'important' => optional_param('meetingimportant', false, PARAM_BOOL),
            'place' => optional_param('meetingplace', '', PARAM_TEXT),
            'url' => optional_param('meetingurl', '', PARAM_RAW_TRIMMED),
            'busy' => optional_param('meetingbusy', true, PARAM_BOOL),
            'private' => optional_param('meetingprivate', false, PARAM_BOOL),
            'reminder' => optional_param('meetingreminder', 0, PARAM_INT),
            'rsvp' => optional_param('meetingrsvpnotice', false, PARAM_BOOL),
            'color' => optional_param('meetingcolor', 'neutral', PARAM_ALPHA),
        ]);
    }

    public static function interval(string $start, string $end, array $options): array {
        $zone = $options['zone'];
        if ($options['allday'] && preg_match('/\A(\d{4}-\d{2}-\d{2})(?:T\d{2}:\d{2})?\z/', $start, $match)) {
            try {
                return [calendar::timestamp($match[1], '00:00', $zone),
                    calendar::timestamp(calendar::next_date($match[1], $zone), '00:00', $zone)];
            } catch (\invalid_parameter_exception $error) {
                throw new input_error('Укажите корректную дату встречи.');
            }
        }
        return [commands::local_time($start, $zone), commands::local_time($end, $zone)];
    }
}
