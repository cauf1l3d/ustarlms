<?php
namespace local_ustar\task_workspace;

defined('MOODLE_INTERNAL') || die();

/** A compact link into the same personal agenda used by Workplace. */
final class feed_calendar {
    public static function render(int $actor, string $selection, \moodle_url $feed): string {
        if (!service::available() || !\local_ustar\team_access::active_actor($actor) || \local_ustar\view_as::active()) {
            return '';
        }
        $zone = service::policy_for($actor)['timezone'];
        [$chosen, $tomorrow, , $today] = agenda::window('day', $selection, $zone);
        [$month, $next] = agenda::window('month', $chosen->format('Y-m-d'), $zone);
        $events = agenda::events($actor, $month, $next);
        $marked = array_fill_keys(service::due_days($actor, 'mine', 'all', '', $month, $next), true);
        $items = [];
        $calendarurl = new \moodle_url('/local/ustar/tasks.php',
            ['view' => 'calendar', 'calview' => 'day', 'scope' => 'mine', 'focusdate' => $chosen->format('Y-m-d')]);
        foreach ($events as $event) {
            $marked[calendar::date($event['startat'], $zone)] = true;
            if ($event['startat'] >= $chosen->getTimestamp() && $event['startat'] < $tomorrow->getTimestamp()) {
                $items[] = [$event['startat'], $event['title'], $event['url'] ??
                    new \moodle_url('/local/ustar/tasks.php', $event['params'] + ['scope' => 'mine']), !empty($event['allday'])];
            }
        }
        $tasks = service::rows($actor, 'mine', 'all', 0, $chosen->getTimestamp(), $tomorrow->getTimestamp(), limit: 8);
        foreach ($tasks['items'] as $task) {
            $url = new \moodle_url($calendarurl, ['taskid' => $task['id']]);
            $url->set_anchor('uw-detail');
            $items[] = [$task['dueat'], $task['title'], $url, false];
        }
        usort($items, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $daylink = static function(\DateTimeImmutable $day) use ($feed): \moodle_url {
            return new \moodle_url($feed, ['agendadate' => $day->format('Y-m-d')], 'feed-agenda');
        };
        $out = '<aside class="u-feed__agenda" id="feed-agenda" aria-label="Календарь"><details open><summary>Календарь</summary>'
            . '<div class="u-feed__agenda-month">'
            . \html_writer::link($daylink($month->modify('-1 month')), '‹', ['aria-label' => 'Предыдущий месяц'])
            . '<strong>' . s(userdate($month->getTimestamp(), '%B %Y', $zone)) . '</strong>'
            . \html_writer::link($daylink($next), '›', ['aria-label' => 'Следующий месяц']) . '</div><div class="u-feed__agenda-days">';
        foreach (['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'] as $name) {
            $out .= '<span>' . $name . '</span>';
        }
        $out .= str_repeat('<span aria-hidden="true"></span>', (int)$month->format('N') - 1);
        for ($day = $month; $day < $next; $day = $day->modify('+1 day')) {
            $key = $day->format('Y-m-d');
            $attrs = ['aria-label' => userdate($day->getTimestamp(), '%d %B %Y', $zone)
                . (isset($marked[$key]) ? ', есть события' : '')];
            if ($day == $chosen) {
                $attrs['aria-current'] = 'true';
            }
            if ($day == $today) {
                $attrs['data-today'] = 'true';
            }
            if (isset($marked[$key])) {
                $attrs['data-marked'] = 'true';
            }
            $out .= \html_writer::link($daylink($day), $day->format('j'), $attrs);
        }
        $out .= '</div><ul class="u-feed__agenda-events">';
        foreach (array_slice($items, 0, 5) as [$at, $title, $url, $allday]) {
            $out .= '<li>' . \html_writer::link($url, s(($allday ? 'Весь день' : userdate($at, '%H:%M', $zone))
                . ' · ' . $title)) . '</li>';
        }
        return $out . (!$items ? '<li>На этот день событий нет.</li>' : '') . '</ul>'
            . \html_writer::link($calendarurl, 'Открыть календарь', ['class' => 'u-btn u-btn--small'])
            . '</details></aside>';
    }
}
