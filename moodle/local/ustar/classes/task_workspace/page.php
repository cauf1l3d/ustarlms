<?php
namespace local_ustar\task_workspace;
use local_ustar\{chat_view, learning_tasks, forced_retraining, view_as, workplace_color};
use local_ustar\briefing\{meetings, page as briefing_page, service as briefing};
defined('MOODLE_INTERNAL') || die();

/** Presentation only. Every mutation is a POST to the domain commands. */
final class page {
    private static array $state;
    private static int $actor;
    private static array $status = ['assigned' => 'Назначена', 'in_progress' => 'В работе',
        'in_review' => 'На проверке', 'completed' => 'Принята', 'cancelled' => 'Отменена'];

    public static function render(int $actor, array $state): string {
        self::$actor = $actor;
        $state += ['period' => 'week', 'layout' => 'blocks', 'focusdate' => '', 'roomcalendar' => true,
            'projectid' => 0, 'projectstatus' => '', 'newdue' => '', 'briefreport' => 0, 'boardstatus' => '',
            'calview' => 'month', 'labelcolor' => '', 'colorsort' => 0, 'calfilter' => 'all', 'dueclockpreset' => ''];
        self::$state = $state;
        $manage = service::can_manage($actor);
        $cancreate = service::can_create($actor);
        if ($state['form'] === 'create' && $cancreate) {
            try {
                return '<div class="u-workspace">' . self::create_form() . '</div>';
            } catch (\required_capability_exception | \dml_missing_record_exception $error) {
                return '<div class="u-workspace"><p class="uw-notice">Форма задачи недоступна.</p>'
                    . self::link('Вернуться к задачам', ['form' => null]) . '</div>';
            }
        }
        $out = '<div class="u-workspace"><header class="uw-heading"><h1>Рабочее пространство</h1><div class="uw-actions">';
        if ($state['view'] === 'calendar' && self::harmony()) {
            $out = '<div class="u-workspace hc-space"><header class="uw-heading"><h1>Календарь</h1><div class="uw-actions">';
        }
        if ($cancreate) {
            $out .= self::link('Создать задачу', ['form' => 'create', 'taskid' => 0, 'newdue' => null, 'dueclockpreset' => null], 'uw-btn uw-primary');
        }
        if (meetings::can_book($actor) && !view_as::active()) {
            $out .= self::link('Назначить встречу', ['view' => 'meetings', 'meetingsection' => 'edit']);
        }
        $out .= '<a class="uw-btn" href="' . (new \moodle_url('/local/ustar/notebook.php'))->out() . '">Личный блокнот</a></div>';
        $out .= '</header><nav class="uw-tabs" aria-label="Рабочие разделы">';
        $tabs = ['overview' => 'Моя работа', 'kanban' => 'Задачи', 'projects' => 'Проекты', 'calendar' => 'Календарь'];
        if (!view_as::active()) {
            $tabs['plan'] = 'Мой план';
        }
        if (briefing::allowed($actor)) {
            $tabs['briefing'] = 'Брифинг';
        }
        $extra = ['checklists' => 'Чек-листы'];
        if ($manage) {
            $extra['control'] = 'Контроль';
        }
        $extra['analytics'] = $manage ? 'Аналитика' : 'Мои результаты';
        if ($manage) {
            $extra['rules'] = 'Правила';
            $extra['archive'] = 'Архив задач';
        }
        foreach ($tabs as $key => $label) {
            $current = $state['view'] === $key || ($key === 'calendar' && $state['view'] === 'meetings');
            $params = ['view' => $key, 'scope' => $key === 'overview' ? 'mine' : $state['scope']];
            $out .= \html_writer::link(new \moodle_url('/local/ustar/tasks.php', $params), s($label),
                ['class' => 'uw-tab' . ($current ? ' is-active' : '')] + ($current ? ['aria-current' => 'page'] : []));
        }
        $out .= '<details class="uw-section-menu"><summary class="uw-btn">' . s($extra[$state['view']] ?? 'Ещё') . '</summary><div>';
        foreach ($extra as $key => $label) {
            $active = $state['view'] === $key;
            $out .= \html_writer::link(self::url(['view' => $key, 'form' => null, 'taskid' => null,
                'projectid' => null, 'pageno' => 0]), s($label),
                ['class' => 'uw-btn'] + ($active ? ['aria-current' => 'page'] : []));
        }
        $out .= '<a class="uw-btn" href="' . (new \moodle_url('/local/ustar/tasks.php', ['tab' => 'checklists']))->out()
            . '">Адаптационные листы</a></div></details></nav>';
        if (in_array($state['view'], ['overview', 'kanban', 'calendar', 'control', 'analytics', 'archive'], true)
                && !$state['projectid']) {
            $out .= '<div class="uw-scope">';
            $scopes = ['mine' => 'Мои задачи'] + ($manage ? ['team' => 'Команда'] : []) + ['outgoing' => 'Поставленные мной'];
            foreach ($scopes as $key => $label) {
                $out .= self::link($label, ['scope' => $key, 'pageno' => 0], 'uw-chip' . ($state['scope'] === $key ? ' is-active' : ''));
            }
            $out .= '</div>';
        }
        if (meetings::allowed($actor)) {
            $extra['meetings'] = 'Встречи';
        }
        $tabs += $extra;
        if (!isset($tabs[$state['view']])) { $out .= '<div class="uw-panel">Раздел недоступен для вашей роли.</div>'; }
        else {
            switch ($state['view']) {
                case 'kanban':
                    try {
                        $out .= self::kanban();
                    } catch (\required_capability_exception $error) {
                        $out .= '<div class="uw-notice">Проект недоступен.</div>';
                    }
                    break;
                case 'plan': $out .= self::plan(); break;
                case 'briefing': $out .= '<div class="uw-brief-section">' . (new briefing_page($actor, $state))->briefing() . '</div>'; break;
                case 'meetings':
                    try { $out .= '<div class="uw-brief-section">' . (new briefing_page($actor, $state))->meetings() . '</div>'; }
                    catch (\required_capability_exception $error) { $out .= '<div class="uw-notice">Встреча недоступна.</div>'; }
                    break;
                case 'calendar':
                case 'projects':
                    try {
                        $out .= $state['view'] === 'projects' ? self::project_view() : self::calendar();
                    } catch (\required_capability_exception $error) {
                        $out .= '<div class="uw-notice">Проект недоступен.</div>';
                    }
                    break;
                case 'archive': $out .= self::overview(true); break;
                case 'checklists': $out .= self::checklists(); break;
                case 'control': $out .= self::control(); break;
                case 'analytics': $out .= self::analytics(); break;
                case 'rules': $out .= self::rules(); break;
                default: $out .= self::overview();
            }
        }
        if ($state['form'] === 'template' && $manage) { $out .= self::template_form(); }
        if ($state['taskid']) {
            try { $out .= self::detail($state['taskid']); }
            catch (\required_capability_exception $e) { $out .= '<div class="uw-notice">Задача недоступна в вашей текущей области.</div>'; }
        }
        return $out . '</div>';
    }

    private static function url(array $changes = []): \moodle_url {
        $s = self::$state;
        $params = ['view' => $s['view'], 'scope' => $s['scope'], 'filter' => $s['filter'], 'month' => $s['month'],
            'q' => $s['q'], 'pageno' => $s['page'], 'period' => $s['period'], 'layout' => $s['layout'],
            'focusdate' => $s['focusdate'], 'calview' => $s['calview'], 'calfilter' => $s['calfilter'] === 'all' ? null : $s['calfilter'], 'labelcolor' => $s['labelcolor'] ?: null,
            'colorsort' => $s['colorsort'] ?: null,
            'projectid' => $s['projectid'] ?: null,
            'projectstatus' => $s['projectstatus'] ?: null, 'roomcalendar' => $s['roomcalendar'] ? 1 : 0,
            'boardstatus' => ($s['boardstatus'] ?? '') ?: null, 'briefreport' => ($s['briefreport'] ?? 0) ?: null,
            'briefweek' => ($s['briefweek'] ?? '') ?: null, 'briefsection' => ($s['briefsection'] ?? '') ?: null,
            'briefdept' => ($s['briefdept'] ?? '') ?: null];
        return new \moodle_url('/local/ustar/tasks.php', array_filter(array_merge($params, $changes), static fn($v) => $v !== null));
    }
    private static function link(string $label, array $params, string $class = 'uw-btn'): string {
        return \html_writer::link(self::url($params), s($label), ['class' => $class]);
    }
    private static function hidden(string $name, $value): string {
        return \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }
    private static function form(string $action, array $params = []): string {
        return '<form method="post" enctype="multipart/form-data" action="' . self::url($params)->out() . '" class="uw-form">'
            . self::hidden('sesskey', sesskey()) . self::hidden('action', $action);
    }
    private static function field(string $label, string $name, $value = '', string $type = 'text', string $extra = ''): string {
        if (isset(self::$state['input'][$name]) && is_string(self::$state['input'][$name]) && $type !== 'file') { $value = self::$state['input'][$name]; }
        return '<label class="uw-field"><span>' . s($label) . '</span><input type="' . s($type) . '" name="' . s($name)
            . '" value="' . s((string)$value) . '" ' . $extra . '></label>';
    }
    private static function select(string $label, string $name, array $options, $selected): string {
        if (isset(self::$state['input'][$name]) && is_string(self::$state['input'][$name])) { $selected = self::$state['input'][$name]; }
        return '<label class="uw-field"><span>' . s($label) . '</span>'
            . \html_writer::select($options, $name, $selected, false, ['class' => 'uw-select']) . '</label>';
    }
    private static function textarea(string $label, string $name, string $value = ''): string {
        if (isset(self::$state['input'][$name]) && is_string(self::$state['input'][$name])) { $value = self::$state['input'][$name]; }
        return '<label class="uw-field"><span>' . s($label) . '</span><textarea name="' . s($name) . '" rows="3">' . s($value) . '</textarea></label>';
    }
    private static function buttons(string $label): string { return '<div class="uw-actions"><button type="submit" class="uw-btn uw-primary">' . s($label) . '</button></div>'; }
    private static function badge(array $task): string {
        $class = ($task['late'] || $task['reviewlate']) ? 'uw-danger' : ($task['status'] === 'completed' ? 'uw-success' : ($task['status'] === 'in_review' ? 'uw-info' : ''));
        return '<span class="uw-badge ' . $class . '">' . s($task['reviewlate'] ? 'Просрочена проверка' : ($task['late'] ? 'Просрочена' : (self::$status[$task['status']] ?? $task['status']))) . '</span>';
    }
    private static function due(array $task): string {
        return $task['dueat'] ? userdate($task['dueat'], '%d.%m · %H:%M', $task['timezone']) : 'Без срока';
    }
    private static function row(array $task): string {
        $type = ['checklist' => 'Чек-лист', 'task' => 'Поручение', 'retraining' => 'Обучение'][$task['kind']] ?? 'Поручение';
        $icon = $task['kind'] === 'checklist' ? '☷' : ($task['kind'] === 'retraining' ? '↻' : '✓');
        return '<a class="uw-task"' . workplace_color::attributes($task['labelcolor'] ?? null) . ' href="' . self::url(['taskid' => $task['id']])->out() . '"><span class="uw-task-icon" aria-hidden="true">' . $icon . '</span>
            <span class="uw-grow"><strong>' . self::priority($task) . s($task['title']) . '</strong><span class="uw-task-meta">' . s($task['assignee']) . ' · '
            . s(self::due($task)) . ' · ' . $type . ($task['photo'] ? ' · Фотоотчёт' : '') . '</span></span>' . self::badge($task) . '</a>';
    }
    private static function pagination(array $rows): string {
        $out = '<div class="uw-pagination"><span>Всего: ' . $rows['total'] . ' · страница ' . ($rows['page'] + 1) . '</span>';
        if ($rows['page']) { $out .= self::link('Назад', ['pageno' => $rows['page'] - 1]); }
        if ($rows['hasmore']) { $out .= self::link('Дальше', ['pageno' => $rows['page'] + 1]); }
        return $out . '</div>';
    }
    private static function stats(array $summary): string {
        return '<div class="uw-stats"><div><span>В работе</span><strong>' . $summary['active'] . '</strong><small>Активные поручения</small></div>
            <div><span>На проверке</span><strong>' . $summary['review'] . '</strong><small>Ожидают решения</small></div>
            <div><span>Требуют внимания</span><strong class="uw-red-text">' . $summary['late'] . '</strong><small>' . self::link('Все просроченные', ['filter' => 'late', 'pageno' => 0], 'uw-overdue-link') . '</small></div></div>';
    }
    private static function priority(array $task): string {
        return empty($task['important']) ? '' : '<span class="uw-priority" role="img" aria-label="Важная задача">🔥</span> ';
    }

