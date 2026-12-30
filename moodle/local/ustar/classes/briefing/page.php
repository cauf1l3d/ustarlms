<?php
namespace local_ustar\briefing;

use local_ustar\task_workspace\discussion;
use local_ustar\workplace_color;
use local_ustar\task_workspace\{calendar, service as tasks};

defined('MOODLE_INTERNAL') || die();

/** Forms and screens for the weekly briefing and meeting calendar. */
final class page {
    private int $actor;
    private array $state;

    public function __construct(int $actor, array $state) {
        $this->actor = $actor;
        $this->state = $state;
    }

    private function url(array $params = []): \moodle_url {
        return new \moodle_url('/local/ustar/tasks.php', $params + [
            'view' => $this->state['view'], 'scope' => $this->state['scope'],
        ]);
    }

    private function link(string $label, array $params = [], string $class = 'uw-btn'): string {
        return \html_writer::link($this->url($params), s($label), ['class' => $class]);
    }

    private static function hidden(string $name, $value): string {
        return \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }

    private function post(string $action, array $params = []): string {
        return '<form method="post" ' . (in_array($action,['meeting_files','meeting_save'],true) ? 'enctype="multipart/form-data" ' : '') . 'class="uw-form" action="' . $this->url($params)->out() . '">'
            . self::hidden('sesskey', sesskey()) . self::hidden('action', $action);
    }

    private function field(string $label, string $name, $value, string $type = 'text', string $extra = '', bool $restore = true): string {
        $value = $restore ? ($this->state['input'][$name] ?? $value) : $value;
        return '<label class="uw-field"><span>' . s($label) . '</span><input name="' . s($name) . '" value="' . s((string)$value)
            . '" type="' . s($type) . '" ' . $extra . '></label>';
    }

    private function text(string $label, string $name, string $value, int $limit, bool $gone = false): string {
        $value = $this->state['input'][$name] ?? $value;
        return '<label class="uw-field"><span>' . s($label) . '</span><textarea name="' . s($name) . '" rows="4" maxlength="'
            . $limit . '"' . ($gone ? ' readonly' : '') . '>' . s($value) . '</textarea></label>';
    }

    private static function select(string $label, string $name, array $choices, $value): string {
        return '<label class="uw-field"><span>' . s($label) . '</span>'
            . \html_writer::select($choices, $name, $value, false, ['class' => 'uw-select']) . '</label>';
    }

    private static function button(string $label, bool $primary = true): string {
        return '<button class="uw-btn' . ($primary ? ' uw-primary' : '') . '" type="submit">' . s($label) . '</button>';
    }

    private static function date(int $at, string $format = '%d.%m.%Y · %H:%M'): string {
        return s(userdate($at, $format, service::ZONE));
    }

    public function briefing(): string {
        $section = $this->state['briefsection'];
        $admin = service::admin($this->actor);
        $overview = service::overview_allowed($this->actor);
        $managed = service::manager_departments($this->actor);
        if (!$overview && !$managed) {
            service::deny();
        }
        $reportsection = $section === 'report' || (!$overview && $section !== 'minutes');
        $current = $reportsection ? service::report_week() : service::current_week();
        $week = $this->state['briefweek'] ?: $current;
        try {
            $meeting = service::week_start($week);
        } catch (\invalid_parameter_exception $error) {
            $week = $current;
            $meeting = service::week_start($week);
        }
        $params = ['briefweek' => $week];
        $deadline = $meeting - service::due_minutes() * MINSECS;

        $room = meetings::rooms($this->actor)[(int)get_config('local_ustar', 'briefing_room')] ?? null;
        $out = '<section class="uw-panel"><div class="uw-panel-head"><div><h2>Брифинг руководителей</h2>'
            . '<p>' . self::date($meeting, '%A, %d.%m · %H:%M') . ' МСК'
            . ($room ? ' · ' . s($room->name) : '') . '</p>'
            . ($meeting > time() ? '<p>Сдача отчётов до ' . self::date($deadline) . ' МСК</p>' : '') . '</div>'
            . '<div class="uw-actions uw-brief-controls">'
            . $this->link('← Неделя', ['briefweek' => calendar::date($meeting - WEEKSECS, service::ZONE), 'briefsection' => $section])
            . $this->link('Текущая', ['briefweek' => $current, 'briefsection' => $section])
            . $this->link('Неделя →', ['briefweek' => calendar::date($meeting + WEEKSECS, service::ZONE), 'briefsection' => $section])
            . '</div></div><nav class="uw-filters uw-brief-controls" aria-label="Разделы брифинга">';
        if ($managed) {
            $reportweek = !$reportsection && $week === service::current_week() ? service::report_week() : $week;
            $out .= $this->link('Отчёт отдела', ['briefweek' => $reportweek, 'briefsection' => 'report'], 'uw-chip');
        }
        if ($overview) {
            $out .= $this->link('Сводка', $params + ['briefsection' => 'summary'], 'uw-chip');
        }
        $out .= $this->link('Протокол', $params + ['briefsection' => 'minutes'], 'uw-chip');
        if ($admin) {
            $out .= $this->link('Формы и расписание', $params + ['briefsection' => 'settings'], 'uw-chip');
        }
        $out .= \html_writer::link(new \moodle_url('/local/ustar/notebook.php', ['briefweek' => $week]), 'Заметки недели', ['class' => 'uw-chip'])
            . '</nav></section>';

        if ($section === 'minutes') {
            return $out . $this->minutes($week, $admin);
        }
        if ($section === 'settings' && $admin) {
            return $out . $this->settings($week);
        }
        if ($overview && (!$managed || $section !== 'report')) {
            return $out . $this->summary($week, $section === 'present');
        }
        return $out . $this->report($week, $managed);
    }

