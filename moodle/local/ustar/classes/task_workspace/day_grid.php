<?php
namespace local_ustar\task_workspace;

defined('MOODLE_INTERNAL') || die();

/** The same calendar entries become deadlines or time intervals on the day grid. */
final class day_grid {
    public static function render(\DateTimeImmutable $from, \DateTimeImmutable $to, array $entries,
            callable $slot): string {
        $start = $from->getTimestamp();
        $end = $to->getTimestamp();
        $height = max(1, (int)ceil(($end - $start) / HOURSECS * 64));
        $allday = $timed = $outside = [];
        foreach ($entries as $entry) {
            if ($entry['all']) {
                $allday[] = $entry['html'];
            } else if ($entry['end'] <= $start || $entry['start'] >= $end) {
                $outside[] = $entry['html'];
            } else {
                $timed[] = $entry;
            }
        }
        usort($timed, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);
        $lanes = [];
        foreach ($timed as &$entry) {
            $top = max(0, (int)floor(($entry['start'] - $start) / HOURSECS * 64));
            $actualend = (int)ceil((min($end, $entry['end']) - $start) / HOURSECS * 64);
            $bottom = max($top + 24, $actualend);
            $lane = 0;
            while (isset($lanes[$lane]) && $lanes[$lane] > $top) {
                $lane++;
            }
            $entry += ['top' => $top, 'height' => $bottom - $top, 'lane' => $lane];
            $lanes[$lane] = $bottom;
        }
        unset($entry);
        $width = max(230, count($lanes) * 133);
        $out = $allday ? '<section class="uw-day-allday"><strong>Весь день</strong>' . implode('', $allday) . '</section>' : '';
        if ($outside) {
            $out .= '<details class="uw-day-allday"><summary>Вне рабочего графика · ' . count($outside)
                . '</summary>' . implode('', $outside) . '</details>';
        }
        $out .= '<div class="uw-hours-scroll"><div class="uw-hours" style="--uw-hours-width:' . $width
            . 'px;--uw-hours-height:' . ($height + 24) . 'px">';
        $zone = $from->getTimezone();
        $time = $from->setTime((int)$from->format('G'), 0);
        if ($time < $from) {
            $time = $time->modify('+1 hour');
        }
        $time = $time > $from ? $from : $time;
        for (; $time < $to;) {
            $at = $time->getTimestamp();
            $stamp = $time->setTimezone($zone)->format('H:i');
            $top = (int)round(($at - $start) / HOURSECS * 64);
            $out .= '<div class="uw-hour-line" style="--uw-hour-y:' . $top . 'px"><time>' . s($stamp)
                . '</time>' . $slot($at, $stamp) . '</div>';
            $minute = (int)$time->format('i');
            $time = $time->setTimestamp($at + (60 - $minute) * MINSECS);
        }
        if ($start <= time() && time() < $end) {
            $top = (int)round((time() - $start) / HOURSECS * 64);
            $out .= '<div class="uw-hour-now" style="--uw-hour-y:' . $top . 'px"><time>'
                . $from->setTimestamp(time())->format('H:i') . '</time></div>';
        }
        $out .= '<div class="uw-hours-events">';
        $columns = max(1, count($lanes));
        foreach ($timed as $entry) {
            $out .= '<div class="uw-hour-event' . ($entry['task'] ? ' is-deadline' : '') . '" style="--uw-hour-y:'
                . $entry['top'] . 'px;--uw-event-height:' . $entry['height'] . 'px;--uw-event-left:'
                . round($entry['lane'] / $columns * 100, 4) . '%;--uw-event-width:' . round(100 / $columns, 4)
                . '%">' . $entry['html'] . '</div>';
        }
        return $out . '</div></div></div>';
    }
}