    private static function task_entries(array $rows, string $layout): string {
        if (!$rows['items']) {
            return '<p class="uw-empty">Нет задач по выбранному фильтру.</p>';
        }
        if ($layout === 'list') {
            return implode('', array_map(self::row(...), $rows['items']));
        }
        $groups = $layout === 'blocks' ? array_fill_keys(array_keys(self::$status), []) : ['' => []];
        foreach ($rows['items'] as $task) {
            $groups[$layout === 'blocks' ? $task['status'] : ''][] = $task;
        }
        $out = '';
        foreach ($groups as $status => $tasks) {
            if (!$tasks) {
                continue;
            }
            $out .= $status === '' ? '' : '<h3 class="uw-group-title">' . s(self::$status[$status]) . '</h3>';
            if ($layout === 'cards') {
                $out .= '<div class="uw-summary-cards">';
                foreach ($tasks as $task) {
                    $out .= '<article class="uw-board-card">' . self::row($task)
                        . ($task['description'] !== '' ? '<p>' . s(\core_text::substr($task['description'], 0, 150)) . '</p>' : '') . '</article>';
                }
                $out .= '</div>';
            } else {
                $out .= implode('', array_map(self::row(...), $tasks));
            }
        }
        return $out;
    }

    private static function overview(bool $archive = false): string {
        $s = self::$state;
        $period = isset(agenda::PERIODS[$s['period']]) ? $s['period'] : 'week';
        $layouts = ['blocks' => 'Группы по статусам', 'cards' => 'Карточки', 'list' => 'Список'];
        $layout = isset($layouts[$s['layout']]) ? $s['layout'] : 'blocks';
        [$start, $end, $step, $today] = agenda::window($period, $s['focusdate'], service::policy_for(self::$actor)['timezone']);
        $from = $start->getTimestamp();
        $to = $end->getTimestamp();
        $alllate = $s['filter'] === 'late';
        $unbounded = $archive || $alllate;
        $rows = service::rows(self::$actor, $s['scope'], $s['filter'], $s['page'], $unbounded ? 0 : $from, $unbounded ? 0 : $to, $s['q'],
            '', '', 50, 0, $archive, false, $s['labelcolor'], colorsort: (bool)$s['colorsort']);
        $out = '<section class="uw-panel uw-commandbar"><form method="get" class="uw-tools">'
            . self::hidden('view', $s['view']) . self::hidden('scope', $s['scope']);
        if (!$archive) {
            $out .= self::select('Период', 'period', agenda::PERIODS, $period)
                . self::field('Дата', 'focusdate', $s['focusdate'] ?: $today->format('Y-m-d'), 'date');
        }
        $out .= self::select('Вид задач', 'layout', $layouts, $layout)
            . self::select('Статус', 'filter', ['all' => 'Все', 'active' => 'В работе', 'review' => 'На проверке',
                'late' => 'Все просроченные', 'done' => 'Завершённые'], $s['filter'])
            . self::select('Цвет', 'labelcolor', ['' => 'Все цвета'] + workplace_color::OPTIONS, $s['labelcolor'])
            . self::select('Порядок', 'colorsort', ['По сроку', 'По цвету'], $s['colorsort'])
            . self::field('Найти задачу', 'q', $s['q'], 'search')
            . '<button class="uw-btn">Показать</button></form></section>';
        if (!$archive) {
            $summary = service::summary(self::$actor, $s['scope'], $from, $to);
            $summary['late'] = service::summary(self::$actor, $s['scope'])['late'];
            $out .= self::stats($summary);
        }
        $entries = $rows['items'] || $unbounded ? self::task_entries($rows, $layout)
            : '<div class="uw-empty"><p>За выбранный период задач по этим условиям нет.</p>'
                . self::link('Задачи за все даты', ['view' => 'kanban', 'pageno' => 0, 'boardstatus' => null]) . '</div>';
        $out .= '<div class="uw-overview-grid' . ($archive ? ' uw-overview-single' : '') . '">'
            . '<section class="uw-panel"><div class="uw-panel-head"><h2>' . ($archive ? 'Архив задач' : 'Задачи')
            . '</h2><span class="uw-badge">' . $rows['total'] . '</span></div>'
            . $entries . '</section>';
        if (!$archive) {
            $events = agenda::events(self::$actor, $start, $end);
            $days = service::due_days(self::$actor, $s['scope'], $s['filter'], $s['q'], $start, $end);
            $out .= '<aside class="uw-panel uw-agenda"><div class="uw-panel-head"><h2>Календарь периода</h2><div class="uw-actions">'
                . self::link('←', ['focusdate' => $start->modify('-1 ' . $step)->format('Y-m-d'), 'pageno' => 0])
                . self::link('Сегодня', ['focusdate' => null, 'pageno' => 0])
                . self::link('→', ['focusdate' => $start->modify('+1 ' . $step)->format('Y-m-d'), 'pageno' => 0])
                . '</div></div>' . self::mini_calendar($start, $end, $today, $events, $days, $period)
                . '<h3>Встречи и события</h3>';
            foreach ($events as $event) {
                $continued = !empty($event['continued']);
                $time = userdate($event['startat'], $continued ? '%d.%m' : '%d.%m · %H:%M', $start->getTimezone()->getName());
                $out .= self::event_link($event, $continued ? $time . ' · продолжается' : $time);
            }
            if (!$events) {
                $out .= '<p class="uw-muted">В этом периоде встреч и событий нет.</p>';
            }
            $out .= '</aside>';
        }
        return $out . '</div>' . self::pagination($rows);
    }

    private static function event_link(array $event, string $time): string {
        $url = $event['url'] ?? self::url($event['params']);
        return \html_writer::link($url, s($time . ' · ' . $event['title']), ['class' => 'uw-event uw-event-meeting',
            'data-work-color' => workplace_color::get($event['labelcolor'] ?? null)]);
    }

    private static function mini_calendar(\DateTimeImmutable $start, \DateTimeImmutable $end, \DateTimeImmutable $today,
            array $events, array $taskdays, string $period): string {
        $days = array_fill_keys($taskdays, true);
        $zone = $start->getTimezone()->getName();
        foreach ($events as $event) {
            $days[calendar::date($event['startat'], $zone)] = true;
        }
        $label = $period === 'day' ? $start->format('d.m.Y')
            : $start->format('d.m') . ' — ' . $end->modify('-1 day')->format('d.m.Y');
        $out = '<p class="uw-period-label">' . s($label) . '</p><div class="uw-mini-calendar">';
        foreach (['Пн','Вт','Ср','Чт','Пт','Сб','Вс'] as $day) {
            $out .= '<span class="uw-muted">' . $day . '</span>';
        }
        $first = $start->modify('monday this week');
        $last = $end->modify('-1 day')->modify('sunday this week')->modify('+1 day');
        for ($cursor = $first; $cursor < $last; $cursor = $cursor->modify('+1 day')) {
            $date = $cursor->format('Y-m-d');
            $marked = isset($days[$date]);
            $isToday = $cursor == $today;
            $url = self::url(['period' => 'day', 'focusdate' => $date, 'pageno' => 0]);
            $attributes = [
                'class' => 'uw-mini-day' . ($cursor < $start || $cursor >= $end ? ' is-outside' : '')
                    . ($isToday ? ' is-today' : '') . ($marked ? ' has-events' : ''),
                'aria-label' => $cursor->format('d.m.Y') . ($marked ? ' · есть задачи или события' : ''),
            ];
            if ($isToday) {
                $attributes['aria-current'] = 'date';
            }
            $out .= \html_writer::link($url, $cursor->format('j'), $attributes);
        }
        return $out . '</div>';
    }

    private static function kanban(): string {
        $state = self::$state;
        if ($state['projectid']) {
            return self::project_kanban(projects::get($state['projectid'], self::$actor));
        }
        $labels = ['start' => 'Взять в работу', 'report' => 'Подготовить отчёт',
            'approve' => 'Принять результат', 'return' => 'Вернуть с комментарием'];
        $out = '<section class="uw-panel"><div class="uw-panel-head"><div><h2>Канбан задач</h2>'
            . '<p>Перетащите карточку или выберите действие на ней.</p></div></div>'
            . '<details class="uw-board-filters"' . ($state['q'] !== '' || $state['labelcolor'] !== '' || $state['colorsort'] ? ' open' : '')
            . '><summary>Поиск и фильтры</summary><form method="get" class="uw-search">' . self::hidden('view', 'kanban') . self::hidden('scope', $state['scope'])
            . self::select('Цвет', 'labelcolor', ['' => 'Все цвета'] + workplace_color::OPTIONS, $state['labelcolor'])
            . self::select('Порядок', 'colorsort', ['По сроку', 'По цвету'], $state['colorsort'])
            . self::field('Поиск по задачам', 'q', $state['q'], 'search') . '<button class="uw-btn">Найти</button>'
            . ($state['q'] !== '' ? self::link('Сбросить поиск', ['q' => null, 'pageno' => 0, 'boardstatus' => null]) : '')
            . '</form></details></section>';
        $out .= '<div class="uw-board" data-task-board>';
        foreach (self::$status as $status => $label) {
            $number = $state['boardstatus'] === $status ? $state['page'] : 0;
            $rows = service::rows(self::$actor, $state['scope'], 'all', $number, 0, 0, $state['q'], '', $status,
                labelcolor: $state['labelcolor'], colorsort: (bool)$state['colorsort']);
            $out .= '<section class="uw-board-column" data-board-column="' . s($status) . '" aria-label="' . s($label)
                . '"><header><h3>' . s($label) . '</h3><span class="uw-badge">' . $rows['total'] . '</span></header>';
            foreach ($rows['items'] as $item) {
                $moves = service::kanban_moves($item, self::$actor);
                $out .= '<article class="uw-board-card"' . workplace_color::attributes($item['labelcolor'])
                    . ($moves ? ' draggable="true"' : '') . '>'
                    . '<a class="uw-board-title" href="' . self::url(['taskid' => $item['id']])->out() . '#uw-detail">'
                    . self::priority($item) . s($item['title']) . '</a><span class="uw-task-meta">' . s($item['assignee']) . ' · ' . s(self::due($item))
                    . '</span>' . self::badge($item);
                if ($moves) {
                    $out .= self::form('kanban_move')
                        . self::hidden('movetaskid', $item['id']) . self::hidden('version', $item['version']);
                    foreach ($moves as $target => $move) {
                        $out .= '<button type="submit" class="uw-btn" name="target" value="' . s($target) . '">'
                            . s($labels[$move]) . '</button>';
                    }
                    $out .= '</form>';
                }
                $out .= '</article>';
            }
            if (!$rows['items']) { $out .= '<p class="uw-muted uw-board-empty">Пока пусто</p>'; }
            if ($rows['page']) { $out .= self::link('← Назад', ['boardstatus' => $status, 'pageno' => $rows['page'] - 1]); }
            if ($rows['hasmore']) { $out .= self::link('Ещё задачи →', ['boardstatus' => $status, 'pageno' => $rows['page'] + 1]); }
            $out .= '</section>';
        }
        return $out . '</div>';
    }