    private function report(string $week, array $managed): string {
        $selected = $this->state['briefdept'];
        $department = isset($managed[$selected]) ? $selected : (string)array_key_first($managed);
        $form = service::form($this->actor, $department, $week);
        $params = ['briefweek' => $week, 'briefsection' => 'report', 'briefdept' => $department];
        $out = '<section class="uw-panel"><div class="uw-filters">';
        foreach ($managed as $id => $row) {
            $out .= $this->link($row['name'], ['briefweek' => $week, 'briefsection' => 'report', 'briefdept' => $id],
                'uw-chip' . ($id === $department ? ' is-active' : ''));
        }
        $out .= '</div>';
        if (!$form['fields'] || (!$form['editable'] && !$form['id'])) {
            return $out . '<div class="uw-empty">На выбранную неделю у отдела нет доступного отчёта.</div></section>';
        }
        $status = $form['submittedat'] ? 'Отправлен ' . self::date($form['submittedat']) : ($form['id'] ? 'Черновик' : 'К заполнению');
        $out .= '<div class="uw-panel-head"' . ($form['id'] ? ' id="brief-report-' . (int)$form['id'] . '"' : '')
            . '><h2>' . s($form['title']) . '</h2><span class="uw-badge">' . $status . '</span></div>';
        if ($form['editable']) {
            $out .= $this->post('brief_report', $params)
                . self::hidden('briefrevision', $form['revision']) . self::hidden('templateversion', $form['template'])
                . '<div class="uw-brief-questions">';
            foreach ($form['fields'] as $key => $field) {
                $label = $field['label'] . ($field['required'] ? ' *' : '');
                $value = $form['answers'][$key] ?? '';
                $out .= '<div class="uw-brief-question">';
                $out .= $field['type'] === 'long' ? $this->text($label, 'briefanswer_' . $key, $value, 12000)
                    : $this->field($label, 'briefanswer_' . $key, $value, 'text', 'maxlength="500"'
                        . ($field['type'] === 'number' ? ' inputmode="decimal"' : ''));
                $out .= '</div>';
            }
            $out .= '</div><div class="uw-actions">'
                . ($form['submittedat'] ? '' : '<button name="submitreport" value="0" class="uw-btn">Сохранить черновик</button>')
                . '<button name="submitreport" value="1" class="uw-btn uw-primary">'
                . ($form['submittedat'] ? 'Сохранить изменения' : 'Отправить отчёт') . '</button></div></form>';
        } else {
            $history = report_fields::history($this->actor, $week, [$department]);
            $out .= self::answer_list($form['fields'], $form['answers'], $history[$department] ?? [], $week);
        }
        if ($form['submittedat'] && tasks::can_manage($this->actor)) {
            $out .= '<div class="uw-actions">' . $this->followup($form['id'], $week) . '</div>';
        }
        return $out . '</section>';
    }

    private static function answer_list(array $fields, array $answers, array $snapshots, string $week): string {
        $out = '<dl class="uw-brief-answers uw-brief-questions">';
        foreach ($fields as $key => $field) {
            $answer = (string)($answers[$key] ?? '');
            $history = report_fields::previous($field, $snapshots, report_fields::legacy_matches($field, $fields));
            $out .= '<div class="uw-brief-question"><dt>' . s($field['label']) . '</dt><dd class="uw-brief-values">';
            if ($history) {
                $out .= '<table class="uw-brief-history"><caption class="visually-hidden">История · ' . s($field['label'])
                    . '</caption><thead><tr><th scope="col">Неделя</th><th scope="col">Ответ</th></tr></thead><tbody>';
                $previous = null;
                foreach ([...$history, ['week' => $week, 'value' => $answer]] as $row) {
                    $current = $row['week'] === $week;
                    $out .= '<tr' . ($current ? ' class="uw-brief-current"' : '') . '><th scope="row">'
                        . self::week_label($row['week']) . ($current ? '<small>Этот отчёт</small>' : '')
                        . '</th><td>' . self::marked_answer($field, $row['value'], $previous) . '</td></tr>';
                    $previous = $row['value'];
                }
                $out .= '</tbody></table>';
            } else {
                $out .= self::marked_answer($field, $answer, null);
            }
            $out .= '</dd></div>';
        }
        return $out . '</dl>';
    }

    private static function week_label(string $week): string {
        return '<time datetime="' . s($week) . '">' . s(substr($week, 8, 2) . '.' . substr($week, 5, 2) . '.' . substr($week, 0, 4))
            . '</time>';
    }

    private static function marked_answer(array $field, string $answer, ?string $previous): string {
        if ($answer === '') {
            return '<span class="uw-brief-no-answer">Нет ответа</span>';
        }
        [$tone, $label] = report_fields::highlight($field, $answer, $previous);
        $value = '<span class="uw-brief-answer-text">' . s($answer) . '</span>';
        if ($tone === 'none' || !isset(report_fields::TONES[$tone])) {
            return $value;
        }
        return '<div class="uw-brief-marked-value" data-brief-tone="' . $tone . '">' . $value
            . '<small class="uw-brief-highlight">' . s($label) . '</small></div>';
    }

