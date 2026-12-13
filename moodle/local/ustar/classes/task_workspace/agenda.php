<?php
namespace local_ustar\task_workspace;

use local_ustar\briefing\{meetings, service as briefing};

defined('MOODLE_INTERNAL') || die();

/** Date windows and ordered personal events shared by the summary and monthly calendar. */
final class agenda {
    public const CALENDAR_MODES = ['day' => 'День', 'workday' => 'Рабочий день', 'week' => 'Неделя',
        'month' => 'Месяц', 'year' => 'Год'];
    public const PERIODS = ['day' => 'Мой день', 'week' => 'Моя неделя', 'month' => 'Мой месяц'];

    public static function window(string $period, string $date, string $timezone): array {
        $zone = calendar::timezone($timezone);
        $now = new \DateTimeImmutable('today', $zone);
        $chosen = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date)
            ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone) : false;
        if (!$chosen || $chosen->format('Y-m-d') !== $date) {
            $chosen = $now;
        }
        $start = match ($period) {
            'month' => $chosen->modify('first day of this month'),
            'week' => $chosen->modify('monday this week'),
            'year' => $chosen->setDate((int)$chosen->format('Y'), 1, 1),
            default => $chosen,
        };
        $step = match ($period) {
            'month' => 'month',
            'week' => 'week',
            'year' => 'year',
            default => 'day',
        };
        return [$start, $start->modify('+1 ' . $step), $step, $now];
    }

    public static function workday(\DateTimeImmutable $day, array $policy, int $direction = 1): \DateTimeImmutable {
        while (!calendar::is_workday($day->format('Y-m-d'), $policy)) {
            $day = $day->modify($direction < 0 ? '-1 day' : '+1 day');
        }
        return $day;
    }

    public static function events(int $actor, \DateTimeImmutable $start, \DateTimeImmutable $end): array {
        global $DB;
        $from = $start->getTimestamp();
        $to = $end->getTimestamp();
        $items = array_merge(meetings::calendar_items($actor, $from, $to, $start->getTimezone()->getName()),
            briefing::calendar_items($actor, $from, $to));
        $personal = $DB->get_records_select('event',
            "userid = :userid AND eventtype = 'user' AND visible = 1 AND timestart < :finish
                AND (timestart >= :start OR timestart + timeduration > :overlap)",
            ['userid' => $actor, 'start' => $from, 'overlap' => $from, 'finish' => $to], 'timestart, id', 'id,name,timestart,timeduration');
        foreach ($personal as $event) {
            $begin = (int)$event->timestart;
            $finish = $begin + (int)$event->timeduration;
            $cursor = $start->setTimestamp(max($from, $begin));
            do {
                $next = $cursor->setTime(0, 0)->modify('+1 day');
                $items[] = ['startat' => $cursor->getTimestamp(), 'continued' => $cursor->getTimestamp() > $begin,
                    'endat' => min($finish, $next->getTimestamp()), 'title' => $event->name,
                    'url' => new \moodle_url('/calendar/view.php', ['view' => 'day', 'time' => $cursor->getTimestamp()])];
                $cursor = $next;
            } while ($cursor->getTimestamp() < min($finish, $to));
        }
        usort($items, static fn(array $a, array $b): int => $a['startat'] <=> $b['startat']);
        return $items;
    }
}