    private static function plan(): string {
        $state = self::$state;
        $layout = personal_plan::layout(self::$actor);
        $columns = $layout['columns'];
        $revision = self::hidden('revision', $layout['revision']);
        $out = '<section class="uw-panel"><div class="uw-panel-head"><div><h2>Мой план</h2>'
            . '<p>Распределите свои задачи по колонкам. Рабочие статусы и сроки видны на карточках.</p></div>';
        if (count($columns) < personal_plan::MAX_COLUMNS) {
            $out .= '<details class="uw-plan-create"><summary class="uw-btn">Добавить колонку</summary>'
                . self::form('plan_add') . $revision
                . self::field('Название', 'columntitle', '', 'text', 'required maxlength="60"')
                . self::select('Цвет', 'columncolor', personal_plan::COLORS, 'neutral') . self::buttons('Добавить')
                . '</form></details>';
        }
        $out .= '</div><form method="get" class="uw-search">' . self::hidden('view', 'plan') . self::hidden('scope', 'mine')
            . self::field('Поиск по задачам', 'q', $state['q'], 'search') . '<button class="uw-btn">Найти</button></form></section>';
        $out .= '<div class="uw-board uw-plan-board" data-task-board aria-label="Колонки моего плана">';
        $choices = array_map(static fn($column) => $column['title'], $columns);
        $order = array_keys($columns);
        foreach ($columns as $key => $column) {
            $position = array_search($key, $order, true);
            $currentpage = $state['boardstatus'] === $key ? $state['page'] : 0;
            $rows = personal_plan::cards(self::$actor, $layout, $key, $currentpage, $state['q']);
            $out .= '<section class="uw-board-column" data-board-column="' . s($key) . '" data-plan-color="' . s($column['color'])
                . '" aria-label="' . s($column['title']) . '"><header><h3>' . s($column['title']) . '</h3><span class="uw-badge">'
                . $rows['total'] . '</span></header>';
            $out .= '<details class="uw-plan-settings"><summary>Настроить колонку</summary>' . self::form('plan_edit')
                . $revision . self::hidden('column', $key) . self::field('Название', 'columntitle', $column['title'], 'text', 'required maxlength="60"')
                . self::select('Цвет', 'columncolor', personal_plan::COLORS, $column['color']) . self::buttons('Сохранить') . '</form>'
                . '<div class="uw-actions">';
            foreach (['plan_left' => 'Левее', 'plan_right' => 'Правее', 'plan_remove' => 'Удалить'] as $action => $label) {
                if (($action === 'plan_left' && $position === 0) || ($action === 'plan_right' && $position === count($order) - 1)
                        || ($action === 'plan_remove' && $key === personal_plan::DEFAULT_COLUMN)) {
                    continue;
                }
                $out .= self::form($action) . $revision . self::hidden('column', $key)
                    . ($action === 'plan_remove' ? '<span class="uw-muted">Задачи вернутся в колонку «'
                        . s($choices[personal_plan::DEFAULT_COLUMN]) . '».</span>' : '')
                    . '<button class="uw-btn" type="submit">' . s($label) . '</button></form>';
            }
            $out .= '</div></details>';
            foreach ($rows['items'] as $item) {
                $out .= '<article class="uw-board-card" draggable="true">'
                    . '<a class="uw-board-title" href="' . self::url(['taskid' => $item->id])->out() . '#uw-detail">'
                    . s($item->title) . '</a>'
                    . '<span class="uw-task-meta">' . s(self::due(['dueat' => $item->dueat, 'timezone' => $item->timezone ?? 'Europe/Moscow']))
                    . '</span><span class="uw-badge">' . s(self::$status[$item->status]) . '</span>'
                    . self::form('plan_move') . $revision . self::hidden('movetaskid', $item->id)
                    . self::select('Колонка', 'column', $choices, $key)
                    . '<button class="uw-btn" type="submit">Переместить</button></form></article>';
            }
            if (!$rows['items']) {
                $out .= '<p class="uw-muted uw-board-empty">' . ($state['q'] === '' ? 'Нет задач' : 'По вашему запросу задач нет') . '</p>';
            }
            if ($rows['page']) { $out .= self::link('← Назад', ['boardstatus' => $key, 'pageno' => $rows['page'] - 1]); }
            if ($rows['hasmore']) { $out .= self::link('Ещё задачи →', ['boardstatus' => $key, 'pageno' => $rows['page'] + 1]); }
            $out .= '</section>';
        }
        return $out . '</div>';
    }

    private static function project_view(): string {
        $s = self::$state;
        $project = $s['projectid'] ? projects::get($s['projectid'], self::$actor) : null;
        $cancreate = service::can_manage(self::$actor) && !view_as::active();
        if (!$project) {
            $status = isset(projects::STATUSES[$s['projectstatus']]) ? $s['projectstatus'] : '';
            $items = projects::list(self::$actor, $status, $s['page'] * 30, 31, $s['labelcolor'], (bool)$s['colorsort']);
            $out = '<section class="uw-panel uw-commandbar"><div class="uw-panel-head"><h2>Проекты</h2>'
                . ($cancreate ? self::link('Создать проект', ['form' => 'project'], 'uw-btn uw-primary') : '') . '</div><div class="uw-filters">';
            foreach (['' => 'Все'] + projects::STATUSES as $key => $label) {
                $out .= self::link($label, ['form' => null, 'projectstatus' => $key, 'pageno' => 0],
                    'uw-chip' . ($key === $status ? ' is-active' : ''));
            }
            $out .= '</div><form method="get" class="uw-search">' . self::hidden('view', 'projects')
                . self::hidden('projectstatus', $status)
                . self::select('Цвет проекта', 'labelcolor', ['' => 'Все цвета'] + workplace_color::OPTIONS, $s['labelcolor'])
                . self::select('Порядок', 'colorsort', ['По названию', 'По цвету'], $s['colorsort'])
                . '<button class="uw-btn">Показать</button></form></section>';
            if ($s['form'] === 'project' && $cancreate) {
                $out .= self::project_form(null, []);
            }
            $out .= '<div class="uw-summary-cards">';
            foreach (array_slice($items, 0, 30) as $item) {
                $out .= '<article class="uw-panel uw-project-card"' . workplace_color::attributes($item->labelcolor)
                    . '><span class="uw-badge">' . s(projects::STATUSES[$item->status])
                    . '</span><h3>' . self::link($item->title, ['projectid' => $item->id, 'pageno' => 0, 'labelcolor' => null], 'uw-project-title')
                    . '</h3>' . ($item->enddate ? '<p>Срок ' . s($item->enddate) . '</p>' : '') . '</article>';
            }
            if (!$items) {
                $out .= '<p class="uw-empty">Проектов по выбранному фильтру пока нет.</p>';
            }
            $out .= '</div><div class="uw-actions">'
                . ($s['page'] ? self::link('Назад', ['pageno' => $s['page'] - 1]) : '')
                . (count($items) > 30 ? self::link('Дальше', ['pageno' => $s['page'] + 1]) : '');
            return $out . '</div>';
        }
        $roster = projects::roster($project);
        $people = service::names(array_keys($roster));
        $canedit = projects::can_edit($project, self::$actor) && !view_as::active();
        $out = '<section class="uw-panel uw-project-card"' . workplace_color::attributes($project->labelcolor) . '>'
            . self::link('← Проекты', ['projectid' => null, 'pageno' => 0, 'labelcolor' => null])
            . '<div class="uw-panel-head"><h2>' . s($project->title) . '</h2><span class="uw-badge">'
            . s(projects::STATUSES[$project->status]) . '</span></div>'
            . '<p class="uw-project-copy">' . nl2br(s($project->description)) . '</p>'
            . ($project->startdate || $project->enddate ? '<p>Период ' . s(($project->startdate ?: '…') . ' — ' . ($project->enddate ?: '…')) . '</p>' : '')
            . '<div class="uw-actions"><a class="uw-btn" href="#uw-project-board">Канбан проекта</a>'
            . self::link('Календарь проекта', ['view' => 'calendar', 'pageno' => 0])
            . ($cancreate && $project->status === 'active' ? self::link('Добавить задачу', ['form' => 'create'], 'uw-btn uw-primary') : '')
            . ($canedit ? self::link('Настроить проект', ['form' => 'project']) : '') . '</div>'
            . '<details class="uw-project-roster"><summary>Участники · ' . count($roster) . '</summary><ul>';
        $labels = ['owner' => 'Руководитель', 'moderator' => 'Куратор', 'member' => 'Участник'];
        foreach ($roster as $id => $role) {
            $out .= '<li>' . s(($people[$id] ?? 'Сотрудник недоступен') . ' · ' . $labels[$role]) . '</li>';
        }
        $out .= '</ul></details></section>';
        if ($canedit && $s['form'] === 'project') {
            $out .= self::project_form($project, $roster);
        }
        return $out . self::project_kanban($project);
    }

    private static function project_kanban(\stdClass $project): string {
        $s = self::$state;
        $stages = project_board::stages($project);
        $keys = array_keys($stages);
        $labels = array_column($stages, 'title', null);
        $choices = array_combine($keys, $labels);
        $canedit = projects::can_edit($project, self::$actor) && $project->status === 'active' && !view_as::active();
        $revision = self::hidden('projectrevision', $project->revision) . self::hidden('projectid', $project->id);
        $out = '<section class="uw-panel" id="uw-project-board"><div class="uw-panel-head"><h2>Канбан проекта</h2>'
            . ($s['view'] === 'kanban' ? self::link('К проекту', ['view' => 'projects', 'pageno' => 0]) : '');
        if ($canedit && count($stages) < project_board::MAX_STAGES) {
            $out .= '<details><summary class="uw-btn">Добавить колонку</summary>'
                . self::form('project_stage_add', ['view' => 'projects']) . $revision
                . self::field('Название колонки', 'stagetitle', '', 'text', 'required maxlength="60"')
                . self::select('Цвет колонки', 'stagecolor', workplace_color::OPTIONS, 'neutral')
                . self::buttons('Добавить') . '</form></details>';
        }
        $out .= '</div><form class="uw-search" method="get">' . self::hidden('view', 'projects')
            . self::hidden('projectid', $project->id)
            . self::field('Найти в проекте', 'q', $s['q'], 'search')
            . self::select('Цвет задачи', 'labelcolor', ['' => 'Все цвета'] + workplace_color::OPTIONS, $s['labelcolor'])
            . self::select('Порядок', 'colorsort', ['По сроку', 'По цвету'], $s['colorsort'])
            . '<button class="uw-btn">Показать</button></form></section><div class="uw-board uw-plan-board" data-task-board>';
        foreach ($stages as $key => $stage) {
            $currentpage = $s['boardstatus'] === $key ? $s['page'] : 0;
            $rows = service::rows(self::$actor, 'accessible', 'all', $currentpage, 0, 0, $s['q'],
                projectid: (int)$project->id, labelcolor: $s['labelcolor'], projectstage: $key, colorsort: (bool)$s['colorsort']);
            $out .= '<section class="uw-board-column" data-board-column="' . s($key) . '"'
                . workplace_color::attributes($stage['color']) . '><header><h3>' . s($stage['title'])
                . '</h3><span class="uw-badge">' . $rows['total'] . '</span></header>';
            if ($canedit) {
                $out .= self::project_stage_controls($key, $stage, $keys, $revision);
            }
            foreach ($rows['items'] as $item) {
                $movable = project_board::can_move($project, $item, self::$actor);
                $out .= '<article class="uw-board-card"' . workplace_color::attributes($item['labelcolor'])
                    . ($movable ? ' draggable="true"' : '') . '>' . self::row($item);
                if ($movable) {
                    $out .= self::form('project_stage_move', ['view' => 'projects']) . $revision
                        . self::hidden('movetaskid', $item['id']) . self::hidden('version', $item['version'])
                        . self::select('Колонка', 'projectstage', $choices, $key)
                        . '<button type="submit" class="uw-btn">Переместить</button></form>';
                }
                $out .= '</article>';
            }
            if (!$rows['items']) {
                $out .= '<p class="uw-muted uw-board-empty">Нет задач</p>';
            }
            if ($rows['page']) {
                $out .= self::link('← Назад', ['boardstatus' => $key, 'pageno' => $rows['page'] - 1]);
            }
            if ($rows['hasmore']) {
                $out .= self::link('Ещё задачи →', ['boardstatus' => $key, 'pageno' => $rows['page'] + 1]);
            }
            $out .= '</section>';
        }
        return $out . '</div>';
    }

    private static function project_stage_controls(string $key, array $stage, array $keys, string $revision): string {
        $index = array_search($key, $keys, true);
        $params = $revision . self::hidden('projectstage', $key);
        $out = '<details class="uw-plan-settings"><summary>Настроить колонку</summary>'
            . self::form('project_stage_edit', ['view' => 'projects']) . $params
            . self::field('Название колонки', 'stagetitle', $stage['title'], 'text', 'required maxlength="60"')
            . self::select('Цвет колонки', 'stagecolor', workplace_color::OPTIONS, $stage['color'])
            . self::buttons('Сохранить') . '</form><div class="uw-actions">';
        $actions = [];
        if ($index > 0) { $actions['project_stage_left'] = 'Левее'; }
        if ($index < count($keys) - 1) { $actions['project_stage_right'] = 'Правее'; }
        if (!in_array($key, ['todo', 'doing', 'done'], true)) { $actions['project_stage_remove'] = 'Удалить колонку'; }
        foreach ($actions as $action => $label) {
            $out .= self::form($action, ['view' => 'projects']) . $params
                . ($action === 'project_stage_remove' ? '<small>Задачи перейдут в первую базовую колонку.</small>' : '')
                . '<button type="submit" class="uw-btn">' . $label . '</button></form>';
        }
        return $out . '</div></details>';
    }

    private static function project_form(?\stdClass $project, array $roster): string {
        $out = '<section class="uw-panel uw-editor"><div class="uw-panel-head"><h2>'
            . ($project ? 'Настройки проекта' : 'Новый проект') . '</h2>' . self::link('Закрыть', ['form' => null]) . '</div>'
            . self::form('project_save') . self::hidden('form', 'project')
            . self::hidden('projectrevision', $project->revision ?? 0)
            . self::field('Название', 'projecttitle', $project->title ?? '', 'text', 'required maxlength="160"')
            . self::textarea('Цель и описание', 'projectdescription', $project->description ?? '')
            . self::select('Цвет проекта', 'projectcolor', workplace_color::OPTIONS, $project->labelcolor ?? 'neutral')
            . '<div class="uw-form-grid">' . self::field('Начало', 'projectstart', $project->startdate ?? '', 'date')
            . self::field('Срок', 'projectend', $project->enddate ?? '', 'date') . '</div>';
        if (!$project || (int)$project->ownerid === self::$actor) {
            $choices = array_map(static fn(array $person) => $person['name'], recipients::catalog(self::$actor, false)['people']);
            foreach (service::names(array_keys($roster)) as $id => $name) {
                if ($id !== self::$actor) {
                    $choices[$id] ??= $name;
                }
            }
            $out .= self::select('Статус проекта', 'projectstate', projects::STATUSES, $project->status ?? 'active')
                . '<div class="uw-form-grid">'
                . self::people_picker('Участники', 'projectmembers', $choices, array_keys($roster, 'member'))
                . self::people_picker('Кураторы', 'projectmoderators', $choices, array_keys($roster, 'moderator'))
                . '</div>';
        } else {
            $out .= self::hidden('projectstate', $project->status);
        }
        return $out . self::buttons('Сохранить проект') . '</form></section>';
    }