    private function followup(int $id, string $week): string {
        $out = $this->link('Создать поручение', ['form' => 'create', 'briefreport' => $id, 'briefweek' => $week]);
        foreach (service::followups($this->actor, $id) as $taskid => $title) {
            $out .= $this->link($title, ['taskid' => $taskid, 'briefweek' => $week], 'uw-chip');
        }
        return $out;
    }

    private function summary(string $week, bool $present): string {
        $departments = service::departments();
        $rows = service::summary($this->actor, $week);
        $canfollowup = !$present && tasks::can_manage($this->actor);
        $submitted = count(array_filter($rows, static fn($row) => $row['submittedat']));
        $archived = service::week_start($week) + service::MEETING_DURATION <= time();
        $history = report_fields::history($this->actor, $week, array_keys(array_filter($rows, static fn(array $row): bool => (bool)$row['report'])));
        $out = '<section class="uw-panel uw-brief-summary' . ($present ? ' is-presentation' : '') . '"><div class="uw-panel-head">'
            . '<div><h2>Отчёты отделов</h2><p>Сдано ' . $submitted . ($archived ? '' : ' из ' . count($rows)) . '</p></div>'
            . '<div class="uw-brief-controls">'
            . $this->link($present ? 'К сводке' : 'Режим показа', ['briefweek' => $week, 'briefsection' => $present ? 'summary' : 'present'])
            . ($present ? '' : $this->link('Ответы отделов · CSV', ['briefweek' => $week, 'briefexport' => 1]))
            . '</div></div>';
        if (!$rows) {
            $out .= '<div class="uw-empty">' . ($archived ? 'На эту неделю отчётов нет.'
                : 'Сводка появится после включения форм для отделов.') . '</div>';
        }
        if ($rows) {
            $out .= '<div class="uw-table-wrap"><table class="uw-table" data-report="brief-' . s($week) . '">'
                . '<thead><tr><th>Отдел</th><th>Статус</th><th>Сдано полей</th><th>Всего полей</th><th>Заполнение, %</th></tr></thead><tbody>';
            foreach ($rows as $department => $item) {
                $report = $item['report'];
                $fields = $report ? service::decode($report->schemajson)['fields'] : service::decode($item['template']->schemajson);
                $answers = $report ? service::decode($report->answersjson) : [];
                $filled = count(array_filter(array_keys($fields), static fn($k) => trim((string)($answers[$k] ?? '')) !== ''));
                $out .= '<tr><td>' . s($departments[$department]['name'] ?? $department) . '</td><td>'
                    . s(service::report_status($item)) . '</td><td>' . $filled . '</td><td>' . count($fields)
                    . '</td><td>' . ($fields ? round(100 * $filled / count($fields)) : 0) . '</td></tr>';
            }
            $out .= '</tbody></table></div>';
            $out .= '<nav class="uw-filters uw-brief-controls uw-brief-index" aria-label="Отделы">';
            foreach ($rows as $department => $row) {
                $out .= \html_writer::link('#brief-' . $row['template']->id, s($departments[$department]['name'] ?? $department),
                    ['class' => 'uw-chip']);
            }
            $out .= '</nav>';
        }
        foreach ($rows as $department => $row) {
            $label = $departments[$department]['name'] ?? $department;
            $status = service::report_status($row);
            $out .= '<article class="uw-brief-department" id="brief-' . $row['template']->id . '"><div class="uw-panel-head">'
                . '<h3>' . s($label) . '</h3><span class="uw-badge' . ($row['submittedat'] ? ' uw-success' : '') . '">'
                . s($status) . '</span></div>';
            if ($row['report']) {
                $schema = service::decode($row['report']->schemajson);
                $out .= '<div id="brief-report-' . (int)$row['report']->id . '">'
                    . self::answer_list($schema['fields'], service::decode($row['report']->answersjson), $history[$department] ?? [], $week)
                    . '</div>';
                if ($canfollowup) {
                    $out .= '<div class="uw-actions uw-brief-controls">' . $this->followup((int)$row['report']->id, $week) . '</div>';
                }
            }
            $out .= '</article>';
        }
        return $out . '</section>';
    }

    private function minutes(string $week, bool $admin): string {
        $minutes = service::minutes($this->actor, $week);
        $out = '<section class="uw-panel"><div class="uw-panel-head"><h2>Протокол совещания</h2></div>';
        if ($admin) {
            $out .= $this->post('brief_minutes', ['briefweek' => $week, 'briefsection' => 'minutes'])
                . self::hidden('briefrevision', $minutes->revision ?? 0)
                . $this->text('Решения, договорённости и план на следующую неделю', 'briefminutes', $minutes->content ?? '', 24000)
                . '<div class="uw-actions">' . self::button('Сохранить протокол') . '</div></form>';
        } else {
            $out .= '<div class="uw-brief-copy">' . s($minutes->content ?? 'Протокол ещё не опубликован.') . '</div>';
        }
        return $out . '</section>';
    }

