<?php
namespace local_ustar\task_workspace;
defined('MOODLE_INTERNAL') || die();

/** Use epoch offsets inside each local day, including short and long DST days. */
final class calendar_board {
    private static function card(array $e, string $zone, string $style = ''): string {
        $at = userdate($e['startat'], '%H:%M', $zone);
        $time = !empty($e['allday']) ? 'Весь день' : $at;
        if (empty($e['allday']) && ($e['endat'] ?? 0) > $e['startat']) {
            $time .= '–' . userdate($e['endat'], '%H:%M', $zone);
        }
        $drag = empty($e['move']) ? '' : ' draggable="true" data-mid="'.(int)$e['params']['meetingid']
            .'" data-rev="'.(int)$e['move'].'" data-clock="'.$at.'"';
        return '<a class="hc-card '.(!empty($e['task'])?'hc-task':'').'" href="'.$e['href'].'"'.$drag
            .' style="'.$style.'" title="'.s($time.' · '.$e['title']).'">'
            .($drag ? '<span class="hc-touch" aria-hidden="true">⠿</span>' : '')
            .'<b>'.s($time).'</b> <span class="hc-title">'.s($e['title']).'</span></a>';
    }

    /** Greedy interval colouring, recomputed per connected group. */
    public static function layout(array $rows): array {
        usort($rows, static fn($a,$b)=>$a['top'] <=> $b['top']);
        $group = $ends = $out = [];
        foreach ($rows as $item) {
            if ($ends && max($ends) <= $item['top']) {
                foreach ($group as $row) { $out[] = $row + ['width'=>count($ends)]; }
                $group = $ends = [];
            }
            $i = 0;
            while (($ends[$i] ?? -1) > $item['top']) { $i++; }
            $ends[$i] = $item['top'] + $item['height'];
            $group[] = $item + ['column'=>$i];
        }
        foreach ($group as $row) { $out[] = $row + ['width'=>count($ends)]; }
        return $out;
    }

    public static function rooms(array $rooms, bool $filtered): string {
        $out = '<section class="hc-rooms"><h3>Занятость переговорных</h3>';
        if ($filtered) { return $out.'<p>Для просмотра брони выберите все события и все цвета.</p></section>'; }
        if (!$rooms) { return $out.'<p>За выбранный период бронирований нет.</p></section>'; }
        ksort($rooms);
        $out .= '<div>';
        foreach ($rooms as $date=>$slots) {
            foreach ($slots as $r) {
                $out .= '<article><b>'.s(date('d.m',strtotime($date)).' · '.$r['time']).'</b><br>'.s($r['label']).'</article>';
            }
        }
        return $out.'</div></section>';
    }

    public static function render($first, $end, $today, array $events, string $mode, bool $book, callable $tools): string {
        $zone = $first->getTimezone()->getName();
        $month = $mode === 'month';
        $out = '<div class="hc-board"><div class="hc-tools"><label>Поиск в периоде <input type="search" data-hc-search></label>'
            .'<button type="button" class="uw-btn" data-agenda>Расписание</button></div>';
        if ($book) {
            $out .= '<form hidden method="post" data-hc-move><input type="hidden" name="sesskey" value="'.sesskey().'">'
                .'<input type="hidden" name="action" value="meeting_move">';
            foreach (['meetingid','briefrevision','targetdate','targetclock'] as $name) {
                $out .= '<input type="hidden" name="'.$name.'">';
            }
            $out .= '</form>';
        }
        $out .= '<div class="hc-scroll"><div class="hc-grid hc-'.$mode.'">';
        $list = '<div data-hc-list hidden><h3>Расписание</h3>';
        $labels = ['Пн','Вт','Ср','Чт','Пт','Сб','Вс'];
        if ($month) {
            foreach ($labels as $name) { $out .= '<strong class="hc-head">'.$name.'</strong>'; }
            for ($n=1; $n<(int)$first->format('N'); $n++) { $out .= '<div class="hc-blank"></div>'; }
        } else {
            $out .= '<div class="hc-axis"><div class="hc-head">Часы</div>';
            $out .= '<div class="hc-all">День</div>';
            for ($hour=0; $hour<24; $hour++) { $out .= '<div>'.sprintf('%02d:00',$hour).'</div>'; }
            $out .= '</div>';
        }
        $now = time();
        for ($d=$first; $d<$end; $d=$d->modify('+1 day')) {
            $date = $d->format('Y-m-d');
            $caption = $labels[$d->format('N')-1].' '.$d->format('d.m');
            $start = $d->getTimestamp();
            $length = $d->modify('+1 day')->getTimestamp() - $start;
            $out .= '<section class="hc-col'.($today->format('Y-m-d')===$date?' hc-today':'').'" data-date="'.$date.'">'
                .'<div class="hc-head">'.$caption.$tools($date).'</div>';
            $items = $events[$date] ?? [];
            usort($items, static fn($a,$b)=>$a['startat'] <=> $b['startat']);
            $rows = [];
            if ($items) { $list .= '<section><h3>'.$caption.'</h3>'; }
            if (!$month) { $all = ''; }
            foreach ($items as $i=>$event) {
                $list .= self::card($event,$zone);
                if ($month) {
                    if ($i===4) { $out .= '<details><summary>Ещё '.(count($items)-4).'</summary>'; }
                    $out .= self::card($event,$zone);
                } else if (!empty($event['allday'])) {
                    $all .= self::card($event,$zone);
                } else {
                    $top = ($event['startat']-$start)/30;
                    $height = max(56,(($event['endat'] ?? $event['startat']+3600)-$event['startat'])/30);
                    $rows[] = ['event'=>$event,'height'=>$height,'top'=>$top];
                }
            }
            if ($items) { $list .= '</section>'; }
            if ($month && count($items)>4) { $out .= '</details>'; }
            if (!$month) {
                $out .= '<div class="hc-all">'.$all.'</div>';
                $out .= '<div class="hc-track" style="height:'.($length/30).'px">';
                for ($t=$start; $t<$start+$length; $t+=HOURSECS) {
                    $clock = userdate($t,'%H:%M',$zone);
                    $url = new \moodle_url('/local/ustar/tasks.php',['view'=>'meetings','meetingsection'=>'edit',
                        'meetingdate'=>$date,'slotstart'=>$t,'slotend'=>$t+HOURSECS]);
                    $out .= '<div class="hc-hour" data-clock="'.$clock.'">';
                    if ($book && $t>$now) {
                        $out .= '<a title="Создать встречу в '.$clock.'" aria-label="Создать встречу '.$caption.' '.$clock.'" href="'.$url->out().'">+</a>';
                    }
                    $out .= '</div>';
                }
                foreach (self::layout($rows) as $row) {
                    $style = 'top:'.$row['top'].'px;height:'.$row['height'].'px;left:calc((100% - 23px)*'
                        .$row['column'].'/'.$row['width'].');width:calc((100% - 23px)/'.$row['width'].')';
                    $out .= self::card($row['event'],$zone,$style);
                }
                if ($now >= $start && $now < $start+$length) {
                    $out .= '<span class="hc-now" data-start="'.$start.'" style="top:'.floor(($now-$start)/30).'px"></span>';
                }
                $out .= '</div>';
            }
            $out .= '</section>';
        }
        return $out.'</div></div>'.$list.(!$events?'<p>Событий нет.</p>':'').'</div></div>';
    }
}