    private static function people_picker(string $label, string $name, array $choices, array $selected = []): string {
        $selected = array_map('intval', self::$state['input'][$name] ?? $selected);
        $out = '<details class="uw-people-picker" data-people-picker' . ($selected ? ' open' : '') . '><summary>'
            . s($label) . ' <span data-people-count>' . count($selected) . '</span></summary>'
            . '<label class="uw-field"><span>Фильтр по имени</span><input type="search" data-people-search></label><div class="uw-people-list">';
        foreach ($choices as $id => $person) {
            $out .= '<label data-person-option><input type="checkbox" name="' . s($name) . '[]" value="' . (int)$id
                . '"' . (in_array((int)$id, $selected, true) ? ' checked' : '') . '> ' . s($person) . '</label>';
        }
        return $out . ($choices ? '' : '<span class="uw-muted">Нет доступных сотрудников.</span>') . '</div></details>';
    }

    public static function harmony(): bool {
        return !get_config('local_ustar','classicui') && ($_COOKIE['ustarclassic'] ?? '') !== '1';
    }

    private static function calendar(): string {
        $s = self::$state;
        $mode = isset(agenda::CALENDAR_MODES[$s['calview']]) ? $s['calview'] : 'month';
        $policy = service::policy_for(self::$actor);
        $zoneid = $policy['timezone'];
        $date = $s['focusdate'];
        if ($date === '' && preg_match('/\A\d{4}-\d{2}\z/', $s['month'])) {
            $date = $s['month'] . '-01';
        }
        [$anchor] = agenda::window('day', $date, $zoneid);
        [$first, $end, $step, $today] = agenda::window($mode, $anchor->format('Y-m-d'), $zoneid);
        $fullday = $first;
        if ($mode === 'workday') {
            $first = agenda::workday($first, $policy);
            $fullday = $first;
            $day = $first->format('Y-m-d');
            $end = $first->setTimestamp(calendar::timestamp($day, $policy['endclock'], $zoneid));
            $first = $first->setTimestamp(calendar::timestamp($day, $policy['startclock'], $zoneid));
        }
        $startat = $first->getTimestamp();
        $endat = $end->getTimestamp();
        $previous = $first->modify('-1 ' . $step);
        $next = $first->modify('+1 ' . $step);
        if ($mode === 'workday') {
            $previous = agenda::workday($previous, $policy, -1);
            $next = agenda::workday($next, $policy);
        }
        $project = $s['projectid'] ? projects::get($s['projectid'], self::$actor) : null;
        $canmeet = !$project && meetings::allowed(self::$actor);
        $canbook = $canmeet && meetings::can_book(self::$actor) && !view_as::active();
        $canassign = (!$project || $project->status === 'active') && service::can_create(self::$actor);
        $scope = $project ? 'accessible' : $s['scope'];
        $color = $s['labelcolor'];
        $label = match ($mode) {
            'year' => $first->format('Y'),
            'month' => userdate($startat, '%B %Y', $zoneid),
            'week' => $first->format('d.m') . ' — ' . $end->modify('-1 day')->format('d.m.Y'),
            default => userdate($startat, '%A, %d.%m.%Y', $zoneid),
        };
        $dateparams = static fn(?\DateTimeImmutable $day): array => [
            'focusdate' => $day?->format('Y-m-d'), 'month' => null, 'pageno' => 0, 'taskid' => null,
        ];
        $out = '<section class="uw-panel"><div class="uw-panel-head"><div><h2>'
            . ($project ? s($project->title) . ' · ' : '') . s($label) . '</h2><small>' . s($zoneid)
            . ($mode === 'workday' ? ' · ' . s($policy['startclock'] . '–' . $policy['endclock']) : '')
            . '</small></div><div class="uw-actions">'
            . self::link('‹ Предыдущий', $dateparams($previous))
            . self::link('Сегодня', $dateparams(null))
            . self::link('Следующий ›', $dateparams($next));
        if ($project) {
            $out .= self::link('К проекту', ['view' => 'projects', 'pageno' => 0, 'labelcolor' => null]);
        } else if ($canmeet) {
            $out .= self::link('Мои встречи', ['view' => 'meetings'])
                . self::link($s['roomcalendar'] ? 'Скрыть занятость' : 'Занятость переговорных',
                    ['roomcalendar' => $s['roomcalendar'] ? 0 : 1]);
        }
        $out .= '</div></div><div class="uw-calendar-toolbar"><nav aria-label="Масштаб календаря" class="uw-actions">';
        foreach (agenda::CALENDAR_MODES as $key => $name) {
            $out .= \html_writer::link(self::url(['calview' => $key] + $dateparams($mode === 'workday' ? $first : $anchor)),
                s($name), ['class' => 'uw-chip' . ($key === $mode ? ' is-active' : '')]
                    + ($key === $mode ? ['aria-current' => 'true'] : []));
        }
        $out .= '</nav><form method="get" class="uw-search">'
            . self::hidden('view', 'calendar') . self::hidden('scope', $s['scope']) . self::hidden('calview', $mode)
            . self::hidden('projectid', $s['projectid']) . self::hidden('roomcalendar', $s['roomcalendar'] ? 1 : 0)
            . self::field('Дата', 'focusdate', $anchor->format('Y-m-d'), 'date')
            . self::hidden('calfilter', $s['calfilter'])
            . '<nav class="hc-switch" aria-label="События">';
        foreach (['all' => 'Все', 'tasks' => 'Задачи', 'meetings' => 'Встречи'] as $key => $filter) {
            $out .= \html_writer::link(self::url(['calfilter'=>$key, 'pageno'=>0]), $filter,
                $key === $s['calfilter'] ? ['aria-current'=>'true'] : []);
        }
        $out .= '</nav>'
            . self::select('Цвет', 'labelcolor', ['' => 'Все цвета'] + workplace_color::OPTIONS, $color)
            . '<button class="uw-btn">Показать</button></form></div>';

        $events = $rooms = [];
        if (!$project && $s['calfilter'] !== 'tasks') {
            $eventstart = $mode === 'workday' ? $fullday : $first;
            $eventend = $mode === 'workday' ? $fullday->modify('+1 day') : $end;
            foreach (agenda::events(self::$actor, $eventstart, $eventend) as $event) {
                if ($color === '' || $color === workplace_color::get($event['labelcolor'] ?? null)) {
                    $events[calendar::date($event['startat'], $zoneid)][] = $event;
                }
            }
            if ($canmeet && $s['roomcalendar'] && ($color === '' || $color === 'neutral')) {
                foreach (meetings::room_schedule(self::$actor, $startat, $endat, $mode === 'year' ? 367 : 42) as $booking) {
                    $day = $first->setTimestamp($booking['startat'])->setTime(0, 0);
                    while ($day->getTimestamp() < $booking['endat']) {
                        $tomorrow = $day->modify('+1 day');
                        $begin = max($booking['startat'], $day->getTimestamp());
                        $finish = min($booking['endat'], $tomorrow->getTimestamp());
                        $rooms[$day->format('Y-m-d')][] = ['label' => $booking['room'] . ' · ' . $booking['organizer'],
                            'time' => userdate($begin, '%H:%M', $zoneid) . '–'
                                . ($finish === $tomorrow->getTimestamp() ? '24:00' : userdate($finish, '%H:%M', $zoneid))];
                        $day = $tomorrow;
                    }
                }
            }
        }
        if ($mode === 'year') {
            $counts = $s['calfilter'] === 'meetings' ? []
                : service::calendar_year_counts(self::$actor, $scope, (int)($project->id ?? 0), $color, $first, $end);
            return $out . self::calendar_year($first, $today, $counts, $events, $rooms) . '</section>';
        }

        $taskstart = $mode === 'workday' ? $fullday->getTimestamp() : $startat;
        $taskend = $mode === 'workday' ? $fullday->modify('+1 day')->getTimestamp() : $endat;
        $rows = $s['calfilter'] === 'meetings' ? ['items' => [], 'hasmore' => false, 'page' => 0]
            : service::rows(self::$actor, $scope, 'all', $s['page'], $taskstart, $taskend,
                limit: 150, projectid: (int)($project->id ?? 0), labelcolor: $color);
        if (self::harmony() && in_array($mode, ['day','week','month'], true)) {
            foreach ($rows['items'] as $task) {
                $url = self::url(['taskid'=>$task['id']]);
                $url->set_anchor('uw-detail');
                $events[calendar::date($task['dueat'], $zoneid)][] = ['startat'=>(int)$task['dueat'],
                    'endat'=>(int)$task['dueat'], 'title'=>$task['title'], 'url'=>$url, 'task'=>true];
            }
            foreach ($events as &$items) {
                foreach ($items as &$e) {
                    $e['href'] = ($e['url'] ?? self::url($e['params']))->out();
                }
                unset($e);
            }
            unset($items);
            if ($rows['hasmore'] || $rows['page']) {
                $out .= '<p>Показана часть задач. Остальные доступны на других страницах.</p>' . self::pagination($rows);
            }
            $out .= calendar_board::render($first, $end, $today, $events, $mode, $canbook,
                static function(string $date) use ($canassign, $canbook, $today): string {
                    $buttons = $canassign ? self::link('Создать задачу', ['form'=>'create','newdue'=>$date,'taskid'=>null]) : '';
                    if ($canbook && $date >= $today->format('Y-m-d')) {
                        $buttons .= self::link('Назначить встречу', ['view'=>'meetings','meetingsection'=>'edit','meetingdate'=>$date]);
                    }
                    return $buttons ? '<details class="hc-add"><summary aria-label="Добавить на '.$date.'">+</summary>'
                        . $buttons . '</details>' : '';
                });
            if ($canmeet && $s['roomcalendar']) {
                $out .= calendar_board::rooms($rooms, $s['calfilter'] === 'tasks' || !in_array($color,['','neutral'],true));
            }
            return $out . '</section>';
        }
        if (in_array($mode, ['day', 'workday'], true)) {
            $entries = [];
            foreach ($events[$first->format('Y-m-d')] ?? [] as $event) {
                $when = !empty($event['allday']) ? 'Весь день' : userdate($event['startat'], '%H:%M', $zoneid);
                $eventend = $event['endat'] ?? $event['startat'];
                if (empty($event['allday']) && $eventend > $event['startat']) {
                    $when .= '–' . userdate($eventend, '%H:%M', $zoneid);
                }
                $entries[] = ['start' => $event['startat'], 'end' => max($event['startat'] + 1, $eventend),
                    'all' => !empty($event['allday']), 'task' => false, 'html' => self::event_link($event, $when)];
            }
            foreach ($rows['items'] as $task) {
                $url = self::url(['taskid' => $task['id']]);
                $url->set_anchor('uw-detail');
                $entries[] = ['start' => $task['dueat'], 'end' => $task['dueat'] + 1, 'all' => false, 'task' => true,
                    'html' => \html_writer::link($url,
                        s(userdate($task['dueat'], '%H:%M', $zoneid) . ' · ' . $task['title']),
                        ['class' => 'uw-event' . ($task['late'] ? ' is-late' : '')])];
            }
            $datekey = $first->format('Y-m-d');
            $slot = static function(int $at, string $stamp) use ($canassign, $canbook, $datekey): string {
                $links = $canassign ? self::link('Задача', ['form' => 'create', 'newdue' => $datekey,
                    'dueclockpreset' => $stamp, 'taskid' => null], 'uw-chip') : '';
                if ($canbook && $at > time()) {
                    $links .= self::link('Встреча', ['view' => 'meetings', 'meetingsection' => 'edit',
                        'meetingdate' => $datekey, 'slotstart' => $at, 'slotend' => $at + HOURSECS], 'uw-chip');
                }
                return $links;
            };
            $out .= day_grid::render($first, $end, $entries, $slot);
            foreach ($rooms[$datekey] ?? [] as $room) {
                $out .= '<span class="uw-event uw-event-room"><strong>' . s($room['time']) . '</strong> · '
                    . s($room['label']) . '</span>';
            }
            return $out . '</section>' . ($rows['hasmore'] || $rows['page'] ? self::pagination($rows) : '');
        }
        $items = [];
        foreach ($rows['items'] as $task) {
            $items[calendar::date($task['dueat'], $zoneid)][] = $task;
        }
        $grid = in_array($mode, ['week', 'month'], true);
        $out .= '<div class="uw-calendar-scroll"><div class="' . ($grid ? 'uw-calendar' : 'uw-calendar-day') . '">';
        if ($grid) {
            foreach (['ПН','ВТ','СР','ЧТ','ПТ','СБ','ВС'] as $day) {
                $out .= '<div class="uw-dayhead">' . $day . '</div>';
            }
        }
        $begin = $mode === 'month' ? $first->modify('monday this week') : $first;
        $finish = $mode === 'month' ? $end->modify('-1 day')->modify('sunday this week')->modify('+1 day') : $end;
        for ($day = $begin; $day < $finish; $day = $day->modify('+1 day')) {
            $key = $day->format('Y-m-d');
            $inside = $day >= $first && $day < $end;
            $out .= self::calendar_day($day, $today, $inside, $grid, $canassign, $canbook,
                $items[$key] ?? [], $events[$key] ?? [], $rooms[$key] ?? []);
        }
        return $out . '</div></div></section>' . ($rows['hasmore'] || $rows['page'] ? self::pagination($rows) : '');
    }