    private function settings(string $week): string {
        $departments = service::departments();
        $selected = $this->state['briefdept'];
        $department = isset($departments[$selected]) ? $selected : (string)array_key_first($departments);
        $params = ['briefweek' => $week, 'briefsection' => 'settings'];
        $choices = [0 => 'Без закреплённой переговорной'];
        foreach (meetings::rooms($this->actor) as $room) {
            $choices[$room->id] = $room->name;
        }
        $out = '<section class="uw-panel"><h2>Расписание</h2><p>По понедельникам, с 10:00 до 11:00 МСК</p>'
            . $this->post('brief_schedule', $params)
            . '<div class="uw-form-grid">'
            . $this->field('Сдать за, минут до брифинга', 'deadline', service::due_minutes(), 'number', 'min="0" max="8640" required')
            . self::select('Переговорная на каждую неделю', 'briefroom', $choices, (int)get_config('local_ustar', 'briefing_room'))
            . '</div><div class="uw-actions">' . self::button('Сохранить расписание')
            . $this->link('Настроить переговорные', ['view' => 'meetings', 'meetingsection' => 'rooms']) . '</div></form></section>';
        if (!$department) {
            return $out;
        }

        $template = service::template($department);
        $fields = $template ? service::decode($template->schemajson) : service::defaults();
        $input = $this->state['input'] ?? [];
        if (isset($input['brief_label'])) {
            $fields = [];
            foreach (array_slice($this->state['input']['brief_label'], 0, service::MAX_FIELDS) as $key => $label) {
                $tones = [];
                foreach (report_fields::CHANGES as $change => $description) {
                    $tones[$change] = $input['brief_tone_' . $change][$key] ?? report_fields::DEFAULT_TONES[$change];
                }
                $words = [];
                foreach (report_fields::KEYWORDS as $tone => $description) {
                    $words[$tone] = $input['brief_words_' . $tone][$key] ?? '';
                }
                $fields[] = ['label' => $label, 'type' => $input['brief_type'][$key] ?? 'long',
                    'required' => (bool)($input['brief_required'][$key] ?? 0), 'questionid' => $input['brief_question'][$key] ?? '',
                    'display' => ['mode' => $input['brief_display'][$key] ?? 'off', 'tones' => $tones, 'words' => $words]];
            }
        }
        $active = isset($input['brieftitle']) ? !empty($input['briefactive']) : ($template->active ?? true);
        $out .= '<section class="uw-panel"><h2>Форма отдела</h2><form method="get" class="uw-form" action="'
            . (new \moodle_url('/local/ustar/tasks.php'))->out() . '">'
            . self::hidden('view', 'briefing') . self::hidden('scope', $this->state['scope'])
            . self::hidden('briefweek', $week) . self::hidden('briefsection', 'settings')
            . self::select('Отдел', 'briefdept', array_column($departments, 'name', 'id'), $department)
            . '<div class="uw-actions">' . self::button('Открыть форму', false) . '</div></form>'
            . $this->post('brief_template', $params + ['briefdept' => $department])
            . self::hidden('briefrevision', $template->revision ?? 0)
            . '<div class="uw-form-grid">' . $this->field('Заголовок', 'brieftitle', $template->title ?? 'Еженедельный отчёт', 'text',
                'maxlength="200" required')
            . $this->field('Порядок в сводке', 'brieforder', $template->sortorder ?? 100, 'number', 'min="0" max="9999" required')
            . '</div><label class="uw-check"><input name="briefactive" value="1" type="checkbox"' . ($active ? ' checked' : '')
            . '> Показывать форму руководителю</label><div data-brief-fields>';
        foreach ($fields as $key => $field) {
            $id = $field['questionid'] ?? ($template ? report_fields::identifier($key, $field) : '');
            $out .= $this->template_field($field, $id);
        }
        $out .= '</div><template data-brief-field>' . $this->template_field(['label' => '', 'type' => 'long', 'required' => false])
            . '</template><div class="uw-actions"><button type="button" class="uw-btn" data-add-brief-field>Добавить вопрос</button>'
            . self::button('Сохранить форму') . '</div><p class="uw-muted">Начатые отчёты сохраняют свою версию формы.</p></form></section>';
        return $out;
    }

    private function template_field(array $field, string $id = ''): string {
        $rule = $field['display'] ?? [];
        $mode = $rule['mode'] ?? 'off';
        $out = '<div class="uw-builder-row uw-brief-field">'
            . self::hidden('brief_question[]', $id)
            . '<label class="uw-field uw-brief-label"><span>Вопрос</span>'
            . '<textarea name="brief_label[]" rows="2" maxlength="150" required>' . s($field['label']) . '</textarea></label>'
            . self::select('Тип ответа', 'brief_type[]', service::FIELD_TYPES, $field['type'])
            . self::select('Обязательность', 'brief_required[]', [0 => 'Необязательный', 1 => 'Обязательный'], (int)$field['required'])
            . '<div class="uw-brief-field-actions">'
            . '<button type="button" class="uw-btn" data-move-up aria-label="Переместить вопрос выше">↑</button>'
            . '<button type="button" class="uw-btn" data-remove-brief-field aria-label="Удалить вопрос">×</button></div>'
            . '<details class="uw-brief-rule"><summary>Подсветка ответа · <span data-brief-mode-name>'
            . s(report_fields::MODES[$mode] ?? report_fields::MODES['off'])
            . '</span></summary>' . self::select('Условие', 'brief_display[]', report_fields::MODES, $mode)
            . '<div class="uw-form-grid" data-brief-rule="number">';
        foreach (report_fields::CHANGES as $change => $label) {
            $out .= self::select($label, 'brief_tone_' . $change . '[]', report_fields::TONES,
                $rule['tones'][$change] ?? report_fields::DEFAULT_TONES[$change]);
        }
        $out .= '</div><div class="uw-form-grid" data-brief-rule="keywords">';
        foreach (report_fields::KEYWORDS as $tone => $label) {
            $value = $rule['words'][$tone] ?? '';
            $out .= $this->field($label . ' · слова через запятую', 'brief_words_' . $tone . '[]',
                is_array($value) ? implode(', ', $value) : $value, 'text', 'maxlength="400"', false);
        }
        return $out . '</div></details></div>';
    }

