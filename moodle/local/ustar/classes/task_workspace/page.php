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
        $tabs = ['overview' => 'Все задачи', 'kanban' => 'Доска', 'projects' => 'Проекты', 'calendar' => 'Календарь'];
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
            $params = ['view' => $key, 'scope' => $key === 'overview' ? 'accessible' : $state['scope']];
            if (isset($state['smartquery']) && in_array($key,['overview','kanban','plan'],true)) {
                $params['sf'] = task_filter_query::encode($state['smartquery']);
                $params['filter'] = $state['filter'];
            }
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
        if (in_array($state['view'], ['kanban', 'calendar', 'control', 'analytics', 'archive'], true)
                && !$state['projectid'] && !($state['view']==='kanban' && isset($state['smartquery']))) {
            $out .= '<div class="uw-scope">';
            $scopes = ($state['view'] === 'overview' ? ['accessible'=>'Все роли'] : []) + ['mine' => 'Мои задачи'] + ($manage ? ['team' => 'Команда'] : []) + ['outgoing' => 'Поставленные мной'];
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
                default: $out .= self::overview_shell();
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
        if (in_array($changes['view'] ?? $s['view'],['overview','kanban','plan'],true)
                && !($changes['projectid'] ?? $s['projectid']) && isset($s['smartquery'])) {
            $params['sf'] = task_filter_query::encode($s['smartquery']);
        }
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
    private static function textarea(string $label, string $name, string $value = '', bool $required = false, bool $restoreinput = true): string {
        if ($restoreinput && isset(self::$state['input'][$name]) && is_string(self::$state['input'][$name])) { $value = self::$state['input'][$name]; }
        return '<label class="uw-field"><span>' . s($label) . '</span><textarea name="' . s($name) . '" rows="3"' . ($required ? ' required' : '') . '>' . s($value) . '</textarea></label>';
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

    public static function color_mark(?string $value): string {
        $key = workplace_color::get($value);
        $label = s(workplace_color::OPTIONS[$key]);
        return '<span class="hq-dot" role="img" aria-label="' . $label . '" title="' . $label . '"'
            . workplace_color::attributes($key) . '></span>';
    }

    private static function modes(bool $projects = false): string {
        $modes = ['list' => 'Таблица', 'cards' => 'Карточки', 'colors' => 'По цветам'];
        if (!$projects) {
            $modes['blocks'] = 'По статусам';
        }
        $layout = self::$state['layout'];
        $active = isset($modes[$layout]) ? $layout : 'list';
        $out = '<nav class="hq-modes" aria-label="Вид сводки">';
        foreach ($modes as $key => $title) {
            $out .= \html_writer::link(self::url(['layout' => $key, 'pageno' => 0]), $title,
                $key === $active ? ['aria-current' => 'true'] : []);
        }
        return $out . '</nav>';
    }

    private static function cards(array $cards, bool $group): string {
        $out = '';
        foreach ($cards as $key => $items) {
            if ($group) {
                $out .= '<h3 class="hq-group">' . self::color_mark($key) . s(workplace_color::OPTIONS[$key])
                    . ' <span class="uw-badge" title="На этой странице">' . count($items) . '</span></h3>';
            }
            $out .= '<div class="hq-grid">' . implode('', $items) . '</div>';
        }
        return $out;
    }

    private static function task_entries(array $rows, string $layout): string {
        if (!$rows['items']) {
            return '<p class="uw-empty">Нет задач по выбранному фильтру.</p>';
        }
        if ($layout !== 'blocks') {
            global $DB;
            $projects = array_filter(array_unique(array_column($rows['items'],'projectid')));
            $names = [];
            if ($projects) {
                [$in,$args] = $DB->get_in_or_equal($projects);
                $names = $DB->get_records_sql_menu("SELECT p.id,p.title FROM {local_ustar_projects} p
                    WHERE p.id $in AND (p.ownerid=? OR EXISTS (SELECT 1 FROM {local_ustar_project_members} pm
                    WHERE pm.projectid=p.id AND pm.userid=?))", [...$args,self::$actor,self::$actor]);
            }
            if ($layout !== 'list') {
                $cards = [];
                foreach ($rows['items'] as $t) {
                    $key = workplace_color::get($t['labelcolor'] ?? null);
                    $cards[$layout === 'colors' ? $key : 'all'][] = '<article class="hq-card"'
                        . workplace_color::attributes($key) . '><header>' . self::color_mark($key)
                        . ($t['parentid'] ? '↳ ' : '') . self::priority($t)
                        . \html_writer::link(new \moodle_url(self::url(['taskid' => $t['id']]), [], 'uw-detail'),
                            s('#' . $t['id'] . ' · ' . $t['title']), ['class' => 'hw-name']) . '</header>'
                        . '<div class="hq-meta">' . self::badge($t) . '<span>' . s(self::due($t)) . '</span></div>'
                        . (empty($t['description']) ? '' : '<p>' . s(\core_text::substr($t['description'], 0, 150)) . '</p>')
                        . '<div>Постановщик · ' . s($t['assigner']) . '</div><div>Исполнитель · ' . s($t['assignee'])
                        . '</div><div>Проект · ' . s($names[$t['projectid']] ?? '—') . '</div>'
                        . '<small>Изменено ' . s(userdate($t['changed'], '%d.%m %H:%M', $t['timezone'])) . '</small></article>';
                }
                return self::cards($cards, $layout === 'colors');
            }
            $html = '<div class="hw-scroll"><table class="hw-list"><thead><tr><th>Название</th><th>Изменено</th><th>Срок</th>'
                . '<th>Постановщик</th><th>Исполнитель</th><th>Проект</th><th>Статус</th></tr></thead><tbody>';
            foreach ($rows['items'] as $t) {
                $html .= '<tr class="hw-'.s($t['status']).'"><td>'.self::color_mark($t['labelcolor'] ?? null).($t['parentid'] ? '↳ ' : '').self::priority($t)
                    . \html_writer::link(new \moodle_url(self::url(['taskid'=>$t['id']]),[],'uw-detail'),s('#'.$t['id'].' · '.$t['title']),['class'=>'hw-name'])
                    . '</td><td>'.s(userdate($t['changed'],'%d.%m %H:%M',$t['timezone'])).'</td>'
                    . '<td class="'.($t['late']?'uw-danger':'').'">'.s(self::due($t)).'</td><td>'.s($t['assigner'])
                    . '</td><td>'.s($t['assignee']).'</td><td>'.s($names[$t['projectid']]??'—').'</td><td>'.self::badge($t).'</td></tr>';
            }
            return $html.'</tbody></table></div>';
        }
        $groups = array_fill_keys(array_keys(self::$status), []);
        foreach ($rows['items'] as $task) {
            $groups[$task['status']][] = $task;
        }
        $out = '';
        foreach ($groups as $status => $tasks) {
            if ($tasks) {
                $out .= '<h3 class="uw-group-title">' . s(self::$status[$status]) . '</h3>'
                    . implode('', array_map(self::row(...), $tasks));
            }
        }
        return $out;
    }

    private static function overview_shell(): string {
        return '<section data-smart-overview><p data-smart-status role="status" hidden></p>'
            . self::overview() . '</section>';
    }

    /** Read-only fragment; tasks.php authenticated and validated current scope before calling. */
    public static function overview_fragment(int $actor, array $state): array {
        self::$actor = $actor;
        self::$state = $state;
        service::scope_sql($actor,$state['scope']);
        return ['ok'=>true,'html'=>self::overview_shell(),
            'url'=>self::url(['taskid'=>null,'form'=>null])->out(false)];
    }

    private static function overview(bool $archive = false): string {
        $s = self::$state;
        if (!$archive && !empty($s['smartqueryerror'])) {
            return '<p class="uw-notice" role="alert">' . s($s['smartqueryerror']) . '</p>'
                . self::link('Сбросить фильтр', ['sf'=>null,'q'=>'','filter'=>'all','labelcolor'=>null,'colorsort'=>null,'pageno'=>0,'boardstatus'=>null,'period'=>'all','focusdate'=>null]);
        }
        $smartquery = !$archive ? ($s['smartquery'] ?? null) : null;
        $period = isset(agenda::PERIODS[$s['period']]) ? $s['period'] : 'week';
        $layouts = ['blocks' => 'Группы по статусам', 'cards' => 'Карточки', 'list' => 'Таблица', 'colors' => 'По цветам'];
        $layout = isset($layouts[$s['layout']]) ? $s['layout'] : 'list';
        if ($layout === 'colors' && $smartquery !== null) { $smartquery['sort'] = 'color'; }
        [$start, $end, $step, $today] = agenda::window($period, $s['focusdate'], service::policy_for(self::$actor)['timezone']);
        $from = $start->getTimestamp();
        $to = $end->getTimestamp();
        $alllate = $s['filter'] === 'late';
        $unbounded = $archive || $alllate || $s['period'] === 'all';
        $rows = service::rows(self::$actor, $s['scope'], $s['filter'], $s['page'], $unbounded ? 0 : $from, $unbounded ? 0 : $to, $s['q'],
            '', '', 50, 0, $archive, false, $s['labelcolor'], colorsort: ($layout === 'colors' || (bool)$s['colorsort']), smartquery: $smartquery);
        if ($smartquery !== null) {
            $out = '<div class="uw-smart-controls">' . self::smart_toolbar($s, $smartquery, $rows['total'], $layouts, $today)
                . self::preset_toolbar($s, $smartquery) . '</div>';
        } else {
            $out = '<details class="hw-filter"><summary>Фильтр и поиск · ' . $rows['total'] . '</summary><section class="uw-panel uw-commandbar"><form method="get" class="uw-tools">'
                . self::hidden('view', $s['view']) . self::hidden('scope', $s['scope']);
            if (!$archive) {
                $out .= self::select('Период', 'period', ['all'=>'Все даты'] + agenda::PERIODS, $s['period'])
                    . self::field('Дата', 'focusdate', $s['focusdate'] ?: $today->format('Y-m-d'), 'date');
            }
            $out .= self::select('Вид задач', 'layout', $layouts, $layout)
                . self::select('Статус', 'filter', ['all' => 'Все', 'active' => 'В работе', 'review' => 'На проверке',
                    'late' => 'Все просроченные', 'done' => 'Завершённые'], $s['filter'])
                . self::select('Цвет', 'labelcolor', ['' => 'Все цвета'] + workplace_color::OPTIONS, $s['labelcolor'])
                . ($layout === 'colors' ? self::hidden('colorsort', (int)$s['colorsort']) : self::select('Порядок', 'colorsort', ['По активности', 'По цвету'], $s['colorsort']))
                . self::field('Найти задачу', 'q', $s['q'], 'search')
                . '<button class="uw-btn">Показать</button></form></section></details>';
        }
        if (!$unbounded && $smartquery === null) {
            $summary = service::summary(self::$actor, $s['scope'], $from, $to);
            $summary['late'] = service::summary(self::$actor, $s['scope'])['late'];
            $out .= self::stats($summary);
        }
        $entries = $rows['items'] || $unbounded ? self::task_entries($rows, $layout)
            : '<div class="uw-empty"><p>За выбранный период задач по этим условиям нет.</p>'
                . self::link('Задачи за все даты', ['view' => $smartquery === null ? 'kanban' : 'overview', 'period'=>'all', 'pageno' => 0, 'boardstatus' => null]) . '</div>';
        if ($smartquery === null) { $out .= self::modes(); }
        if (!$archive && $smartquery === null) {
            $out .= '<nav class="hw-chips" aria-label="Быстрые фильтры">';
            foreach (['all'=>'Все','active'=>'В работе','late'=>'Просрочено','review'=>'На проверке','done'=>'Завершены'] as $key=>$name) {
                $out .= \html_writer::link(self::url(['filter'=>$key,'pageno'=>0]),$name,
                    $s['filter']===$key ? ['aria-current'=>'true'] : []);
            }
            $out .= '</nav>';
        }
        $out .= '<div class="uw-overview-grid' . (($unbounded || $layout === 'list') ? ' uw-overview-single' : '') . '">'
            . '<section class="uw-panel"><div class="uw-panel-head"><h2>' . ($archive ? 'Архив задач' : 'Задачи')
            . '</h2><span class="uw-badge">' . $rows['total'] . '</span></div>'
            . $entries . '</section>';
        if (!$unbounded && $layout !== 'list') {
            $events = agenda::events(self::$actor, $start, $end);
            $days = service::due_days(self::$actor, $s['scope'], $s['filter'], $s['q'], $start, $end, $smartquery, $s['labelcolor']);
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

    private static function preset_toolbar(array $s, array $query): string {
        if (view_as::active() || \core\session\manager::is_loggedinas()) { return ''; }
        $presets = task_filter_presets::owned(self::$actor,$query['_timezone']);
        $out = '<details class="uw-smart-presets"><summary class="uw-btn">Сохранённые фильтры · '.count($presets).'</summary>'
            .'<div class="uw-preset-panel"><p class="uw-muted">Применяются в текущей области доступа. Сохраняются только применённые условия, без прав и результатов.</p>';
        foreach ($presets as $preset) {
            $out .= '<div class="uw-preset-row">'
                .\html_writer::link(self::url(['sf'=>null,'sf_preset'=>$preset['id'],'pageno'=>0,'boardstatus'=>null]),s($preset['name']),['class'=>'uw-btn'])
                .'<form method="post" data-smart-preset action="'.self::url()->out().'">'
                .self::hidden('sesskey',sesskey()).self::hidden('presetid',$preset['id']).self::hidden('presetrevision',$preset['revision'])
                .self::hidden('preset_query',task_filter_query::encode($query)).self::hidden('presetquick',$s['filter'])
                .'<label><span class="accesshide">Название фильтра</span><input name="presetname" maxlength="60" required value="'.s($preset['name']).'"></label>'
                .'<button type="submit" class="uw-btn" name="action" value="sf_rename">Переименовать</button>'
                .'<button type="submit" class="uw-btn" name="action" value="sf_save">Заменить текущими условиями</button>'
                .'<button type="submit" class="uw-btn" name="action" value="sf_delete" formnovalidate>Удалить фильтр</button>'
                .'<button type="reset" class="uw-btn">Отмена ввода</button></form></div>';
        }
        if (count($presets)<task_filter_presets::MAX) {
            $out .= '<form method="post" data-smart-preset action="'.self::url()->out().'">'
                .self::hidden('sesskey',sesskey()).self::hidden('presetid','').self::hidden('presetrevision',0)
                .self::hidden('preset_query',task_filter_query::encode($query)).self::hidden('presetquick',$s['filter'])
                .'<label><span class="accesshide">Название нового фильтра</span><input name="presetname" required maxlength="60" placeholder="Название нового фильтра"></label>'
                .'<button type="submit" class="uw-btn uw-primary" name="action" value="sf_save">Сохранить применённый фильтр</button>'
                .'<button type="reset" class="uw-btn">Отмена ввода</button></form>';
        }
        return $out.'</div></details>';
    }

    private static function smart_multi(string $label, string $key, array $choices, array $selected): string {
        foreach ($selected as $id) {
            if (!array_key_exists($id, $choices)) { $choices[$id] = 'ID '.(string)$id; }
        }
        $out = '<label class="uw-field"><span>'.s($label).'</span><select multiple size="4" name="sf_'.s($key).'[]">';
        foreach ($choices as $value=>$name) {
            $out .= '<option value="'.s((string)$value).'"'.(in_array($value,$selected,true)?' selected':'').'>'.s($name).'</option>';
        }
        $out .= '</select></label>';
        if (preg_match('/^(assigner|assignee|coworker|observer)_(in|out)$/D',$key)) {
            return '<div class="uw-smart-picker"><label class="uw-smart-local"><span class="accesshide">Поиск: '.s($label).'</span>'
                .'<input type="search" data-smart-option-search placeholder="Найти в списке"></label>'.$out
                .'<div data-smart-selected aria-live="polite"></div></div>';
        }
        return $out;
    }

    private static function smart_toolbar(array $s, array $q, int $total, array $layouts, \DateTimeImmutable $today): string {
        $people = service::filter_people(self::$actor, $s['scope'], personalplan:$s['view']==='plan');
        $roles = ['all'=>'Все роли','assignee'=>'Исполняю','coworker'=>'Соисполнитель','assigner'=>'Поставил','observer'=>'Наблюдаю'];
        $scopes = ($s['view']==='overview'?['accessible'=>'Все доступные']:[]) + ['mine'=>'Мои задачи']
            + (service::can_manage(self::$actor)?['team'=>'Команда']:[]) + ['outgoing'=>'Поставленные мной'];
        $flags = ['important'=>'Важность','reviewrequired'=>'Требуется проверка','photo'=>'Требуется фото',
            'parent'=>'Есть родитель','series'=>'Есть серия','nodue'=>'Без срока'];
        $count = 0;
        foreach (task_filter_query::fields() as $key) {
            if ($key==='q' || $key==='sort' || $key==='role') { continue; }
            if ($q[$key]!==[] && $q[$key]!=='') { $count++; }
        }
        $out = '<form method="get" action="'.(new \moodle_url('/local/ustar/tasks.php'))->out().'" class="uw-smart-filter">'
            .self::hidden('view',$s['view']).self::hidden('sf_apply','1')
            .'<div class="uw-smartbar">'.self::select('Роль','sf_role',$roles,$q['role'])
            .'<label class="uw-smart-search"><span class="accesshide">Фильтр и поиск</span><input type="search" name="q" maxlength="200" value="'.s($q['q']).'" placeholder="Фильтр + поиск задач"></label>'
            .'<details class="uw-smart-pop"><summary class="uw-btn">Фильтры'.($count?' · '.$count:'').'</summary><div class="uw-smart-panel">'
            .'<p class="uw-muted">Условия объединяются «И», выбранные значения поля – «ИЛИ». Для нескольких значений используйте Ctrl/Command. Список людей: до 200 на роль из доступных задач.</p>'
             .($s['view']==='plan' ? self::hidden('scope','mine') : self::select('Область','scope',$scopes,$s['scope']))
            .($s['view']==='overview' ? self::select('Период','period',['all'=>'Все даты']+agenda::PERIODS,$s['period'])
                .self::field('Дата','focusdate',$s['focusdate']?:$today->format('Y-m-d'),'date') : '')
            .($s['view']==='plan' ? self::field('Дата срока (' . $q['_timezone'] . ')','focusdate',$s['focusdate'],'date','min="2000-01-01" max="2100-12-31"') : '')
            .self::select('Быстрый статус','filter',['all'=>'Все','active'=>'В работе','review'=>'На проверке','late'=>'Просроченные','done'=>'Завершены'],$s['filter'])
            .self::smart_multi('Статус','status',self::$status,$q['status']);
        foreach (['assigner'=>'Постановщик','assignee'=>'Исполнитель','coworker'=>'Соисполнитель','observer'=>'Наблюдатель'] as $key=>$label) {
            $out .= self::smart_multi($label.' — включает',$key.'_in',$people[$key]??[],$q[$key.'_in'])
                .self::smart_multi($label.' — не включает',$key.'_out',$people[$key]??[],$q[$key.'_out']);
        }
        $out .= '<details class="uw-smart-extra"><summary>＋ Дополнительные поля</summary>'
            .self::field('ID задач через запятую','sf_id',implode(',',$q['id']))
            .self::field('ID проектов через запятую','sf_project',implode(',',$q['project']))
            .self::smart_multi('Тип','kind',['task'=>'Поручение','checklist'=>'Чек-лист','retraining'=>'Обучение'],$q['kind'])
            .self::smart_multi('Цвет','color',workplace_color::OPTIONS,$q['color']);
        foreach ($flags as $key=>$label) {
            $out .= self::select($label,'sf_'.$key,[''=>'Все','1'=>'Да','0'=>'Нет'],$q[$key]);
        }
        foreach (['created'=>'Создана','changed'=>'Изменена','due'=>'Срок'] as $key=>$label) {
            $out .= self::field($label.' с','sf_'.$key.'_from',$q[$key.'_from'],'date')
                .self::field($label.' по','sf_'.$key.'_to',$q[$key.'_to'],'date');
        }
        $reset = self::link('Сбросить',['sf'=>null,'q'=>'','filter'=>'all','labelcolor'=>null,'colorsort'=>null,'pageno'=>0,'boardstatus'=>null,'period'=>'all','focusdate'=>null]);
        return $out.'</details><div class="uw-actions"><button type="submit" class="uw-btn uw-primary">Найти</button>'.$reset.'</div></div></details>'
            .($layouts ? self::select('Вид','layout',$layouts,$s['layout']) : '')
            .self::select('Сортировка','sf_sort',['activity'=>'По активности','due'=>'По сроку','created'=>'По созданию','color'=>'По цветам'],$q['sort'])
            .'<button type="submit" class="uw-btn uw-primary">Найти</button>'.$reset
            .'<span class="uw-badge">Найдено: '.(int)$total.'</span></div></form>';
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

    private static function board_filter_error(array $state): string {
        return '<p class="uw-notice" role="alert">'.s($state['smartqueryerror']).'</p>'
            .self::link('Сбросить фильтр',['sf'=>null,'sf_preset'=>null,'q'=>'','filter'=>'all',
                'labelcolor'=>null,'colorsort'=>null,'boardstatus'=>null,'pageno'=>0,'focusdate'=>null]);
    }

    private static function board_toolbar(array $s,array $q,int $total): string {
        $today = new \DateTimeImmutable('today',new \DateTimeZone($q['_timezone']));
        return '<div class="uw-smart-controls" data-smart-board-filter>'
            .self::smart_toolbar($s,$q,$total,[],$today)
            .self::preset_toolbar($s,$q).'</div>';
    }

    private static function kanban(): string {
        $state = self::$state;
        if ($state['projectid']) {
            return self::project_kanban(projects::get($state['projectid'], self::$actor));
        }
        if (!empty($state['smartqueryerror'])) { return self::board_filter_error($state); }
        $smartquery = $state['smartquery'] ?? null;
        $results = []; $total = 0;
        foreach (self::$status as $status=>$label) {
            $number = $state['boardstatus'] === $status ? $state['page'] : 0;
            $results[$status] = service::rows(self::$actor,$state['scope'],$state['filter'],$number,0,0,$state['q'],'',$status,
                labelcolor:$state['labelcolor'],colorsort:(bool)$state['colorsort'],smartquery:$smartquery);
            $total += $results[$status]['total'];
        }
        $labels = ['start' => 'Взять в работу', 'report' => 'Подготовить отчёт',
            'approve' => 'Принять результат', 'return' => 'Вернуть с комментарием'];
        $out = $smartquery!==null?self::board_toolbar($state,$smartquery,$total):'';
        $out .= '<section class="uw-panel"><div class="uw-panel-head"><div><h2>Канбан задач</h2>'
            . '<p>Перетащите карточку или выберите действие на ней.</p></div></div>'
            . ($smartquery!==null ? '</section>' : '<details class="uw-board-filters"' . ($state['q'] !== '' || $state['labelcolor'] !== '' || $state['colorsort'] ? ' open' : '')
            . '><summary>Поиск и фильтры</summary><form method="get" class="uw-search">' . self::hidden('view', 'kanban') . self::hidden('scope', $state['scope'])
            . self::select('Цвет', 'labelcolor', ['' => 'Все цвета'] + workplace_color::OPTIONS, $state['labelcolor'])
            . self::select('Порядок', 'colorsort', ['По сроку', 'По цвету'], $state['colorsort'])
            . self::field('Поиск по задачам', 'q', $state['q'], 'search') . '<button class="uw-btn">Найти</button>'
            . ($state['q'] !== '' ? self::link('Сбросить поиск', ['q' => null, 'pageno' => 0, 'boardstatus' => null]) : '')
            . '</form></details></section>');
        $out .= '<div class="uw-board" data-task-board>';
        foreach (self::$status as $status => $label) {
            $rows = $results[$status];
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
        if (!empty($state['smartqueryerror'])) { return self::board_filter_error($state); }
        $smartquery = $state['smartquery'] ?? null;
        $zone = new \DateTimeZone(service::policy_for(self::$actor)['timezone']);
        $focusdate = (string)($state['focusdate'] ?? '');
        $window = personal_plan::date_window($focusdate, $zone);
        $today = new \DateTimeImmutable('today', $zone);
        if ($focusdate !== '' && $window === null) {
            return '<p class="uw-notice">Некорректная дата срока. Выберите дату или «Все даты».</p>'
                . self::link('Все даты',['focusdate'=>null,'boardstatus'=>null,'pageno'=>0]);
        }
        $layout = personal_plan::layout(self::$actor);
        $columns = $layout['columns'];
        $results = []; $total = 0;
        foreach ($columns as $key=>$column) {
            $number = $state['boardstatus'] === $key ? $state['page'] : 0;
            $results[$key] = personal_plan::cards(self::$actor,$layout,$key,$number,$state['q'],$window,$state['filter'],$smartquery);
            $total += $results[$key]['total'];
        }
        $revision = self::hidden('revision', $layout['revision']);
        $out = $smartquery!==null?self::board_toolbar($state,$smartquery,$total):'';
        $out .= '<section class="uw-panel"><div class="uw-panel-head"><div><h2>Мой план</h2>'
            . '<p>Только ваши незавершённые назначения. Распределение по личным колонкам не меняет рабочий статус или сроки.</p></div>';
        if (count($columns) < personal_plan::MAX_COLUMNS) {
            $out .= '<details class="uw-plan-create"><summary class="uw-btn">Добавить колонку</summary>'
                . self::form('plan_add') . $revision
                . self::field('Название', 'columntitle', '', 'text', 'required maxlength="60"')
                . self::select('Цвет', 'columncolor', personal_plan::COLORS, 'neutral') . self::buttons('Добавить')
                . '</form></details>';
        }
        $out .= '</div>' . ($smartquery!==null?'':('<form method="get" class="uw-search">' . self::hidden('view', 'plan') . self::hidden('scope', 'mine')
            . self::field('Поиск по задачам', 'q', $state['q'], 'search') . self::field('Дата срока (' . $zone->getName() . ')','focusdate',$focusdate,'date','min="2000-01-01" max="2100-12-31"') . '<button class="uw-btn">Найти</button></form>'));
        $out .= '<div class="uw-actions">'
            . self::link('Сегодня', ['focusdate' => $today->format('Y-m-d'), 'boardstatus' => null, 'pageno' => 0])
            . self::link('Завтра', ['focusdate' => $today->modify('+1 day')->format('Y-m-d'), 'boardstatus' => null, 'pageno' => 0])
            . self::link('Все даты', ['focusdate' => null, 'boardstatus' => null, 'pageno' => 0])
            . '</div><p class="uw-muted">Фильтр по фактическому сроку задачи; колонки и сроки не изменяются.'
            . ($window ? ' Показаны задачи со сроком ' . s($focusdate) . '.' : '') . '</p></section>';
        $out .= '<div class="uw-board uw-plan-board" data-task-board aria-label="Колонки моего плана">';
        $choices = array_map(static fn($column) => $column['title'], $columns);
        $order = array_keys($columns);
        foreach ($columns as $key => $column) {
            $position = array_search($key, $order, true);
            $rows = $results[$key];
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
                $out .= '<p class="uw-muted uw-board-empty">' . ($state['q'] === '' && !$window ? 'Нет задач' : 'По вашему запросу задач нет') . '</p>';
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
            $layout = in_array($s['layout'], ['cards', 'colors'], true) ? $s['layout'] : 'list';
            $items = projects::list(self::$actor, $status, $s['page'] * 30, 31, $s['labelcolor'],
                $layout === 'colors' || (bool)$s['colorsort']);
            $out = '<section class="uw-panel uw-commandbar"><div class="uw-panel-head"><h2>Проекты</h2>'
                . ($cancreate ? self::link('Создать проект', ['form' => 'project'], 'uw-btn uw-primary') : '') . '</div><div class="uw-filters">';
            foreach (['' => 'Все'] + projects::STATUSES as $key => $label) {
                $out .= self::link($label, ['form' => null, 'projectstatus' => $key, 'pageno' => 0],
                    'uw-chip' . ($key === $status ? ' is-active' : ''));
            }
            $out .= '</div><form method="get" class="uw-search">' . self::hidden('view', 'projects')
                . self::hidden('projectstatus', $status) . self::hidden('layout', $layout)
                . self::select('Фильтр по цвету', 'labelcolor', ['' => 'Все цвета'] + workplace_color::OPTIONS, $s['labelcolor'])
                . ($layout === 'colors' ? self::hidden('colorsort', (int)$s['colorsort']) : self::select('Порядок', 'colorsort', ['По названию', 'По цвету'], $s['colorsort']))
                . '<button class="uw-btn">Показать</button></form></section>';
            if ($s['form'] === 'project' && $cancreate) {
                $out .= self::project_form(null, []);
            }
            $out .= self::modes(true);
            $cards = [];
            $table = '<div class="hw-scroll"><table class="hw-list"><thead><tr><th>ID</th><th>Проект</th><th>Изменено</th><th>Срок</th><th>Руководитель</th><th>Участники</th><th>Роль</th><th>Статус</th></tr></thead><tbody>';
            global $DB;
            $owners = service::names(array_column($items, 'ownerid'));
            $members = [];
            if ($items) {
                foreach ($DB->get_records_list('local_ustar_project_members','projectid',array_keys($items),'','id,projectid,userid,role') as $entry) {
                    $members[$entry->projectid][$entry->userid] = $entry->role;
                }
            }
            foreach (array_slice($items, 0, 30) as $item) {
                $color = workplace_color::get($item->labelcolor ?? null);
                $mark = self::color_mark($color);
                if ($layout !== 'list') {
                    $cards[$layout === 'colors' ? $color : 'all'][] = '<article class="hq-card"'
                        . workplace_color::attributes($color) . '><header>' . $mark
                        . self::link('#' . $item->id . ' · ' . $item->title,
                            ['projectid' => $item->id, 'pageno' => 0, 'labelcolor' => null], 'hw-name')
                        . '</header><div class="hq-meta"><span class="uw-badge">' . s(projects::STATUSES[$item->status])
                        . '</span>' . s($item->enddate ?: 'Без срока') . '</div><div>Руководитель · '
                        . s($owners[$item->ownerid] ?? '—') . '</div><div>Участники · '
                        . count([$item->ownerid => 'owner'] + ($members[$item->id] ?? [])) . ' · '
                        . ((int)$item->ownerid === self::$actor ? 'Руководитель' :
                            (($members[$item->id][self::$actor] ?? '') === 'moderator' ? 'Модератор' : 'Участник'))
                        . '</div><small>Изменено ' . s(userdate($item->timemodified, '%d.%m %H:%M')) . '</small></article>';
                    continue;
                }
                $table .= '<tr><td>'.(int)$item->id.'</td><td>'.$mark.self::link($item->title,['projectid'=>$item->id,'pageno'=>0,'labelcolor'=>null],'hw-name')
                    .'</td><td>'.s(userdate($item->timemodified,'%d.%m %H:%M')).'</td><td>'.s($item->enddate ?: 'Без срока')
                    .'</td><td>'.s($owners[$item->ownerid]??'—').'</td><td>'.count([$item->ownerid=>'owner'] + ($members[$item->id]??[])).'</td><td>'
                    .((int)$item->ownerid===self::$actor?'Руководитель':(($members[$item->id][self::$actor]??'')==='moderator'?'Модератор':'Участник'))
                    .'</td><td>'.s(projects::STATUSES[$item->status]).'</td></tr>';
            }
            $out .= $layout === 'list' ? $table . '</tbody></table></div>' : self::cards($cards, $layout === 'colors');
            if (!$items) {
                $out .= '<p class="uw-empty">Проектов по выбранному фильтру пока нет.</p>';
            }
            $out .= '<div class="uw-actions">'
                . ($s['page'] ? self::link('Назад', ['pageno' => $s['page'] - 1]) : '')
                . (count($items) > 30 ? self::link('Дальше', ['pageno' => $s['page'] + 1]) : '');
            return $out . '</div>';
        }
        $roster = projects::roster($project);
        $people = service::names(array_keys($roster));
        $canedit = projects::can_edit($project, self::$actor) && !view_as::active();
        $out = '<section class="uw-panel uw-project-card"' . workplace_color::attributes($project->labelcolor) . '>'
            . self::link('← Проекты', ['projectid' => null, 'pageno' => 0, 'labelcolor' => null])
            . '<div class="uw-panel-head"><h2>' . self::color_mark($project->labelcolor ?? null) . s($project->title) . '</h2><span class="uw-badge">'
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
            foreach ($roster as $id => $role) {
                if ($role !== 'owner') {
                    $choices[$id] ??= 'Сотрудник недоступен · №' . (int)$id;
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
        return $out . self::hidden('projectcomplete', 1) . self::buttons('Сохранить проект') . '</form></section>';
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
        return true;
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
            . self::field('Начало обеда · необязательно','breakstartclock',$p['breakstartclock'],'time')
            . self::field('Окончание обеда · необязательно','breakendclock',$p['breakendclock'],'time')
            . self::field('Напомнить исполнителю за минут · 0 выключает','remindminutes',$p['remindminutes'],'number','min="0" max="43200"')
            . self::field('Срок проверки, минут','reviewminutes',$p['reviewminutes'],'number','min="15" max="43200"') . '</div>'
            . '<p class="uw-footnote">При учёте по рабочему календарю минуты обеда не входят в сроки проверки и эскалации. Оставьте оба поля пустыми, если перерыва нет.</p>'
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

    /** Display only the report already checked by linked_report() in create_form. */
    private static function briefing_origin(\stdClass $report): string {
        $departmentid = (string)$report->departmentid;
        $departments = briefing::departments();
        $department = (string)($departments[$departmentid]['name'] ?? $departmentid);
        $weekkey = (string)$report->weekkey;
        $week = \DateTimeImmutable::createFromFormat('!Y-m-d', $weekkey);
        $weeklabel = $week && $week->format('Y-m-d') === $weekkey ? $week->format('d.m.Y') : $weekkey;
        $url = new \moodle_url('/local/ustar/tasks.php', [
            'view' => 'briefing', 'briefweek' => $weekkey, 'briefdept' => $departmentid,
            'briefsection' => briefing::overview_allowed(self::$actor) ? 'summary' : 'report',
        ]);
        $url->set_anchor('brief-report-' . (int)$report->id);
        return '<div class="uw-notice uw-brief-origin"><strong>Исходный отчёт</strong><p>'
            . s($department) . ' · Брифинг ' . s($weeklabel) . ' · Отчёт #' . (int)$report->id . '</p>'
            . \html_writer::link($url, 'Открыть исходный отчёт', ['class' => 'uw-btn']) . '</div>';
    }

    private static function create_form(): string {
        $s = self::$state;
        $policy = service::policy_for(self::$actor);
        $managed = service::can_manage(self::$actor);
        $individual = !$managed || !empty($s['parentid']) || !empty($s['briefreport']);
        $mode = $individual ? 'person' : ($s['targetmode'] ?? 'person');
        $mode = isset(recipients::MODES[$mode]) ? $mode : 'person';
        $departmentmode = in_array($mode, ['department', 'departmentall'], true);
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
        if ($report) { $out .= self::briefing_origin($report); }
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
            . self::select('Отдел', 'departmentid', ['' => $departmentmode ? 'Выберите отдел' : 'Все доступные отделы']
                + array_map(static fn($row) => $row['name'], $catalog['departments']), $department)
            . '<div data-assignment-position' . ($departmentmode ? ' hidden' : '') . '>'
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
            $mode === 'departmentall' && $valid => 'Доступных сотрудников отдела: ' . $count . '. Каждый получит отдельную задачу.',
            $mode === 'departmentall' => $department !== '' ? 'Нет сотрудников отдела, которым вы можете назначить задачу.' : 'Выберите отдел.',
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
        if ($mode === 'person' && $valid && !$report && !empty($catalog['people'][$assignee]['managed'])) {
            try {
                foreach (forced_retraining::topics_for_user(self::$actor, $assignee) as $topic) {
                    $topics[$topic['policyid']] = strip_tags($topic['label']);
                }
            } catch (\required_capability_exception | \invalid_parameter_exception $error) {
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
        $duedate = $preset === $s['newdue'] ? $preset : '';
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
            || !empty($catalog['people'][$assignee]['managed']));
        $peeronly = $mode === 'person' && $valid && !$managedassignment;
        $repeatblocked = $peeronly || !empty($s['parentid']);
        $selectedkind = (string)($s['input']['kind'] ?? ($s['templateid'] ? 'checklist' : 'task'));
        if (!isset($types[$selectedkind]) || $peeronly || ($mode !== 'person' && $selectedkind === 'retraining')) {
            $selectedkind = 'task';
        }
        $kindpicker = '<label class="uw-field"><span>Тип задачи</span><select name="kind" class="uw-select">';
        foreach ($types as $kindvalue => $kindlabel) {
            $attrs = ['value' => $kindvalue];
            if ($kindvalue === $selectedkind) { $attrs['selected'] = 'selected'; }
            if (($peeronly && $kindvalue !== 'task') || ($mode !== 'person' && $kindvalue === 'retraining')) {
                $attrs['disabled'] = 'disabled';
            }
            $kindpicker .= \html_writer::tag('option', s($kindlabel), $attrs);
        }
        $kindpicker .= '</select></label>';
        $out .= '<div data-assignment-body' . ($valid ? '' : ' hidden') . '>' . self::form('create')
            . self::hidden('targetmode', $mode) . self::hidden('departmentid', $department)
            . self::hidden('positionid', $position) . self::hidden('assigneeid', $assignee) . self::hidden('parentid', $s['parentid'])
            . self::hidden('assignmentrequest', $request) . self::hidden('assignmenttoken', $valid ? recipients::token($ids) : '')
            . ($report || !$managed ? self::hidden('kind', 'task') : $kindpicker)
            . self::field('Название', 'title', '', 'text', 'required maxlength="255"')
            . ($report || !$managed ? '' : '<div data-kind="checklist">' . self::select('Шаблон', 'templateid',
                [0 => 'Выберите шаблон'] + $templates, $s['templateid']) . '</div>'
            . '<div data-kind="retraining">' . self::select('Пройденный материал и аттестация', 'policyid',
                [0 => 'Выберите тему'] + $topics, 0)
            . '<small data-assignment-topics-status>Доступны подтверждённые прохождения выбранного сотрудника.</small></div>')
            . self::textarea('Описание и критерий результата', 'description')
            . $options . '<div class="uw-form-grid">'
            . self::field('Дата · пусто для задачи без срока', 'duedate', $duedate, 'date')
            . '<label><input type="checkbox" name="allowdue" value="1"> Исполнитель может менять срок разовой задачи</label>'
            . self::field('Время исполнения', 'dueclock',
                preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $s['dueclockpreset']) ? $s['dueclockpreset'] : '17:00',
                'time', 'required')
            . self::field('Часовой пояс', 'timezone', $policy['timezone'])
            . '</div>'
            . '<label class="uw-check"><input type="checkbox" name="requirephoto" value="1" '
            . (!empty($s['input']['requirephoto']) ? 'checked' : '') . '> Фотоотчёт обязателен</label>'
            . '<p class="uw-muted" data-peer-assignment-note' . (!$peeronly ? ' hidden' : '')
            . '>Себе и коллегам вне вашей управленческой области можно назначить только разовую обычную задачу. '
            . 'Повторяемые серии доступны для управленческих поручений.</p>'
            . ($report || !$managed ? '' : '<details class="uw-repeat-options" data-repeat-section'
            . ($repeatblocked ? ' hidden' : (!empty($s['input']['repeat']) ? ' open' : ''))
            . '><summary>Повторение задачи</summary><fieldset' . ($repeatblocked ? ' disabled' : '') . '>'
            . '<label class="uw-check"><input type="checkbox" name="repeat" value="1" '
            . (!$repeatblocked && !empty($s['input']['repeat']) ? 'checked' : '') . '> Создать повторяемую серию</label>'
            . self::field('Завершить серию', 'enddate', calendar::date(time() + 30 * DAYSECS, $policy['timezone']), 'date')
            . self::weekdays(is_array($s['input']['weekdays'] ?? null) ? array_map('intval', $s['input']['weekdays']) : $policy['weekdays'])
            . self::textarea('Исключённые даты серии · по одной на строке', 'excludedates', implode("\n", $policy['excludedates']))
            . '</fieldset></details>')
            . self::field('Вложения к поручению', 'attachments[]', '', 'file', 'multiple')
            . '<p class="uw-muted">' . ($managedassignment ? 'Управленческое поручение проверяет действующий руководитель.'
                : 'Результат задачи коллеге проверяет постановщик. Задачу себе можно завершить сразу после отчёта.') . '</p>'
            . '<div class="uw-actions"><button type="submit" class="uw-btn uw-primary" data-assignment-send>'
            . (in_array($mode, ['position', 'departmentall'], true) && $valid ? 'Назначить сотрудникам (' . $count . ')' : 'Назначить задачу')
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
            $out .= '</div>' . ($files ? '<p class="uw-muted">Вложения постановщика</p>' . self::checklist_files($files) : '');
            $proofversion = (int)($task['itemproofcurrent'][$key] ?? 0);
            $proofs = $task['itemproofs'][$proofversion][$key] ?? [];
            if ($proofs) {
                $out .= '<p><strong>Фото результата пункта · v' . $proofversion . '</strong></p>' . self::checklist_files($proofs);
            }
            if ($active && $assignee === self::$actor) {
                $out .= self::form('checklist_progress') . self::hidden('taskid', $task['id']) . self::hidden('version', $task['version'])
                    . self::hidden('itemkey', $key) . self::hidden('checked', (int)!$checked)
                    . self::buttons($checked ? 'Снять отметку' : 'Отметить выполненным')
                    . '<p role="status" data-checklist-progress-status hidden></p></form>';
                $out .= '<details class="uw-checklist-settings"><summary>Фото результата пункта</summary>'
                    . self::form('checklist_item_photo') . self::hidden('taskid', $task['id'])
                    . self::hidden('version', $task['version']) . self::hidden('itemkey', $key)
                    . '<p>До 5 фотографий. Сохраняется новая версия отчёта, отметка выполнения не изменяется.</p>';
                foreach ($proofs as $proof) {
                    $out .= '<label class="uw-check"><input type="checkbox" name="itemproofremove[]" value="'
                        . (int)$proof['fileid'] . '"> Исключить из новой версии: ' . s($proof['name']) . '</label>';
                }
                $out .= self::field('Добавить фотографии', 'itemproof[]', '', 'file',
                    'multiple accept="image/jpeg,image/png,image/webp"') . self::buttons('Сохранить фото пункта') . '</form></details>';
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

    private static function history_rows(array $t, ?\stdClass $project): string {
        $out = '';
        $labels=['task_assigned'=>'Назначена','task_started'=>'Начата','task_sent_for_review'=>'Отчёт отправлен','task_completed'=>'Выполнена',
            'task_approved'=>'Результат принят','task_returned'=>'Возвращена на доработку','task_cancelled'=>'Отменена','task_revised'=>'Срок / исполнитель изменён',
            'task_project_changed'=>'Изменён проект','task_archived'=>'Перенесена в архив','task_restored'=>'Восстановлена из архива','report_draft_saved'=>'Черновик отчёта сохранён','task_reminder'=>'Напоминание исполнителю','task_escalated'=>'Эскалация','task_learning_result'=>'Получен учебный результат',
            'checklist_added'=>'Добавлен чек-лист','checklist_item_updated'=>'Изменены настройки пункта','checklist_item_progress'=>'Обновлено выполнение пункта', 'checklist_item_photo_saved'=>'Сохранены фотографии результата пункта'];
        $labels += ['task_linked'=>'Добавлена связь задач','task_detached'=>'Связь задач снята',
            'deadline_allowed'=>'Исполнитель может менять срок','deadline_denied'=>'Право менять срок отозвано'];
        $labels['project_stage_changed'] = 'Изменена колонка проекта';
        $events = array_filter($t['events'], static fn($e) => $e['event'] !== 'task_assignment_receipt');
        $authors = service::names(array_filter(array_column($events, 'actorid')));
        $date = static fn($ts) => $ts ? userdate($ts, '%d.%m.%Y %H:%M', $t['timezone']) : 'без срока';
        $stages = null;
        foreach ($events as $event) {
            $label = $labels[$event['event']] ?? $event['event'];
            if ($event['event'] === 'task_revised' && isset($event['previousdueat'], $event['dueat'])
                    && $event['previousdueat'] !== $event['dueat']) {
                $label .= ' · ' . $date($event['previousdueat']) . ' → ' . $date($event['dueat']);
            }
            if ($event['event'] === 'project_stage_changed' && $project
                    && ($event['project'] ?? 0) === (int)$project->id && isset($event['from'], $event['to'])) {
                $stages ??= project_board::stages($project);
                $title = static fn($key) => $key === 'auto' ? 'Автоматически' : ($stages[$key]['title'] ?? 'Колонка недоступна');
                $label .= ' · ' . $title($event['from']) . ' → ' . $title($event['to']);
            }
            $author = $event['actorid'] ? ($authors[$event['actorid']] ?? 'Автор недоступен') : 'Система';
            $out .= '<p><span>' . s($date($event['time'])) . '</span> · ' . s($author) . ' · ' . s($label)
                . ($event['comment'] !== '' ? ' · ' . s($event['comment']) : '') . '</p>';
        }
        return $out;
    }

    private static function detail(int $id): string {
        global $CFG, $PAGE;
        $t = service::detail($id, self::$actor, true);
        $regular = $t['meta'] && !$t['seriesid'] && $t['kind'] !== 'retraining';
        $editor = (int)(json_decode($t['meta']->policyjson ?? '{}', true)['deadlineeditor'] ?? 0);
        $open = !$t['archived'] && !view_as::active() && in_array($t['status'], ['assigned', 'in_progress'], true);
        $control = '';
        $danger = '';
        $out = '<section class="uw-panel uw-detail qa-task-card" id="uw-detail"'
            . workplace_color::attributes($t['labelcolor']) . '><div class="uw-panel-head qa-task-head"><div><small>Задача #'.$id.'</small><h2>'.self::priority($t).s($t['title']).'</h2></div>'
            . self::link('Закрыть', ['taskid'=>0]).'</div><div class="uw-detail-body"><div class="qa-task-grid"><div class="qa-task-main"><section class="qa-task-section qa-task-summary" aria-label="Информация о задаче">'
            . '<div class="qa-task-summary-status">'.self::badge($t).'<span class="qa-task-due"><small>Срок</small> '.s(self::due($t)).'</span></div>'
            . '<h3>Описание задачи</h3><div class="qa-task-description">'.($t['description'] !== '' ? nl2br(s($t['description'])) : 'Описание не добавлено.').'</div>'
            . '<h3>Участники</h3><dl class="qa-task-roles"><div><dt>Постановщик</dt><dd>'.s($t['assigner']).'</dd></div>'
            . '<div><dt>Исполнитель</dt><dd>'.s($t['assignee']).'</dd></div><div><dt>Проверяющий</dt><dd>'.s($t['reviewer']).'</dd></div></dl>';
        $roles = ['coworker' => 'Соисполнители', 'observer' => 'Наблюдатели'];
        $names = service::names([...array_keys($t['people']), ...inline_checklist::users($t['fields'])]);
        foreach ($roles as $role => $label) {
            $ids = array_keys($t['people'], $role);
            if ($role === 'observer') { $ids = array_diff($ids, [$t['assignerid']]); }
            if ($ids) {
                $out .= '<p><strong>' . $label . '</strong> · ' . s(implode(', ', array_intersect_key($names, array_flip($ids)))) . '</p>';
            }
        }
        if ($t['projectid']) {
            try {
                $project = projects::get($t['projectid'], self::$actor);
                $out .= '<div class="qa-task-project"><span>Проект</span>' . self::link($project->title, ['view' => 'projects', 'projectid' => $project->id]) . '</div>';
            } catch (\required_capability_exception $error) {
                // An individual task grant can outlive project membership.
            }
        }
        if ($t['archived']) {
            $out .= '<p class="uw-notice">Задача в архиве. История и результаты доступны.</p>';
        }
        if ($t['canarchive'] && !view_as::active()) {
            $danger .= '<details><summary>' . ($t['archived'] ? 'Восстановить задачу' : 'Перенести в архив') . '</summary>'
                . self::form($t['archived'] ? 'restore' : 'archive') . self::hidden('taskid', $id)
                . self::hidden('version', $t['version'])
                . ($t['archived'] ? self::buttons('Восстановить') : '<p>Задачу можно будет восстановить из архива.</p>' . self::buttons('Перенести в архив'))
                . '</form></details>';
        }
        if ($t['canedit'] && $t['meta'] && !view_as::active()) {
            $control .= '<details><summary>Цвет задачи</summary>'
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
                $control .= '<details><summary>Проект</summary>'
                    . self::form('task_project') . self::hidden('taskid', $id) . self::hidden('version', $t['version'])
                    . self::select('Проект', 'taskproject', $choices, $t['projectid']) . self::buttons('Сохранить') . '</form></details>';
            }
        }
        $discussion = !empty($CFG->messaging) && !view_as::active() && discussion::readable(self::$actor, $id);
        if ($discussion) {
            $out .= '<a class="uw-btn" href="#uw-discussion">Обсуждение</a>';
        }
        $out .= '</section>';
        global $DB;
        [$where,$args] = service::scope_sql(self::$actor,'accessible');
        $children = $DB->get_records_sql("SELECT t.* FROM {local_ustar_learning_tasks} t
            JOIN {local_ustar_task_meta} m ON t.id=m.taskid WHERE m.parentid=:pid AND $where ORDER BY t.id",
            $args+['pid'=>$id]);
        $manage = $open && $regular && $t['canedit'];
        $cancreatechild = $open && service::can_create(self::$actor) && ($t['assigneeid'] === self::$actor || $t['canedit']);
        if ($children || $manage || $cancreatechild || $t['parentid']) {
            $out .= '<section class="qa-task-section qa-subtasks" id="uw-subtasks"><div class="qa-section-head"><h3>Подзадачи</h3>';
            if ($cancreatechild) {
                $out .= self::link('Создать подзадачу', ['form'=>'create','taskid'=>0,'parentid'=>$id,'projectid'=>$t['projectid']], 'uw-btn uw-primary');
            }
            $out .= '</div>';
            if ($t['parentid']) {
                $parent = discussion::readable(self::$actor, (int)$t['parentid']);
                $out .= '<p class="qa-task-parent">' . ($parent ? self::link('Родительская задача #'.$parent->id, ['taskid'=>$parent->id])
                    : 'Родительская задача недоступна в вашей области.') . '</p>';
            }
            foreach ($children as $child) {
                if (!service::can_view_record($child, self::$actor)) { continue; }
                $out .= '<div class="qa-subtask-row"><div>' . self::link('#'.$child->id.' · '.$child->title, ['taskid'=>$child->id], 'qa-subtask-title')
                    . '<small>'.s(self::$status[$child->status]??$child->status).'</small></div>';
                if ($manage && service::can_edit($child,self::$actor) && in_array($child->status,['assigned','in_progress'],true)) {
                    $out .= self::form('task_link').self::hidden('taskid',$id).self::hidden('version',$t['version'])
                        .self::hidden('child',$child->id).self::hidden('detach',1).'<button type="submit" class="uw-btn">Отвязать</button></form>';
                }
                $out .= '</div>';
            }
            if (!$children) { $out .= '<p class="qa-muted">Пока нет дочерних задач.</p>'; }
            if ($manage) {
                $query = (string)(self::$state['tasklinkq'] ?? '');
                $candidates = service::link_candidates(self::$actor, $id, $query);
                $choices = [];
                foreach ($candidates as $choice) {
                    $choices[$choice->id] = '#'.$choice->id.' · '.$choice->title
                        . ((int)$choice->projectid !== $t['projectid'] ? ' · другой проект' : '');
                }
                $out .= '<details class="qa-link-picker"'.($query !== '' ? ' open' : '').'><summary>Добавить существующую задачу</summary>'
                    . '<p class="qa-muted">Связывайте доступные для редактирования активные задачи из любых проектов. Проект, исполнитель и права доступа сохраняются. Если у родителя есть срок, подзадача должна завершиться не позже.</p>'
                    . '<form method="get" action="'.(new \moodle_url('/local/ustar/tasks.php', [], 'uw-subtasks'))->out().'" class="qa-task-search uw-form">';
                foreach (['view','scope','period','layout','projectid'] as $name) {
                    $out .= self::hidden($name, self::$state[$name] ?? '');
                }
                $out .= self::hidden('taskid', $id) . self::field('Поиск по названию или номеру', 'tasklinkq', $query, 'search', 'maxlength="100"')
                    . '<button type="submit" class="uw-btn">Найти</button></form>';
                if ($choices) {
                    $out .= self::form('task_link').self::hidden('taskid',$id).self::hidden('version',$t['version'])
                        . self::select('Существующая задача', 'child', $choices, array_key_first($choices))
                        . self::buttons('Привязать задачу') . '</form>';
                } else { $out .= '<p class="qa-muted">Подходящих свободных задач не найдено.</p>'; }
                $out .= '<details><summary>Привязать по номеру</summary>'.self::form('task_link')
                    .self::hidden('taskid',$id).self::hidden('version',$t['version'])
                    .self::field('Номер задачи', 'child', '', 'number', 'min="1" required')
                    .self::buttons('Привязать').'</form></details></details>';
            }
            $out .= '</section>';
        }
        $checklist = self::task_checklist($t, $names);
        if ($t['fields']) { $out .= $checklist; }
        else { $control .= $checklist; }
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
                if ($latest) {
                    $choices = '';
                    foreach ($t['files'] as $file) {
                        if (!$file['image'] || $file['version'] !== (int)$latest->taskversion) { continue; }
                        $choices .= '<label><input type="checkbox" name="excludephoto[]" value="'.(int)$file['fileid'].'"> '
                            .'<img width="58" height="44" loading="lazy" style="object-fit:cover;border-radius:6px" alt="" src="'
                            .s($file['url']).'"> Исключить '.s($file['name']).'</label>';
                    }
                    if ($choices !== '') {
                        $out .= '<fieldset class="uw-form"><legend>Фото из версии '.(int)$latest->taskversion.'</legend>'
                            .'<p>Отметьте снимки, которые нужно убрать из нового отчёта. Чтобы заменить фото, отметьте его и добавьте новое. '
                            .'Файл с тем же именем заменит прежний автоматически. История сохранится.</p>'.$choices.'</fieldset>';
                    }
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
        if ($open && ($t['canedit'] || ($regular && $editor === self::$actor && $editor === $t['assigneeid']))) {
            $control .= '<details><summary>Срок и делегирование</summary>'.self::form('revise')
                .self::hidden('taskid',$id).self::hidden('version',$t['version'])
                .'<div class="qa-control-deadline">'.self::field('Дата','duedate',$t['dueat']?calendar::date($t['dueat'],$t['timezone']):'','date')
                .self::field('Время','dueclock',$t['dueat']?userdate($t['dueat'],'%H:%M',$t['timezone']):'17:00','time').'</div>'
                .($regular && $t['canedit'] ? self::hidden('editgrant',1).'<label><input type="checkbox" name="allowdue" value="1" '
                  .($editor===$t['assigneeid']?'checked':'').'> Исполнитель может менять и снимать срок</label>' : '')
                .self::buttons('Сохранить срок')
                .(($regular || !$t['meta']) && $t['dueat'] ? '<button class="uw-btn" name="cleardue" value="1">Убрать срок</button>':'')
                .'</form></details>';
        }
        if ($t['canedit'] && !view_as::active() && !in_array($t['status'],['completed','cancelled'],true)) {
            if ($t['canreassign']) {
                $control .= '<details'.(self::$state['form'] === 'reassign' ? ' open' : '').'><summary>Исполнитель</summary>'
                    . (self::$state['form'] === 'reassign' ? self::reassign_form($t)
                    : self::link('Сменить исполнителя', ['taskid' => $id, 'form' => 'reassign'])) . '</details>';
            }
            $restorecancel = (self::$state['rejectedaction'] ?? '') === 'transition'
                && (self::$state['input']['taskaction'] ?? '') === 'cancel'
                && (int)(self::$state['input']['taskid'] ?? 0) === $id;
            $danger.='<details><summary>Отменить назначение</summary>'.self::form('transition').self::hidden('taskid',$id).self::hidden('version',$t['version'])
                .self::hidden('taskaction','cancel').self::textarea('Причина отмены · обязательно','comment','',true,$restorecancel).self::buttons('Отменить задачу').'</form></details>';
        }
        $out.='<section class="qa-task-section qa-task-results"><h3>Отчёты и вложения</h3>';
        if (!$t['reports'] && !$t['files']) { $out .= '<p class="qa-muted">Отчётов и вложений пока нет.</p>'; }
        foreach($t['reports'] as $report) {
            $out.='<details class="uw-report"><summary>'.($report->status==='draft'?'Черновик':'Отправленный отчёт').' · версия '.$report->taskversion.' · '.s(userdate($report->timecreated,'%d.%m %H:%M',$t['timezone'])).'</summary><p>'.nl2br(s($report->commenttext)).'</p>';
            $answers=json_decode($report->answersjson,true);
            foreach($t['fields'] as $field) {$value=$answers[$field['key']]??'';if(in_array($field['type'],['check','photo'],true)){$value=$value?'Да':'Нет';}$out.='<p>'.s((isset($field['number']) ? $field['number'] . ' ' : '') . $field['label']).': '.s((string)$value).'</p>';
                $proofs = $t['itemproofs'][(int)$report->taskversion][$field['key']] ?? [];
                if ($proofs) { $out .= '<p class="uw-muted">Фото результата этого пункта</p>' . self::checklist_files($proofs); }
            }
            $out.='</details>';
        }
        $out.='<div class="uw-photos">';
        foreach($t['files'] as $file) {
            $out.='<a class="uw-file" href="'.s($file['url']).'">';
            if($file['image']){$out.='<img loading="lazy" src="'.s($file['url']).'" alt="'.s($file['name']).'"><br>';}
            $out.=s($file['label'].' · '.$file['name'].($file['version']?' · v'.$file['version']:'')).'</a>';
        }
        $out.='</div></section><section class="qa-task-section"><h3>История</h3><div class="uw-history">';
        $history = self::history_rows($t, $project ?? null);
        $out .= $history !== '' ? $history : '<p class="qa-muted">Записей пока нет.</p>';
        $out .= '</div></section>';
        if ($discussion) {
            $chat = discussion::thread(self::$actor, $id, 0, null, false);
            $chat += chat_view::composer(discussion::url($id));
            if (meetings::can_book(self::$actor)) {
                $chat['meetingurl'] = (new \moodle_url('/local/ustar/tasks.php',
                    ['view' => 'meetings', 'meetingsection' => 'edit', 'taskref' => $id]))->out(false);
            }
            $out .= $PAGE->get_renderer('local_ustar')->render_from_template('local_ustar/task_discussion', $chat);
        }
        $out .= '</div>';
        if ($control !== '' || $danger !== '') {
            $out .= '<aside class="qa-task-controls" aria-label="Редактирование задачи" id="uw-task-controls"><div class="qa-control-head"><small>Управление задачей</small><h3>Редактирование</h3><p>Настройки отделены от информации и результата.</p></div>'
                . $control . ($danger !== '' ? '<div class="qa-task-danger"><h4>Архив и отмена</h4>'.$danger.'</div>' : '') . '</aside>';
        }
        return $out . '</div></div></section>';
    }
}