    private static function calendar_year(\DateTimeImmutable $start, \DateTimeImmutable $today,
            array $counts, array $events, array $rooms): string {
        $out = '<div class="uw-calendar-year">';
        for ($month = $start; $month < $start->modify('+1 year'); $month = $month->modify('+1 month')) {
            $days = '';
            $total = 0;
            $out .= '<section class="uw-year-month"><h3>' . self::link(
                userdate($month->getTimestamp(), '%B', $month->getTimezone()->getName()),
                ['calview' => 'month', 'focusdate' => $month->format('Y-m-d'), 'pageno' => 0], 'uw-year-title')
                . '</h3>';
            foreach (['Пн','Вт','Ср','Чт','Пт','Сб','Вс'] as $label) {
                $days .= '<span class="uw-muted">' . $label . '</span>';
            }
            for ($i = 1; $i < (int)$month->format('N'); $i++) {
                $days .= '<span aria-hidden="true"></span>';
            }
            for ($day = $month; $day < $month->modify('+1 month'); $day = $day->modify('+1 day')) {
                $key = $day->format('Y-m-d');
                $count = ($counts[$key] ?? 0) + count($events[$key] ?? []) + count($rooms[$key] ?? []);
                $total += $count;
                $days .= \html_writer::link(self::url(['calview' => 'day', 'focusdate' => $key, 'pageno' => 0]),
                    $day->format('j'), ['class' => 'uw-mini-day' . ($count ? ' has-events' : '')
                        . ($day == $today ? ' is-today' : ''), 'aria-label' => $day->format('d.m.Y') . ' · записей ' . $count]);
            }
            $out .= '<details class="uw-year-days"><summary>Дни · записей ' . $total
                . '</summary><div class="uw-mini-calendar">' . $days . '</div></details></section>';
        }
        return $out . '</div>';
    }

    private static function calendar_day(\DateTimeImmutable $day, \DateTimeImmutable $today, bool $inside, bool $grid,
            bool $canassign, bool $canbook, array $tasks, array $events, array $rooms): string {
        $key = $day->format('Y-m-d');
        $zone = $day->getTimezone()->getName();
        $out = '<div class="uw-day' . ($key === $today->format('Y-m-d') ? ' is-today' : '') . ($inside ? '' : ' is-outside')
            . '"><div class="uw-day-top"><time datetime="' . $key . '" class="uw-daynum">';
        if ($grid) {
            $out .= '<span class="uw-mobile-date">' . s(userdate($day->getTimestamp(), '%a', $zone)) . '</span>';
        }
        if ($grid && $inside) {
            $out .= self::link($day->format('j'), ['calview' => 'day', 'focusdate' => $key, 'pageno' => 0], 'uw-day-link');
        } else {
            $out .= s($grid ? $day->format('j') : userdate($day->getTimestamp(), '%a, %d.%m', $zone));
        }
        $out .= '</time>';
        if ($inside && ($canassign || ($canbook && $key >= $today->format('Y-m-d')))) {
            $out .= '<details class="uw-day-tools"><summary aria-label="Добавить на ' . $day->format('d.m.Y') . '">+</summary><div>';
            if ($canassign) {
                $out .= self::link('Создать задачу', ['form' => 'create', 'newdue' => $key, 'taskid' => null]);
            }
            if ($canbook && $key >= $today->format('Y-m-d')) {
                $out .= self::link('Назначить встречу', ['view' => 'meetings', 'meetingsection' => 'edit', 'meetingdate' => $key]);
            }
            $out .= '</div></details>';
        }
        $out .= '</div>';
        $lines = [];
        foreach ($events as $event) {
            $time = !empty($event['allday']) ? 'Весь день'
                : (!empty($event['continued']) ? 'Продолжается' : userdate($event['startat'], '%H:%M', $zone));
            $lines[] = ['at' => $event['startat'], 'html' => self::event_link($event, $time)];
        }
        foreach ($tasks as $task) {
            $lines[] = ['at' => $task['dueat'], 'html' => '<a class="uw-event' . ($task['late'] ? ' is-late' : '') . '"'
                . workplace_color::attributes($task['labelcolor']) . ' href="' . self::url(['taskid' => $task['id']])->out()
                . '#uw-detail">' . self::priority($task) . s(userdate($task['dueat'], '%H:%M', $zone) . ' · ' . $task['title']) . '</a>'];
        }
        usort($lines, static fn(array $a, array $b): int => $a['at'] <=> $b['at']);
        $out .= implode('', array_column($lines, 'html'));
        foreach ($rooms as $room) {
            $out .= '<span class="uw-event uw-event-room"><strong>' . s($room['time']) . '</strong> · ' . s($room['label']) . '</span>';
        }
        return $out . (!$grid && !$lines && !$rooms ? '<p class="uw-muted">В этот период событий нет.</p>' : '') . '</div>';
    }
    private static function checklists(): string {
        $s = self::$state;
        $rows = service::rows(self::$actor, $s['scope'], 'all', $s['page'], 0, 0, '', 'checklist');
        $out = '<div class="uw-panel-head"><div><h2>Чек-листы рабочего дня</h2><p>Каждое выполнение — отдельный отчёт.</p></div>';
        if (service::can_manage(self::$actor)) { $out .= self::link('Новый шаблон', ['form' => 'template', 'templateid' => 0]); }
        $out .= '</div><section class="uw-panel">';
        foreach ($rows['items'] as $task) { $out .= self::row($task); }
        if (!$rows['items']) { $out .= '<div class="uw-empty">Назначенных рабочих чек-листов пока нет.</div>'; }
        $out .= '</section>' . self::pagination($rows);
        if (service::can_manage(self::$actor)) {
            $out .= '<h2 class="uw-section-title">Мои шаблоны</h2><div class="uw-template-grid">';
            foreach (service::templates(self::$actor) as $template) {
                $out .= '<article class="uw-panel uw-template"><span class="uw-badge">Шаблон · v' . $template->revision . '</span><h3>' . s($template->title) . '</h3>
                    <div class="uw-actions">' . self::link('Редактировать', ['form' => 'template', 'templateid' => $template->id])
                    . self::link('Назначить', ['form' => 'create', 'templateid' => $template->id], 'uw-btn uw-primary') . '</div></article>';
            }
            $out .= '</div><h2 class="uw-section-title">Повторяемые серии</h2><div class="uw-panel">';
            foreach (service::series(self::$actor) as $series) {
                $out .= '<div class="uw-series"><div><strong>' . s($series->title) . '</strong><p>' . s(service::name($series->assigneeid)) . ' · '
                    . s(['active'=>'Активна','paused'=>'Приостановлена','cancelled'=>'Отменена','finished'=>'Завершена'][$series->status]) . ' · до ' . s($series->enddate) . '</p></div>';
                if (!in_array($series->status, ['cancelled','finished'], true)) {
                    $out .= self::form('series') . self::hidden('seriesid', $series->id) . self::hidden('revision', $series->revision)
                        . '<div class="uw-actions"><button name="seriesstatus" value="' . ($series->status === 'active' ? 'paused' : 'active') . '" class="uw-btn">'
                        . ($series->status === 'active' ? 'Приостановить' : 'Возобновить') . '</button><button name="seriesstatus" value="cancelled" class="uw-btn">Остановить серию</button></div></form>';
                }
                $out .= '</div>';
            }
            $out .= '</div><p class="uw-footnote">Остановка серии прекращает новые назначения. Уже созданные выполнения отменяются отдельно с причиной.</p>';
        }
        return $out;
    }
    private static function control(): string {
        $s = self::$state;
        $out = '<h2 class="uw-section-title">Результаты к проверке</h2><section class="uw-panel">';
        $rows = service::rows(self::$actor, $s['scope'], 'review', $s['page']);
        foreach ($rows['items'] as $task) { $out .= self::row($task); }
        if (!$rows['items']) { $out .= '<div class="uw-empty">Нет отчётов, ожидающих решения.</div>'; }
        $out .= '</section>' . self::pagination($rows) . '<h2 class="uw-section-title">Просрочено исполнение</h2><section class="uw-panel">';
        $late = service::rows(self::$actor, $s['scope'], 'late', $s['page']);
        foreach ($late['items'] as $task) { $out .= self::row($task); }
        if (!$late['items']) { $out .= '<div class="uw-empty">Просроченных задач нет.</div>'; }
        return $out . '</section>' . self::pagination($late) . '<div class="uw-notice">Срок проверки учитывается отдельно. Задержка проверяющего не превращает вовремя сданный отчёт в просрочку исполнителя.</div>';
    }
    private static function analytics(): string {
        $month = self::$state['month'];
        $date = preg_match('/\A\d{4}-\d{2}\z/', $month) ? $month . '-01' : '';
        [$first, $end] = agenda::window('month', $date, service::policy_for(self::$actor)['timezone']);
        $rows = service::analytics(self::$actor, self::$state['scope'], $first->getTimestamp(), $end->getTimestamp());
        $planned = array_sum(array_column($rows, 'due')); $accepted = array_sum(array_column($rows, 'accepted'));
        $out = '<div class="uw-panel-head"><h2>Результаты за ' . s($first->format('m.Y')) . '</h2><div class="uw-actions">'
            . self::link('‹', ['month' => $first->modify('-1 month')->format('Y-m')]) . self::link('›', ['month' => $first->modify('+1 month')->format('Y-m')]) . '</div></div>';
        $out .= '<div class="uw-stats"><div><span>Выполнено</span><strong>' . ($planned ? round($accepted / $planned * 100) : '—') . ($planned ? '%' : '') . '</strong><small>'
            . $accepted . ' из ' . $planned . ' назначений к сроку</small></div><div><span>Принято</span><strong>' . array_sum(array_column($rows,'accepted'))
            . '</strong><small>Подтверждённые результаты</small></div><div><span>На проверке</span><strong>' . array_sum(array_column($rows,'review')) . '</strong><small>Ожидают решения</small></div></div>';
        if ($rows) {
            $out .= '<p>Начислено ' . array_sum(array_column($rows,'coins')) . ' USCOIN · Просрочено ' . array_sum(array_column($rows,'late')) . '</p>';
        }
        $out .= '<div class="uw-panel uw-table-wrap"><table data-report="tasks-' . $first->format('Y-m') . '" class="uw-table"><thead><tr><th>Сотрудник</th><th>Принято</th><th>К сроку</th><th>Сдано в срок и принято</th><th>На проверке</th><th>Просрочено</th><th>Выполнено, %</th><th>USCOIN</th></tr></thead><tbody>';
        foreach ($rows as $row) { $out .= '<tr><td>' . s($row['fullname']) . '</td><td>' . $row['accepted'] . '</td><td>' . $row['due'] . '</td><td>' . $row['ontime']
            . '</td><td>' . $row['review'] . '</td><td>' . $row['late'] . '</td><td>' . round(100*$row['accepted']/$row['due']) . '</td><td>' . (int)$row['coins'] . '</td></tr>'; }
        if (!$rows) { $out .= '<tr><td colspan="8">Нет назначений с наступившим сроком.</td></tr>'; }
        return $out . '</tbody></table></div><div class="uw-notice">Учитываются задачи с наступившим сроком. Отменённые и будущие назначения исключены. Приватный блокнот не участвует в аналитике.</div>';
    }
    private static function weekdays(array $days): string {
        if (isset(self::$state['input']['weekdays']) && is_array(self::$state['input']['weekdays'])) { $days = array_map('intval', self::$state['input']['weekdays']); }
        $out = '<div class="uw-weekdays"><span>Рабочие дни</span>';
        foreach ([1=>'Пн',2=>'Вт',3=>'Ср',4=>'Чт',5=>'Пт',6=>'Сб',7=>'Вс'] as $i=>$label) {
            $out .= '<label><input type="checkbox" name="weekdays[]" value="' . $i . '" ' . (in_array($i,$days,true)?'checked':'') . '> ' . $label . '</label>';
        }
        return $out . '</div>';
    }
    private static function rules(): string {
        global $DB;
        $p = service::policy_for(self::$actor);
        $record = $DB->get_record('local_ustar_task_settings',['ownerid'=>self::$actor]);
        $out = '<section class="uw-panel uw-editor"><h2>Моё правило контроля</h2><p class="uw-footnote">Правило закрепляется в новых задачах и сериях. Уже назначенные задачи сохраняют прежнюю версию.</p>'
            . self::form('rules') . self::hidden('revision',$record ? $record->revision : 0)
            . '<div class="uw-form-grid">' . self::field('Часовой пояс','timezone',$p['timezone'])
            . self::select('Учёт времени','mode',['work'=>'По рабочему календарю','calendar'=>'Календарное время'],$p['mode'])
            . self::field('Начало рабочего дня','startclock',$p['startclock'],'time') . self::field('Окончание рабочего дня','endclock',$p['endclock'],'time')
            . self::field('Напомнить исполнителю за минут · 0 выключает','remindminutes',$p['remindminutes'],'number','min="0" max="43200"')
            . self::field('Срок проверки, минут','reviewminutes',$p['reviewminutes'],'number','min="15" max="43200"') . '</div>'
            . self::weekdays($p['weekdays']) . self::textarea('Исключённые даты · ГГГГ-ММ-ДД, по одной на строке','excludedates',implode("\n",$p['excludedates']))
            . '<h3>Цепочка эскалации</h3><div data-rule-levels>';
        if (isset(self::$state['input']['levelminutes']) && is_array(self::$state['input']['levelminutes'])) {
            $p['levels'] = [];
            foreach (array_slice(self::$state['input']['levelminutes'],0,5) as $i => $delay) {
                $p['levels'][] = ['minutes'=>(int)$delay, 'recipient'=>self::$state['input']['levelrecipient'][$i]??'parent'];
            }
        }
        foreach ($p['levels'] as $level) { $out .= self::level_row($level); }
        $out .= '</div><button type="button" class="uw-btn" data-add-level>Добавить уровень</button><template data-level-template>'
            . self::level_row(['recipient'=>'parent','minutes'=>1440]) . '</template><div class="uw-notice">Для проверки цепочка начинается с руководителя проверяющего. Если руководитель не найден, уведомление поступает участникам очереди HRD с явным полномочием.</div>'
            . self::buttons('Сохранить правило') . '</form></section>';
        return $out;
    }
    private static function level_row(array $level): string {
        return '<div class="uw-builder-row">' . self::select('Получатель','levelrecipient[]',
            ['direct'=>'Прямой руководитель','parent'=>'Следующий руководитель','hrd'=>'HRD · исключения'],$level['recipient'])
            . self::field('Через минут после срока','levelminutes[]',$level['minutes'],'number','min="1" max="43200"')
            . '<button type="button" class="uw-btn" data-remove-row aria-label="Удалить уровень">×</button></div>';
    }
    private static function recipient_picker(array $params, array $options, string $department, string $position,
            int $assignee): string {
        $out = '<form method="get" class="uw-form" data-recipient-filter>';
        foreach ($params as $key => $value) {
            $out .= self::hidden($key, $value);
        }
        return $out . '<div class="uw-form-grid">'
            . self::select('1. Отдел', 'departmentid', ['' => 'Выберите отдел'] + $options['departments'], $department)
            . self::select('2. Должность', 'positionid', ['' => 'Выберите должность'] + $options['positions'], $position)
            . self::select('3. Сотрудник', 'assigneeid', [0 => 'Выберите сотрудника'] + $options['people'], $assignee)
            . '</div><button class="uw-btn">Применить выбор</button></form>';
    }