    public function meetings(): string {
        $section = $this->state['meetingsection'];
        $now = time();
        $date = $this->state['meetingdate'] ?: calendar::date($now, service::ZONE);
        try {
            calendar::timestamp($date, '00:00', service::ZONE);
        } catch (\invalid_parameter_exception $error) {
            $date = calendar::date($now, service::ZONE);
        }
        $canbook = meetings::can_book($this->actor);
        $admin = service::admin($this->actor);
        $id = $this->state['meetingid'];
        $detail = $id ? meetings::detail($this->actor, $id) : null;
        $out = '<section class="uw-panel"><div class="uw-panel-head"><div><h2>Встречи</h2><p>Переговорные и приглашения</p></div>'
            . '<div class="uw-actions">' . $this->link('Мои встречи')
            . $this->link('Занятость переговорных', ['meetingsection' => 'availability'])
            . $this->link('Календарь задач', ['view' => 'calendar']);
        if ($canbook) {
            $out .= $this->link('Назначить встречу', ['meetingsection' => 'edit', 'meetingdate' => $date], 'uw-btn uw-primary');
        }
        if ($admin) {
            $out .= $this->link('Настроить переговорные', ['meetingsection' => 'rooms']);
        }
        $out .= '</div></div></section>';
        if ($section === 'rooms' && $admin) {
            return $out . $this->rooms();
        }
        if ($section === 'edit' && $canbook
                && (!$detail || ($detail['owner'] && !$detail['meeting']->cancelled && $detail['meeting']->startat > $now))) {
            return $out . $this->meeting_form($detail, meetings::rooms($this->actor), $date);
        }
        if ($detail) {
            return $out . $this->meeting_detail($detail, $now);
        }
        if ($section === 'availability' || ($section === '' && $this->state['meetingdate'])) {
            return $out . $this->room_availability($date, $canbook);
        }

        $limit = 12;
        $page = min(10000, $this->state['meetingpage'] ?? 0);
        $color = $this->state['labelcolor'] ?? '';
        $sort = (int)($this->state['colorsort'] ?? 0);
        $upcoming = meetings::upcoming($this->actor, $now, 90, $page * $limit, $limit + 1, color: $color, colorsort: (bool)$sort);
        $out .= '<section class="uw-panel"><div class="uw-panel-head"><h2>Мои встречи на ближайшие 90 дней</h2></div>';
        $out .= '<form method="get" class="uw-search">'
            . self::hidden('view', 'meetings') . self::hidden('scope', $this->state['scope'])
            . self::select('Цвет встречи', 'labelcolor', ['' => 'Все цвета'] + workplace_color::OPTIONS, $color)
            . self::select('Порядок', 'colorsort', ['Сначала приглашения', 'По цвету'], $sort)
            . self::button('Показать', false) . '</form>'
            . meeting_cards::render(array_slice($upcoming, 0, $limit), $now, 'list', $page);
        if ($page || count($upcoming) > $limit) {
            $out .= '<nav class="uw-actions" aria-label="Страницы встреч">';
            if ($page) {
                $out .= $this->link('Назад', ['meetingpage' => $page - 1, 'labelcolor' => $color, 'colorsort' => $sort]);
            }
            if (count($upcoming) > $limit && $page < 10000) {
                $out .= $this->link('Далее', ['meetingpage' => $page + 1, 'labelcolor' => $color, 'colorsort' => $sort]);
            }
            $out .= '</nav>';
        }
        return $out . '</section>';
    }

    private function room_availability(string $date, bool $canbook): string {
        $rooms = meetings::rooms($this->actor);
        $busy = meetings::busy($this->actor, $date);
        $out = '<section class="uw-panel"><div class="uw-panel-head"><h2>Занятость переговорных</h2></div>'
            . '<form method="get" class="uw-form" action="' . (new \moodle_url('/local/ustar/tasks.php'))->out() . '">'
            . self::hidden('view', 'meetings') . self::hidden('meetingsection', 'availability')
            . self::hidden('scope', $this->state['scope'])
            . '<div class="uw-actions">' . $this->field('Дата (МСК)', 'meetingdate', $date, 'date', 'required')
            . self::button('Показать занятость', false) . '</div></form>';
        foreach ($rooms as $room) {
            $slots = [];
            foreach ($busy[(int)$room->id] ?? [] as [$start, $end, $organizer]) {
                $slots[] = self::date($start, '%H:%M') . '–' . (calendar::date($end, service::ZONE) !== $date ? '24:00' : self::date($end, '%H:%M')) . ' · ' . s($organizer);
            }
            $out .= '<div class="uw-brief-room"><strong>' . s($room->name) . '</strong><span>'
                . ($slots ? 'Занято ' . implode(', ', $slots) : 'Свободна весь день') . '</span></div>';
            if ($canbook) {
                $out .= $this->booking_slots($date, (int)$room->id, $busy[(int)$room->id] ?? []);
            }
        }
        if (!$rooms) {
            $out .= '<div class="uw-empty">Переговорные пока не настроены.</div>';
        }
        return $out . '</section>';
    }

