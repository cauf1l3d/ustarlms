<?php
namespace local_ustar\briefing;

use local_ustar\task_workspace\calendar;

defined('MOODLE_INTERNAL') || die();

/** Local calendar recurrence. Month days that do not exist are skipped. */
final class meeting_recurrence {
    public const FREQUENCIES = ['none' => 'Не повторяется', 'day' => 'По дням', 'week' => 'По неделям',
        'month' => 'По месяцам', 'year' => 'По годам'];
    public const ENDS = ['never' => 'Без окончания', 'count' => 'После указанного числа встреч', 'date' => 'В указанную дату'];
    public const HORIZON = 60;

    public static function definition(array $input, int $start, int $end, array $options): array {
        $zone = calendar::timezone($options['zone']);
        $anchor = (new \DateTimeImmutable('@' . $start))->setTimezone($zone);
        $finish = (new \DateTimeImmutable('@' . $end))->setTimezone($zone);
        $freq = $input['frequency'] ?? 'none';
        $every = (int)($input['every'] ?? 1);
        $ends = $input['ends'] ?? 'never';
        if ($freq === 'none' || !isset(self::FREQUENCIES[$freq]) || $every < 1 || $every > 30 || !isset(self::ENDS[$ends])) {
            throw new input_error('Проверьте правило повторения и интервал от 1 до 30.');
        }
        $days = array_values(array_unique(array_map('intval', $input['days'] ?? [])));
        sort($days);
        if ($freq === 'week' && !$days) {
            $days = [(int)$anchor->format('N')];
        }
        if ($days && (min($days) < 1 || max($days) > 7)) {
            throw new input_error('Выберите дни недели.');
        }
        $count = $ends === 'count' ? (int)($input['count'] ?? 0) : 0;
        $until = $ends === 'date' ? (string)($input['until'] ?? '') : '';
        if ($ends === 'count' && ($count < 2 || $count > 600)) {
            throw new input_error('Укажите от 2 до 600 встреч в серии.');
        }
        if ($ends === 'date') {
            try {
                $last = calendar::timestamp($until, '00:00', $options['zone']);
            } catch (\invalid_parameter_exception $error) {
                throw new input_error('Укажите корректную дату окончания серии.');
            }
            if ($last < $anchor->setTime(0, 0)->getTimestamp()) {
                throw new input_error('Серия заканчивается раньше начала.');
            }
        }
        return ['frequency' => $freq, 'every' => $every, 'days' => $freq === 'week' ? $days : [],
            'count' => $count, 'until' => $until, 'anchor' => $anchor->format('Y-m-d'),
            'clock' => $anchor->format('H:i'), 'endclock' => $finish->format('H:i'),
            'endday' => (int)$anchor->setTime(0, 0)->diff($finish->setTime(0, 0))->format('%a'), 'zone' => $options['zone']];
    }

    public static function matches(\DateTimeImmutable $day, array $rule): bool {
        $anchor = new \DateTimeImmutable($rule['anchor'], $day->getTimezone());
        if ($day == $anchor) {
            return true;
        }
        $days = (int)$anchor->diff($day)->format('%r%a');
        if ($days < 0) {
            return false;
        }
        $months = ((int)$day->format('Y') - (int)$anchor->format('Y')) * 12 + (int)$day->format('n') - (int)$anchor->format('n');
        return match ($rule['frequency']) {
            'day' => $days % $rule['every'] === 0,
            'week' => intdiv($days + (int)$anchor->format('N') - 1, 7) % $rule['every'] === 0
                && in_array((int)$day->format('N'), $rule['days'], true),
            'month' => $months % $rule['every'] === 0 && $day->format('j') === $anchor->format('j'),
            'year' => $months % ($rule['every'] * 12) === 0 && $day->format('j') === $anchor->format('j'),
        };
    }

    public static function slot(\DateTimeImmutable $day, array $rule): array {
        return [calendar::timestamp($day->format('Y-m-d'), $rule['clock'], $rule['zone']),
            calendar::timestamp($day->modify('+' . $rule['endday'] . ' days')->format('Y-m-d'), $rule['endclock'], $rule['zone'])];
    }
}