    private static function create_form(): string {
        $s = self::$state;
        $policy = service::policy_for(self::$actor);
        $managed = service::can_manage(self::$actor);
        $individual = !$managed || !empty($s['parentid']) || !empty($s['briefreport']);
        $mode = $individual ? 'person' : ($s['targetmode'] ?? 'person');
        $mode = isset(recipients::MODES[$mode]) ? $mode : 'person';
        [$department, $position, $assignee] = [$s['departmentid'], $s['positionid'], (int)$s['assigneeid']];
        $report = null;
        if ($s['briefreport']) {
            try {
                $report = briefing::linked_report(self::$actor, $s['briefreport']);
            } catch (\required_capability_exception | \dml_missing_record_exception $error) {
                return '<div class="uw-notice">Отчёт для поручения недоступен.</div>';
            }
        }
        $catalog = recipients::catalog(self::$actor, !$individual, !$report);
        $ids = recipients::selection($catalog, $mode, $department, $position, $assignee);
        $count = count($ids);
        $valid = $count > 0 && $count <= recipients::MAX_BATCH;
        $out = '<section class="uw-editor uw-panel" id="uw-editor" data-task-assignment data-catalog="'
            . s(service::json($catalog)) . '" data-limit="' . recipients::MAX_BATCH . '"><div class="uw-panel-head"><h1>'
            . ($report ? 'Поручение по брифингу' : 'Новая задача') . '</h1>'
            . self::link('Закрыть', ['form' => '']) . '</div>';
        $filters = ['form' => 'create'] + array_intersect_key($s, array_flip(
            ['scope', 'view', 'briefreport', 'briefweek', 'briefsection', 'briefdept', 'parentid', 'templateid', 'projectid', 'newdue', 'dueclockpreset', 'period', 'layout', 'focusdate', 'month']));
        $out .= '<form method="get" class="uw-form" action="#uw-editor" data-assignment-picker>';
        foreach ($filters as $key => $value) {
            $out .= self::hidden($key, $value);
        }
        $positions = array_filter($catalog['positions'], static fn($row) => !$department || $row['department'] === $department);
        $people = array_filter($catalog['people'], static fn($row) => (!$department || $row['department'] === $department)
            && (!$position || $row['position'] === $position));
        $out .= '<fieldset class="uw-recipient-fields"><legend>Кому назначить</legend><div class="uw-form-grid">'
            . ($individual ? self::hidden('targetmode', 'person') : self::select('Получатель', 'targetmode', recipients::MODES, $mode))
            . self::select('Отдел', 'departmentid', ['' => $mode === 'department' ? 'Выберите отдел' : 'Все доступные отделы']
                + array_map(static fn($row) => $row['name'], $catalog['departments']), $department)
            . '<div data-assignment-position' . ($mode === 'department' ? ' hidden' : '') . '>'
            . self::select('Должность', 'positionid', ['' => $mode === 'position' ? 'Выберите должность' : 'Все доступные должности']
                + array_map(static fn($row) => $row['name'], $positions), $position) . '</div>'
            . '<div data-assignment-person' . ($mode !== 'person' ? ' hidden' : '') . '>'
            . '<label class="uw-field" data-assignment-search hidden><span>Исполнитель</span><input placeholder="Начните вводить имя или фамилию" type="search" autocomplete="off"></label>'
            . self::select('Сотрудник', 'assigneeid', [0 => 'Выберите сотрудника']
                + array_map(static fn($row) => $row['name'], $people), $assignee) . '</div></div>'
            . '<div class="uw-actions"><button class="uw-btn" data-assignment-apply>Показать получателей</button></div></fieldset></form>';
        $summary = match (true) {
            $count > recipients::MAX_BATCH => get_string('taskassignmentlimit', 'local_ustar', recipients::MAX_BATCH),
            $mode === 'department' && $valid => 'Получатель — руководитель отдела',
            $mode === 'department' && $department !== '' => 'У отдела нет однозначного руководителя в ваших полномочиях.',
            $mode === 'department' => 'Выберите отдел.',
            $mode === 'position' && $valid => 'Получателей: ' . $count . '. Каждый получит отдельную задачу.',
            $mode === 'position' => 'Выберите должность.',
            $valid => 'Получатель',
            default => 'Выберите сотрудника. Отдел и должность можно использовать как фильтры.',
        };
        $out .= '<div class="uw-assignment-preview"><p data-assignment-summary role="status">' . s($summary) . '</p>'
            . '<details data-assignment-list' . ($valid && $count > 1 ? '' : ' hidden') . '><summary>Посмотреть список</summary><ul>';
        foreach (array_slice($ids, 0, recipients::MAX_BATCH) as $id) {
            $out .= '<li>' . s($catalog['people'][$id]['name']) . '</li>';
        }
        $out .= '</ul></details><p data-assignment-person-name>'
            . ($valid && $count === 1 ? s($catalog['people'][$ids[0]]['name']) : '') . '</p></div>';
        $topics = [];
        if ($mode === 'person' && $valid && !$report) {
            try {
                foreach (forced_retraining::topics_for_user(self::$actor, $assignee) as $topic) {
                    $topics[$topic['policyid']] = strip_tags($topic['label']);
                }
            } catch (\required_capability_exception $error) {
                // Task assignment and repeat-learning permissions are independent.
            }
        }
        $templates = [];
        foreach (service::templates(self::$actor) as $template) {
            $templates[$template->id] = $template->title . ' · v' . $template->revision;
        }
        $request = $s['input']['assignmentrequest'] ?? '';
        if (!preg_match('/\A[A-Za-z0-9]{32}\z/', $request)) {
            $request = random_string(32);
        }
        $projectid = $s['projectid'];
        if ($s['parentid']) {
            $projectid = service::detail((int)$s['parentid'], self::$actor)['projectid'];
        }
        $projectoptions = [0 => 'Без проекта'];
        foreach (projects::list(self::$actor, 'active', 0, 100) as $project) {
            $projectoptions[$project->id] = $project->title;
        }
        if ($projectid && !isset($projectoptions[$projectid])) {
            $projectoptions[$projectid] = projects::get($projectid, self::$actor)->title;
        }
        $names = array_map(static fn(array $person) => $person['name'], $catalog['people']);
        $preset = agenda::window('day', $s['newdue'], $policy['timezone'])[0]->format('Y-m-d');
        $duedate = $preset === $s['newdue'] ? $preset : calendar::date(time() + DAYSECS, $policy['timezone']);
        $options = '<div data-kind="task">' . self::checklist_editor($names) . '</div>';
        $options .= '<div class="uw-form-grid">'
            . self::people_picker('Соисполнители', 'coworkers', $names)
            . self::people_picker('Наблюдатели', 'observers', $names) . '</div>';
        $options .= '<div class="uw-form-grid">'
            . ($s['parentid'] ? self::hidden('taskproject', $projectid) : self::select('Проект', 'taskproject', $projectoptions, $projectid))
            . self::select('Цвет задачи', 'taskcolor', workplace_color::OPTIONS, 'neutral')
            . '<label class="uw-check"><input type="checkbox" name="important" value="1"'
            . (!empty($s['input']['important']) ? ' checked' : '') . '> 🔥 Важная задача</label></div>';
        $types = ['task' => 'Поручение', 'checklist' => 'Чек-лист', 'retraining' => 'Повторное обучение'];
        $managedassignment = $managed && ($mode !== 'person' || !$assignee
            || learning_tasks::can_assign(self::$actor, $assignee));
        $out .= '<div data-assignment-body' . ($valid ? '' : ' hidden') . '>' . self::form('create')
            . self::hidden('targetmode', $mode) . self::hidden('departmentid', $department)
            . self::hidden('positionid', $position) . self::hidden('assigneeid', $assignee) . self::hidden('parentid', $s['parentid'])
            . self::hidden('assignmentrequest', $request) . self::hidden('assignmenttoken', $valid ? recipients::token($ids) : '')
            . ($report || !$managed ? self::hidden('kind', 'task') : self::select('Тип задачи', 'kind', $types, $s['templateid'] ? 'checklist' : 'task'))
            . self::field('Название', 'title', '', 'text', 'required maxlength="255"')
            . ($report || !$managed ? '' : '<div data-kind="checklist">' . self::select('Шаблон', 'templateid',
                [0 => 'Выберите шаблон'] + $templates, $s['templateid']) . '</div>'
            . '<div data-kind="retraining">' . self::select('Пройденный материал и аттестация', 'policyid',
                [0 => 'Выберите тему'] + $topics, 0)
            . '<small data-assignment-topics-status>Доступны подтверждённые прохождения выбранного сотрудника.</small></div>')
            . self::textarea('Описание и критерий результата', 'description')
            . $options . '<div class="uw-form-grid">'
            . self::field('Дата исполнения', 'duedate', $duedate, 'date', 'required')
            . self::field('Время исполнения', 'dueclock',
                preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $s['dueclockpreset']) ? $s['dueclockpreset'] : '17:00',
                'time', 'required')
            . self::field('Часовой пояс', 'timezone', $policy['timezone'])
            . '</div>'
            . '<label class="uw-check"><input type="checkbox" name="requirephoto" value="1" '
            . (!empty($s['input']['requirephoto']) ? 'checked' : '') . '> Фотоотчёт обязателен</label>'
            . ($report || !$managed ? '' : '<details class="uw-repeat-options" data-repeat-section' . (!empty($s['input']['repeat']) ? ' open' : '')
            . '><summary>Повторение задачи</summary><label class="uw-check"><input type="checkbox" name="repeat" value="1" '
            . (!empty($s['input']['repeat']) ? 'checked' : '') . '> Создать повторяемую серию</label>'
            . self::field('Завершить серию', 'enddate', calendar::date(time() + 30 * DAYSECS, $policy['timezone']), 'date')
            . self::weekdays(is_array($s['input']['weekdays'] ?? null) ? array_map('intval', $s['input']['weekdays']) : $policy['weekdays'])
            . self::textarea('Исключённые даты серии · по одной на строке', 'excludedates', implode("\n", $policy['excludedates']))
            . '</details>')
            . self::field('Вложения к поручению', 'attachments[]', '', 'file', 'multiple')
            . '<p class="uw-muted">' . ($managedassignment ? 'Управленческое поручение проверяет действующий руководитель.'
                : 'Результат задачи коллеге проверяет постановщик. Задачу себе можно завершить сразу после отчёта.') . '</p>'
            . '<div class="uw-actions"><button type="submit" class="uw-btn uw-primary" data-assignment-send>'
            . ($mode === 'position' && $valid ? 'Назначить сотрудникам (' . $count . ')' : 'Назначить задачу')
            . '</button></div></form></div></section>';
        return $out;
    }
    private static function template_form(): string {
        global $DB;
        $id = (int)self::$state['templateid']; $row = $id ? $DB->get_record('local_ustar_task_templates',['id'=>$id,'ownerid'=>self::$actor],'*',MUST_EXIST) : null;
        $fields = [['key'=>'field_1','label'=>'Проверить готовность рабочего места','type'=>'check','required'=>true]];
        $photo = false;
        if ($row) { $v = $DB->get_record('local_ustar_task_tpl_versions',['id'=>$row->versionid],'*',MUST_EXIST);
            $fields = json_decode($v->definitionjson,true); $photo=!empty($v->requirephoto); }
        if (isset(self::$state['input'])) { $photo = !empty(self::$state['input']['requirephoto']); }
        if (isset(self::$state['input']['fieldlabel']) && is_array(self::$state['input']['fieldlabel'])) {
            $fields=[];
            foreach(array_slice(self::$state['input']['fieldlabel'],0,40) as $i=>$label){
                $fields[]=['key'=>self::$state['input']['fieldkey'][$i]??('field_'.$i),'label'=>$label,
                    'type'=>self::$state['input']['fieldtype'][$i]??'check','required'=>!empty(self::$state['input']['fieldrequired'][$i])];
            }
        }
        $out = '<section class="uw-panel uw-editor" id="uw-editor"><div class="uw-panel-head"><h2>Редактор чек-листа</h2>' . self::link('Закрыть',['form'=>'']) . '</div>'
            . self::form('template') . self::hidden('templateid',$id) . self::hidden('revision',$row?$row->revision:0)
            . self::field('Название шаблона','title',$row?$row->title:'','text','required maxlength="255"') . '<div data-builder>';
        foreach ($fields as $field) { $out .= self::builder_row($field); }
        $out .= '</div><button type="button" class="uw-btn" data-add-field>Добавить поле</button><template data-field-template>'
            . self::builder_row(['key'=>'','label'=>'','type'=>'check','required'=>true]) . '</template>'
            . '<label class="uw-check"><input type="checkbox" name="requirephoto" value="1" ' . ($photo?'checked':'') . '> Фотоотчёт обязателен</label>'
            . '<div class="uw-notice">Сохраняется новая версия. Старые назначения и отчёты сохраняют прежние поля.</div>'
            . self::buttons('Сохранить версию') . '</form></section>';
        return $out;
    }
    private static function builder_row(array $field): string {
        return '<div class="uw-builder-row">' . self::hidden('fieldkey[]',$field['key']) . self::field('Название поля','fieldlabel[]',$field['label'])
            . self::select('Тип','fieldtype[]',['check'=>'Отметка','text'=>'Текст','number'=>'Число','photo'=>'Фото'],$field['type'])
            . self::select('Обязательность','fieldrequired[]',[1=>'Обязательно',0=>'Необязательно'],$field['required']?1:0)
            . '<div class="uw-actions"><button type="button" class="uw-btn" data-move-up aria-label="Переместить поле выше">↑</button>
            <button type="button" class="uw-btn" data-remove-row aria-label="Удалить поле">×</button></div></div>';
    }
    private static function reassign_form(array $task): string {
        $s = self::$state;
        $department = $s['departmentid'] ?? '';
        $position = $s['positionid'] ?? '';
        $assignee = (int)($s['assigneeid'] ?? 0);
        $peers = !empty($task['meta']->peerassignment);
        $catalog = recipients::catalog(self::$actor, false, $peers);
        unset($catalog['people'][$task['assigneeid']]);
        $options = recipients::filter_options($catalog, $department, $position, $peers);
        // Only expose the fields used for this actor's dependent selectors.
        $choices = [
            'peers' => $peers,
            'positions' => array_map(static fn($row) => [$row['department'], $row['name']], $catalog['positions']),
            'people' => array_map(static fn($row) => [$row['department'], $row['position'], $row['name']], $catalog['people']),
        ];
        $out = '<section class="uw-panel" data-reassign="' . s(service::json($choices)) . '"><h3>Сменить исполнителя</h3>'
            . self::recipient_picker([
                'form' => 'reassign', 'taskid' => $task['id'], 'view' => $s['view'], 'scope' => $s['scope'],
            ], $options, $department, $position, $assignee);
        $hidden = isset($options['people'][$assignee]) ? '' : ' hidden';
        return $out . '<div data-reassign-confirm' . $hidden . '>' . self::form('reassign')
            . self::hidden('form', 'reassign') . self::hidden('taskid', $task['id'])
            . self::hidden('version', $task['version']) . self::hidden('departmentid', $department)
            . self::hidden('positionid', $position) . self::hidden('assigneeid', $assignee)
            . '<p>После назначения изменится доступ к задаче и обсуждению.</p>'
            . self::buttons('Переназначить') . '</form></div></section>';
    }
    private static function checklist_editor(array $people, bool $standalone = false): string {
        $input = self::$state['input'] ?? [];
        $labels = $input['inline_item'] ?? [];
        $depths = $input['inline_depth'] ?? [];
        $out = '<details class="uw-create-extra" data-inline-checklist' . ($labels ? ' open' : '')
            . '><summary>' . ($standalone ? 'Добавить чек-лист' : 'Чек-лист задачи') . '</summary>'
            . '<p>Назначенные участники увидят задачу, её обсуждение и вложения чек-листа.</p><div data-checklist-items>';
        foreach ($labels as $index => $label) {
            $out .= self::checklist_item($label, (int)($depths[$index] ?? 0), $index, $people, [
                'assignee' => (int)($input['inline_assignee'][$index] ?? 0),
                'observer' => (int)($input['inline_observer'][$index] ?? 0),
                'due' => (string)($input['inline_due'][$index] ?? ''),
            ]);
        }
        return $out . '</div><template>' . self::checklist_item('', 0, 0, $people) . '</template>'
            . '<button type="button" class="uw-btn" data-checklist-add>Добавить пункт</button>'
            . '<p class="uw-muted" role="status" data-checklist-status></p>'
            . ($standalone ? self::buttons('Сохранить чек-лист') : '') . '</details>';
    }

    private static function checklist_item(string $label, int $depth, int $index, array $people, array $settings = []): string {
        return '<div class="uw-checklist-item" data-checklist-item data-depth="' . $depth . '">'
            . self::hidden('inline_depth[]', $depth) . '<span data-checklist-number aria-hidden="true"></span>'
            . '<label><span class="visually-hidden">Текст пункта</span><input name="inline_item[]" value="' . s($label)
            . '" maxlength="200" required></label>'
            . '<button type="button" class="uw-btn" data-checklist-child>Подпункт</button>'
            . '<button type="button" class="uw-btn" data-checklist-remove aria-label="Удалить пункт">×</button>'
            . '<details class="uw-checklist-settings"' . (array_filter($settings) ? ' open' : '')
            . '><summary>Участники, срок и файлы</summary><div class="uw-form-grid">'
            . self::select('Исполнитель пункта', 'inline_assignee[]', [0 => 'Исполнители задачи'] + $people, $settings['assignee'] ?? 0)
            . self::select('Наблюдатель пункта', 'inline_observer[]', [0 => 'Без наблюдателя'] + $people, $settings['observer'] ?? 0)
            . self::field('Срок пункта', 'inline_due[]', $settings['due'] ?? '', 'datetime-local')
            . self::field('Вложения пункта', 'inline_files_' . $index . '[]', '', 'file', 'multiple data-checklist-files')
            . self::hidden('inline_file_count[]', 0) . '</div></details></div>';
    }

    private static function task_checklist(array $task, array $names): string {
        if ($task['kind'] !== 'task' || !$task['meta']) {
            return '';
        }
        $active = !view_as::active() && !$task['archived'] && in_array($task['status'], ['assigned', 'in_progress'], true);
        $canedit = $active && $task['canedit'];
        $fields = $task['fields'];
        if (!$fields) {
            if (!$canedit) {
                return '';
            }
            $people = service::names(learning_tasks::assignment_recipients(self::$actor));
            return '<section id="uw-task-checklist">' . self::form('checklist_add') . self::hidden('taskid', $task['id'])
                . self::hidden('version', $task['version']) . self::checklist_editor($people, true) . '</form></section>';
        }
        $open = $canedit ? self::$state['checkitem'] : '';
        $done = count(array_filter($task['checkanswers']));
        $out = '<section id="uw-task-checklist" class="uw-task-checklist"><div class="uw-panel-head">'
            . '<h3>Чек-лист задачи</h3><span data-checklist-progress>' . $done . ' из ' . count($fields) . ' выполнено</span></div>';
        foreach ($fields as $field) {
            $key = $field['key'];
            $checked = !empty($task['checkanswers'][$key]);
            $files = $task['checkfiles'][$key] ?? [];
            $assignee = (int)($field['assigneeid'] ?? 0);
            $observer = (int)($field['observerid'] ?? 0);
            $due = (int)($field['dueat'] ?? 0);
            $out .= '<article id="uw-item-' . s($key) . '" class="uw-task-checklist-entry'
                . (empty($field['depth']) ? '' : ' uw-checklist-child') . '"><div class="uw-panel-head"><strong>'
                . s(trim(($field['number'] ?? '') . ' ' . $field['label'])) . '</strong>'
                . '<span class="uw-badge uw-success" data-checklist-complete' . ($checked ? '' : ' hidden') . '>Выполнено</span>'
                . '</div><div class="uw-checklist-meta">';
            if ($assignee) {
                $out .= '<span>Исполнитель: ' . s($names[$assignee] ?? '—') . '</span>';
            }
            if ($observer) {
                $out .= '<span>Наблюдатель: ' . s($names[$observer] ?? '—') . '</span>';
            }
            if ($due) {
                $late = !$checked && !$task['archived'] && in_array($task['status'], ['assigned', 'in_progress'], true) && $due < time();
                $out .= '<span class="uw-badge' . ($late ? ' uw-danger' : '') . '" data-checklist-deadline><span>'
                    . ($late ? 'Просрочен срок: ' : 'Срок: ') . '</span>'
                    . s(userdate($due, '%d.%m.%Y %H:%M', $task['timezone'], false, false)) . '</span>';
            }
            $out .= '</div>' . self::checklist_files($files);
            if ($active && $assignee === self::$actor) {
                $out .= self::form('checklist_progress') . self::hidden('taskid', $task['id']) . self::hidden('version', $task['version'])
                    . self::hidden('itemkey', $key) . self::hidden('checked', (int)!$checked)
                    . self::buttons($checked ? 'Снять отметку' : 'Отметить выполненным')
                    . '<p role="status" data-checklist-progress-status hidden></p></form>';
            }
            if ($canedit && $open === $key) {
                $eligible = empty($task['meta']->peerassignment) ? learning_tasks::assignment_recipients(self::$actor)
                    : recipients::peers(self::$actor);
                $options = service::names($eligible)
                    + array_intersect_key($names, array_fill_keys([$assignee, $observer], true));
                $out .= '<p>Назначенные участники увидят задачу, её обсуждение и вложения чек-листа.</p>'
                    . self::form('checklist_item') . self::hidden('taskid', $task['id']) . self::hidden('version', $task['version'])
                    . self::hidden('itemkey', $key) . '<div class="uw-form-grid">'
                    . self::select('Исполнитель пункта', 'itemassignee', [0 => 'Исполнители задачи'] + $options, $assignee)
                    . self::select('Наблюдатель пункта', 'itemobserver', [0 => 'Без наблюдателя'] + $options, $observer)
                    . self::field('Срок пункта', 'itemdue',
                        $due ? (new \DateTimeImmutable('@' . $due))->setTimezone(calendar::timezone($task['timezone']))
                            ->format('Y-m-d\TH:i') : '', 'datetime-local')
                    . self::field('Добавить вложения', 'itemattachments[]', '', 'file', 'multiple') . '</div>';
                foreach ($files as $id => $file) {
                    $out .= '<label class="uw-check"><input type="checkbox" name="itemremove[]" value="' . (int)$id
                        . '"> Удалить ' . s($file['name']) . '</label>';
                }
                $out .= self::buttons('Сохранить пункт') . '</form>';
            } else if ($canedit) {
                $url = self::url(['taskid' => $task['id'], 'checkitem' => $key]);
                $url->set_anchor('uw-item-' . $key);
                $out .= '<a class="uw-btn" href="' . $url->out() . '">Настроить пункт</a>';
            }
            $out .= '</article>';
        }
        return $out . '</section>';
    }

    private static function checklist_files(array $files): string {
        if (!$files) {
            return '';
        }
        $out = '<div class="uw-photos uw-checklist-files">';
        foreach ($files as $file) {
            $out .= '<a class="uw-file" href="' . s($file['url']) . '">';
            if ($file['image']) {
                $out .= '<img loading="lazy" src="' . s($file['url']) . '" alt=""><br>';
            }
            $out .= s($file['name']) . '</a>';
        }
        return $out . '</div>';
    }

    private static function detail(int $id): string {
        global $CFG, $PAGE;
        $t = service::detail($id,self::$actor); $out='<section class="uw-panel uw-detail" id="uw-detail"'
            . workplace_color::attributes($t['labelcolor']) . '><div class="uw-panel-head"><div><small>Задача #'.$id.'</small><h2>'.self::priority($t).s($t['title']).'</h2></div>'
            . self::link('Закрыть',['taskid'=>0]).'</div><div class="uw-detail-body"><div class="uw-panel-head">'.self::badge($t).'<span>'.s(self::due($t)).'</span></div>'
            . '<p>'.nl2br(s($t['description'])).'</p><div class="uw-form-grid"><div><small>Исполнитель</small><p>'.s($t['assignee']).'</p></div><div><small>Проверяющий</small><p>'.s($t['reviewer']).'</p></div></div>';
        $roles = ['coworker' => 'Соисполнители', 'observer' => 'Наблюдатели'];
        $names = service::names([...array_keys($t['people']), ...inline_checklist::users($t['fields'])]);
        foreach ($roles as $role => $label) {
            $ids = array_keys($t['people'], $role);
            if ($ids) {
                $out .= '<p><strong>' . $label . '</strong> · ' . s(implode(', ', array_intersect_key($names, array_flip($ids)))) . '</p>';
            }
        }
        if ($t['projectid']) {
            try {
                $project = projects::get($t['projectid'], self::$actor);
                $out .= self::link($project->title, ['view' => 'projects', 'projectid' => $project->id]);
            } catch (\required_capability_exception $error) {
                // An individual task grant can outlive project membership.
            }
        }
        if ($t['archived']) {
            $out .= '<p class="uw-notice">Задача в архиве. История и результаты доступны.</p>';
        }
        if ($t['canarchive'] && !view_as::active()) {
            $out .= '<details><summary>' . ($t['archived'] ? 'Восстановить задачу' : 'Удалить задачу') . '</summary>'
                . self::form($t['archived'] ? 'restore' : 'archive') . self::hidden('taskid', $id)
                . self::hidden('version', $t['version'])
                . ($t['archived'] ? self::buttons('Восстановить') : '<p>Задачу можно будет восстановить из архива.</p>' . self::buttons('Перенести в архив'))
                . '</form></details>';
        }
        if ($t['canedit'] && $t['meta'] && !view_as::active()) {
            $out .= '<details><summary>Изменить цвет задачи</summary>'
                . self::form('task_color') . self::hidden('taskid', $id) . self::hidden('version', $t['version'])
                . self::select('Цвет задачи', 'taskcolor', workplace_color::OPTIONS, $t['labelcolor'])
                . self::buttons('Сохранить цвет') . '</form></details>';
        }
        if ($t['canedit'] && $t['meta'] && !$t['parentid'] && !$t['seriesid'] && !view_as::active()) {
            $choices = [0 => 'Без проекта'];
            foreach (projects::list(self::$actor, 'active', 0, 100) as $active) {
                $choices[$active->id] = $active->title;
            }
            if ($t['projectid'] || count($choices) > 1) {
                if ($t['projectid'] && !isset($choices[$t['projectid']])) {
                    $choices[$t['projectid']] = 'Текущий проект';
                }
                $out .= '<details><summary>Изменить проект</summary>'
                    . self::form('task_project') . self::hidden('taskid', $id) . self::hidden('version', $t['version'])
                    . self::select('Проект', 'taskproject', $choices, $t['projectid']) . self::buttons('Сохранить') . '</form></details>';
            }
        }
        $discussion = !empty($CFG->messaging) && !view_as::active() && discussion::readable(self::$actor, $id);
        if ($discussion) {
            $out .= '<a class="uw-btn" href="#uw-discussion">Обсуждение</a>';
        }
        if ($t['parentid']) { $out .= self::link('Родительская задача #'.$t['parentid'],['taskid'=>$t['parentid']]); }
        $out .= self::task_checklist($t, $names);
        if ($t['reviewdueat'] && $t['status']==='in_review') { $out.='<div class="uw-notice">Срок проверки: '.s(userdate($t['reviewdueat'],'%d.%m.%Y %H:%M',$t['timezone'])).'</div>'; }
        if ($t['canexecute'] && $t['status']==='assigned') {
            $out.=self::form('transition').self::hidden('taskid',$id).self::hidden('version',$t['version'])
                .self::hidden('taskaction','start').self::buttons('Взять в работу').'</form>';
        }
        if ($t['kind']==='retraining') {
            $out.='<div class="uw-notice">Для завершения требуется новая попытка материала и подтверждённая аттестация. Исходное прохождение сохраняется.</div>';
            if ($t['assigneeid']===self::$actor && !in_array($t['status'],['completed','cancelled'],true)) {
                $out.='<a class="uw-btn uw-primary" href="'.(new \moodle_url('/local/ustar/forced_retraining.php'))->out().'">Открыть повторный курс</a>';
            }
        } else if ($t['canexecute'] && in_array($t['status'],['assigned','in_progress'],true)) {
            if ($t['meta']) {
                $latest=$t['reports'][0]??null; $answers=$latest?json_decode($latest->answersjson,true):[];
                $out.=self::form('report').self::hidden('taskid',$id).self::hidden('version',$t['version']);
                foreach($t['fields'] as $f) {
                    if (!empty($f['assigneeid'])) { continue; }
                    $name='answer_'.$f['key']; $value=isset(self::$state['input'])?(self::$state['input'][$name]??''):($answers[$f['key']]??''); $label=(isset($f['number']) ? $f['number'] . ' ' : '') . $f['label'].($f['required']?' · обязательно':'');
                    if($f['type']==='check'){$out.='<label class="uw-check'.(!empty($f['depth'])?' uw-checklist-child':'').'"><input type="checkbox" name="'.s($name).'" value="1" '.($value?'checked':'').'> '.s($label).'</label>';}
                    else if($f['type']==='text'){$out.=self::textarea($label,$name,(string)$value);}
                    else if($f['type']==='number'){$out.=self::field($label,$name,$value,'number','step="any"');}
                    else{$out.='<p class="uw-footnote">'.s($label).' · приложите фото в отчёт</p>';}
                }
                $out.=self::textarea('Отчёт о выполнении','comment',$latest?$latest->commenttext:'')
                    .self::field('Фотографии результата · до 5 JPG / PNG / WebP, до 8 МБ каждое','attachments[]','','file','multiple accept="image/jpeg,image/png,image/webp"')
                    .'<div data-photo-preview class="uw-photos"></div><div class="uw-actions"><button name="final" value="0" class="uw-btn">Сохранить черновик</button>
                    <button name="final" value="1" class="uw-btn uw-primary">Отправить на проверку</button></div></form>';
            } else {
                $out.=self::form('transition').self::hidden('taskid',$id).self::hidden('version',$t['version']).self::hidden('taskaction','submit')
                    .self::textarea('Результат','comment').self::buttons('Завершить / отправить на проверку').'</form>';
            }
        }
        if ($t['canreview'] && $t['status']==='in_review') {
            $out.=self::form('transition').self::hidden('taskid',$id).self::hidden('version',$t['version'])
                .self::textarea('Комментарий · обязателен при возврате','comment')
                .'<div class="uw-actions"><button name="taskaction" value="return" class="uw-btn">Вернуть на доработку</button>
                <button name="taskaction" value="approve" class="uw-btn uw-primary">Принять результат</button></div></form>';
        }
        if ($t['canedit'] && !in_array($t['status'],['completed','cancelled'],true)) {
            if (in_array($t['status'],['assigned','in_progress'],true)) {
                $out.=self::form('revise').self::hidden('taskid',$id).self::hidden('version',$t['version'])
                    .'<h3>Изменить срок</h3><div class="uw-form-grid">'.self::field('Дата','duedate',calendar::date($t['dueat']?:time(),$t['timezone']),'date')
                    .self::field('Время','dueclock',userdate($t['dueat']?:time(),'%H:%M',$t['timezone']),'time').'</div>'.self::buttons('Сохранить срок').'</form>';
            }
            if ($t['canreassign']) {
                $out .= self::$state['form'] === 'reassign' ? self::reassign_form($t)
                    : self::link('Сменить исполнителя', ['taskid' => $id, 'form' => 'reassign']);
            }
            $out.='<details><summary>Отменить назначение</summary>'.self::form('transition').self::hidden('taskid',$id).self::hidden('version',$t['version'])
                .self::hidden('taskaction','cancel').self::textarea('Причина отмены','comment').self::buttons('Отменить задачу').'</form></details>';
        }
        if(!$t['archived'] && service::can_create(self::$actor)&&in_array($t['status'],['assigned','in_progress'],true)&&($t['assigneeid']===self::$actor||$t['canedit'])) {
            $out.=self::link('Создать связанное поручение',['form'=>'create','taskid'=>0,'parentid'=>$id,'projectid'=>$t['projectid']]);
        }
        $out.='<h3 class="uw-section-title">Отчёты и вложения</h3>';
        foreach($t['reports'] as $report) {
            $out.='<details class="uw-report"><summary>'.($report->status==='draft'?'Черновик':'Отправленный отчёт').' · версия '.$report->taskversion.' · '.s(userdate($report->timecreated,'%d.%m %H:%M',$t['timezone'])).'</summary><p>'.nl2br(s($report->commenttext)).'</p>';
            $answers=json_decode($report->answersjson,true);
            foreach($t['fields'] as $field) {$value=$answers[$field['key']]??'';if(in_array($field['type'],['check','photo'],true)){$value=$value?'Да':'Нет';}$out.='<p>'.s((isset($field['number']) ? $field['number'] . ' ' : '') . $field['label']).': '.s((string)$value).'</p>';}
            $out.='</details>';
        }
        $out.='<div class="uw-photos">';
        foreach($t['files'] as $file) {
            $out.='<a class="uw-file" href="'.s($file['url']).'">';
            if($file['image']){$out.='<img loading="lazy" src="'.s($file['url']).'" alt="'.s($file['name']).'"><br>';}
            $out.=s($file['label'].' · '.$file['name'].($file['version']?' · v'.$file['version']:'')).'</a>';
        }
        $out.='</div><h3 class="uw-section-title">История</h3><div class="uw-history">';
        $labels=['task_assigned'=>'Назначена','task_started'=>'Начата','task_sent_for_review'=>'Отчёт отправлен','task_completed'=>'Выполнена',
            'task_approved'=>'Результат принят','task_returned'=>'Возвращена на доработку','task_cancelled'=>'Отменена','task_revised'=>'Срок / исполнитель изменён',
            'task_project_changed'=>'Изменён проект','task_archived'=>'Перенесена в архив','task_restored'=>'Восстановлена из архива','report_draft_saved'=>'Черновик отчёта сохранён','task_reminder'=>'Напоминание исполнителю','task_escalated'=>'Эскалация','task_learning_result'=>'Получен учебный результат',
            'checklist_added'=>'Добавлен чек-лист','checklist_item_updated'=>'Изменены настройки пункта','checklist_item_progress'=>'Обновлено выполнение пункта'];
        foreach ($t['events'] as $event) {
            if ($event['event'] === 'task_assignment_receipt') { continue; }
            $out.='<p><span>'.s(userdate($event['time'],'%d.%m %H:%M',$t['timezone'])).'</span> · '.s($labels[$event['event']]??$event['event']).($event['comment']?' · '.s($event['comment']):'').'</p>';
        }
        $out .= '</div>';
        if ($discussion) {
            $chat = discussion::thread(self::$actor, $id, 0, null, false);
            $chat += chat_view::composer(discussion::url($id));
            if (meetings::can_book(self::$actor)) {
                $chat['meetingurl'] = (new \moodle_url('/local/ustar/tasks.php',
                    ['view' => 'meetings', 'meetingsection' => 'edit', 'taskref' => $id]))->out(false);
            }
            $out .= $PAGE->get_renderer('local_ustar')->render_from_template('local_ustar/task_discussion', $chat);
        }
        return $out . '</div></section>';
    }
}