    private function booking_slots(string $date, int $room, array $busy): string {
        $start = calendar::timestamp($date, '08:00', service::ZONE);
        $end = calendar::timestamp($date, '19:00', service::ZONE);
        $out = '<div class="uw-slot-list" aria-label="Свободные интервалы">';
        $cursor = max($start, (int)(ceil((time() + 1) / (30 * MINSECS)) * 30 * MINSECS));
        foreach (array_merge($busy, [[$end, $end]]) as [$from, $to]) {
            $until = min($from, $end);
            if ($until - $cursor >= 30 * MINSECS) {
                $out .= $this->link('Свободно ' . userdate($cursor, '%H:%M', service::ZONE) . '–'
                    . userdate($until, '%H:%M', service::ZONE), ['meetingsection' => 'edit', 'meetingdate' => $date,
                        'slotroom' => $room, 'slotstart' => $cursor, 'slotend' => min($until, $cursor + HOURSECS)], 'uw-chip');
            }
            $cursor = max($cursor, $to);
        }
        return $out . '</div>';
    }

    private function rooms(): string {
        $out = '<section class="uw-panel"><div class="uw-panel-head"><h2>Настройка переговорных</h2></div>';
        foreach (array_values(meetings::rooms($this->actor, true)) as $room) {
            $out .= $this->room_form($room);
        }
        return $out . '<h3>Новая переговорная</h3>' . $this->room_form(null) . '</section>';
    }

    private function room_form(?\stdClass $room): string {
        return $this->post('meeting_room', ['meetingsection' => 'rooms'])
            . self::hidden('roomid', $room->id ?? 0) . self::hidden('briefrevision', $room->revision ?? 0)
            . '<div class="uw-form-grid">' . $this->field('Название', 'roomname', $room->name ?? '', 'text', 'maxlength="150" required', false)
            . $this->field('Мест (0 — без ограничения)', 'capacity', $room->capacity ?? 0, 'number', 'min="0" max="1000" required', false)
            . '</div><label class="uw-check"><input type="checkbox" name="roomactive" value="1"'
            . (($room->active ?? true) ? ' checked' : '') . '> Доступна для бронирования</label><div class="uw-actions">'
            . self::button($room ? 'Сохранить' : 'Добавить переговорную') . '</div></form>';
    }

    private function meeting_form(?array $detail, array $rooms, string $date): string {
        $row = $detail['meeting'] ?? null;
        $choices = [0 => 'Без переговорной'];
        foreach ($rooms as $room) {
            $choices[$room->id] = $room->name . ($room->capacity ? ' · ' . $room->capacity . ' мест' : '');
        }
        $slotstart = $this->state['slotstart'] ?? 0;
        $slotend = $this->state['slotend'] ?? 0;
        $slotroom = $this->state['slotroom'] ?? 0;
        $defaultstart = max(calendar::timestamp($date, '10:00', service::ZONE),
            (int)(ceil((time() + 1) / (30 * MINSECS)) * 30 * MINSECS));
        $input = $this->state['input'] ?? [];
        $options = meeting_options::read($row);
        $zone = $options['zone'];
        $selected = array_map('intval', $input ? ($input['participants'] ?? []) : array_column($detail['participants'] ?? [], 'userid'));
        $task = !$row && !empty($this->state['taskref'])
            ? discussion::readable($this->actor, (int)$this->state['taskref']) : null;
        if ($task && !$input && (int)$task->assigneeid !== $this->actor) {
            $selected = [(int)$task->assigneeid];
        }
        $out = '<section class="uw-panel"><div class="uw-panel-head"><h2>' . ($row ? 'Редактировать встречу' : 'Назначить встречу')
            . '</h2><a class="uw-btn hc-close" aria-label="Закрыть без сохранения" href="tasks.php?view=calendar">×</a></div>' . $this->post('meeting_save', ['meetingsection' => 'edit', 'meetingid' => $row->id ?? 0, 'meetingdate' => $date])
            . self::hidden('briefrevision', $row->revision ?? 0) . self::hidden('meetingkey', $input['meetingkey'] ?? random_string(32))
            . $this->field('Название', 'meetingtitle', $row->title ?? $task->title ?? '', 'text', 'required maxlength="200"')
            . '<div class="uw-form-grid">'
            . $this->field('Начало', 'starttime', self::local($row->startat ?? ($slotstart ?: $defaultstart), $zone), 'datetime-local', 'required')
            . $this->field('Окончание', 'endtime', self::local($row->endat ?? ($slotend ?: $defaultstart + HOURSECS), $zone), 'datetime-local')
            . $this->field('Часовой пояс', 'meetingzone', $zone, 'text', 'list="uw-meeting-zones" required maxlength="64"')
            . '<datalist id="uw-meeting-zones">'
            . implode('', array_map(static fn(string $id): string => '<option value="' . s($id) . '"></option>', \DateTimeZone::listIdentifiers()))
            . '</datalist>' . self::select('Переговорная', 'roomid', $choices, $input['roomid'] ?? $row->roomid ?? $slotroom)
            . '</div><div class="uw-actions">'
            . self::meeting_checkbox('meetingallday', 'Весь день (по дате начала)', $input ? !empty($input['meetingallday']) : $options['allday'])
            . self::meeting_checkbox('meetingimportant', 'Важная встреча', $input ? !empty($input['meetingimportant']) : $options['important'])
            . '</div><fieldset class="uw-people"><legend>Участники</legend>'
            . '<label class="uw-field"><span>Найти сотрудника</span><input type="search" data-meeting-person-filter></label>'
            . '<div class="uw-meeting-people">';
        foreach (meetings::eligible_participants($this->actor) as $id => $name) {
            $out .= '<label class="uw-check" data-meeting-person><input type="checkbox" name="participants[]" value="' . $id . '"'
                . (in_array($id, $selected, true) ? ' checked' : '') . '> ' . s($name) . '</label>';
        }
        $out .= '</div></fieldset>' . $this->meeting_extras($options, $row->agenda ?? '');
        if (empty($row->seriesid)) {
            $out .= $this->recurrence_fields($date);
        } else {
            $out .= '<p>Изменения затронут только эту дату серии.</p>';
        }
        if (!$row) {
            $out .= '<div class="uw-booking-slots" data-booking-slots><div data-booking-list>';
            foreach (($input['slot_begin'] ?? []) as $index => $start) {
                $out .= self::extra_slot($start, $input['slot_finish'][$index] ?? '');
            }
            $out .= '</div><template>' . self::extra_slot() . '</template>'
                . '<button type="button" class="uw-btn" data-booking-add hidden>Добавить дату и время</button></div>';
        }
        if (!$row) {
            $out .= '<label class="uw-field">Файлы разовой встречи · до 10, суммарно до 100 МБ'
                .'<input type="file" name="attachments[]" multiple accept=".docx,.xlsx,.pptx,.pdf,.txt,.png,.jpg,.jpeg,.webp"></label>';
        }
        $api = new \moodle_url('/local/ustar/meeting_availability.php');
        return $out . '<div class="uw-meeting-check" data-meeting-check="' . $api->out() . '" data-meeting-id="'
            . (int)($row->id ?? 0) . '"><button type="button" class="uw-btn" hidden>Проверить занятость</button>'
            . '<div class="uw-meeting-check-result" role="status"></div></div><div class="uw-actions">'
            . self::button($row ? 'Сохранить встречу' : 'Создать встречу')
            . '</div></form></section>';
    }

    private static function extra_slot(string $start = '', string $end = ''): string {
        return '<div class="uw-form-grid uw-booking-slot"><label class="uw-field"><span>Начало</span>'
            . '<input type="datetime-local" name="slot_begin[]" value="' . s($start) . '" required></label>'
            . '<label class="uw-field"><span>Окончание</span>'
            . '<input type="datetime-local" name="slot_finish[]" value="' . s($end) . '" required></label>'
            . '<button type="button" class="uw-btn" data-booking-remove>Убрать интервал</button></div>';
    }

    private static function local(int $at, string $zone = service::ZONE): string {
        return (new \DateTimeImmutable('@' . $at))->setTimezone(calendar::timezone($zone))->format('Y-m-d\TH:i');
    }

    private static function meeting_checkbox(string $name, string $label, bool $checked): string {
        return '<label class="uw-check"><input type="checkbox" name="' . s($name) . '" value="1"'
            . ($checked ? ' checked' : '') . '> ' . s($label) . '</label>';
    }

    private function meeting_extras(array $options, string $agenda): string {
        $input = $this->state['input'] ?? [];
        return '<details class="uw-create-extra" data-meeting-options' . ($input ? ' open' : '') . '><summary>Дополнительно</summary>'
            . $this->text('Повестка и описание', 'agenda', $agenda, 12000)
            . '<div class="uw-form-grid">' . $this->field('Место проведения', 'meetingplace', $options['place'], 'text', 'maxlength="200"')
            . $this->field('Ссылка на встречу', 'meetingurl', $options['url'], 'url', 'maxlength="1000"')
            . self::select('Цвет события', 'meetingcolor', workplace_color::OPTIONS, $input['meetingcolor'] ?? $options['color'])
            . self::select('Напоминание', 'meetingreminder', meeting_options::REMINDERS, $input['meetingreminder'] ?? $options['reminder'])
            . self::select('Занятость участников', 'meetingbusy', [1 => 'Занят', 0 => 'Свободен'], $input['meetingbusy'] ?? (int)$options['busy'])
            . '</div>'
            . self::meeting_checkbox('meetingprivate', 'Скрыть организатора в общем календаре переговорных',
                $input ? !empty($input['meetingprivate']) : $options['private'])
            . self::meeting_checkbox('meetingrsvpnotice', 'Уведомлять меня об ответах участников',
                $input ? !empty($input['meetingrsvpnotice']) : $options['rsvp'])
            . '</details>';
    }

    private function recurrence_fields(string $date): string {
        $input = $this->state['input'] ?? [];
        $frequency = $input['meetingfreq'] ?? 'none';
        $out = '<details class="uw-create-extra" data-meeting-repeat' . ($frequency !== 'none' ? ' open' : '')
            . '><summary>Повторение встречи</summary><div class="uw-form-grid">'
            . self::select('Частота', 'meetingfreq', meeting_recurrence::FREQUENCIES, $frequency)
            . '<div data-repeat-control>' . $this->field('Интервал повторения', 'meetingevery', '1', 'number', 'min="1" max="30"') . '</div>'
            . '</div><fieldset data-repeat-days><legend>Дни недели</legend><div class="uw-actions">';
        foreach ([1 => 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'] as $day => $name) {
            $out .= '<label class="uw-check"><input type="checkbox" name="meetingdays[]" value="' . $day . '"'
                . (in_array($day, array_map('intval', $input['meetingdays'] ?? []), true) ? ' checked' : '') . '> ' . $name . '</label>';
        }
        return $out . '</div></fieldset><div class="uw-form-grid" data-repeat-control>'
            . self::select('Окончание серии', 'meetingends', meeting_recurrence::ENDS, $input['meetingends'] ?? 'never')
            . '<div data-repeat-end="count">' . $this->field('Число встреч', 'meetingcount', '10', 'number', 'min="2" max="600"') . '</div>'
            . '<div data-repeat-end="date">' . $this->field('Последний день', 'meetinguntil', $date, 'date') . '</div></div>'
            . '<p class="uw-muted" data-repeat-control>Встречи резервируются на 60 дней вперёд. Для 29–31 числа месяцы без выбранной даты пропускаются.</p>'
            . '</details>';
    }

    private function meeting_detail(array $detail, int $now): string {
        global $DB;
        $row = $detail['meeting'];
        $params = ['meetingid' => $row->id];
        $row->rsvp = $detail['member']->rsvp ?? null;
        $row->roomname = $row->roomid ? ($DB->get_field('local_ustar_meeting_rooms', 'name', ['id' => $row->roomid]) ?: null) : null;
        $organizer = meeting_cards::organizers([(int)$row->ownerid])[$row->ownerid] ?? '—';
        $options = meeting_options::read($row);
        $out = '<section class="uw-panel uw-meeting-detail uw-meeting-card"' . workplace_color::attributes($row->labelcolor)
            . '><h2>' . ($options['important'] ? '<span aria-label="Важная встреча">🔥</span> ' : '') . s($row->title) . '</h2>'
            . meeting_cards::metadata($row, $organizer) . meeting_cards::response($row, $now);
        if ($options['url'] !== '') {
            $out .= \html_writer::link(new \moodle_url($options['url']), 'Подключиться к встрече',
                ['class' => 'uw-btn', 'target' => '_blank', 'rel' => 'noopener noreferrer']);
        }
        if ($options['reminder']) {
            $out .= '<p class="uw-footnote">Напоминание · ' . s(meeting_options::REMINDERS[$options['reminder']]) . '</p>';
        }
        if ($row->agenda !== '') {
            $out .= '<div class="uw-brief-copy">' . s($row->agenda) . '</div>';
        }
        if ($detail['owner'] && $detail['participants']) {
            $out .= '<h3>Приглашённые</h3>';
            $names = tasks::names(array_column($detail['participants'], 'userid'));
            foreach ($detail['participants'] as $person) {
                $out .= '<div class="uw-brief-room"><span>' . s($names[$person->userid] ?? '—') . '</span><span>'
                    . s(meetings::RESPONSES[$person->rsvp]) . '</span></div>';
            }
        }
        if (!$row->cancelled && !\local_ustar\view_as::active()) {
            $ctx = \context_system::instance()->id;
            $files = get_file_storage()->get_area_files($ctx,'local_ustar','meeting_docs',$row->id,'filename',false);
            foreach ($files as $f) {
                $url = \moodle_url::make_pluginfile_url($ctx,'local_ustar','meeting_docs',$row->id,'/',$f->get_filename(),true);
                $out .= '<p>'.\html_writer::link($url,'↓ '.s($f->get_filename())).' · '.s(display_size($f->get_filesize())).'</p>';
            }
            if ($detail['owner'] && meetings::can_book($this->actor)) {
                $out .= '<details class="hw-filter"><summary>Прикрепить файлы встречи</summary>'
                    .$this->post('meeting_files',$params)
                    .self::hidden('briefrevision',$row->revision)
                    .'<p>Доступны участникам этой встречи. До 10 файлов, всего до 100 МБ.</p>'
                    .'<input type="file" name="attachments[]" multiple required accept=".docx,.xlsx,.pptx,.pdf,.txt,.png,.jpg,.jpeg,.webp">'
                    .self::button('Прикрепить').'</form></details>';
            }
        }
        if ($detail['owner'] && !$row->cancelled && $row->startat > $now) {
            $out .= '<div class="uw-actions">' . $this->link('Редактировать', $params + ['meetingsection' => 'edit'])
                . $this->post('meeting_cancel', $params) . self::hidden('briefrevision', $row->revision)
                . self::button('Отменить встречу', false) . '</form></div>';
        }
        if ($detail['owner'] && ($series = meetings::series_for_owner($this->actor, (int)$row->seriesid))) {
            $rule = service::decode($series->definitionjson)['rule'];
            $out .= '<p class="uw-footnote">Серия · ' . s(meeting_recurrence::FREQUENCIES[$rule['frequency']])
                . ' · интервал ' . (int)$rule['every'] . '</p>';
            if ($series->status !== 'stopped') {
                $out .= '<details class="uw-create-extra"><summary>Управление серией</summary>'
                    . $this->post('meeting_stop_series', $params)
                    . self::hidden('seriesid', $series->id) . self::hidden('seriesrevision', $series->revision)
                    . '<p>Будущие встречи серии будут отменены. Участники получат уведомления.</p>'
                    . self::button('Отменить будущие встречи серии', false) . '</form></details>';
            }
        }
        return $out . '</section>';
    }
}
