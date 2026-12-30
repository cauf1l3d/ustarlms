<?php
namespace local_ustar\task_workspace;
use local_ustar\{learning_tasks, team_access, view_as};
use local_ustar\briefing\{meeting_cards, meetings};
defined('MOODLE_INTERNAL') || die();
final class home_cards {
    public static function render(int $userid): string {
        global $PAGE;
        if (!self::allowed($userid)) { return ''; }
        if (!view_as::active()) {
            $PAGE->requires->js(new \moodle_url('/local/ustar/home_widget_filter.js', ['v'=>'20261230-widget1']));
        }
        $out = self::meeting_widget($userid);
        $filter = optional_param('hwfilter', 'active', PARAM_ALPHA);
        foreach (['other'=>'Мои задачи', 'checklist'=>'Мои чек-листы'] as $kind=>$label) {
            $out .= self::render_kind($userid, $kind, $label, $filter);
        }
        if (!view_as::active()) {
            $url=(new \moodle_url('/local/ustar/notebook.php'))->out();
            $out.='<section class="u-home-widget u-workspace uw-home-flow uw-panel" data-home-block="notes" data-home-label="Личные заметки"><div class="uw-panel-head"><h2>Личные заметки</h2><a class="uw-btn" href="'.$url.'">На доску →</a></div>';
            $notes=learning_tasks::notes_for_owner($userid, 0, 'all', '', 5);
            if (!$notes) { $out.='<p class="uw-empty">Запишите идею или добавьте заметку на личную доску.</p>'; }
            foreach ($notes as $note) {
                $out.='<article class="uw-home-card"><a href="'.$url.'#note-'.$note['id'].'"><strong>'.s($note['titleplain']).'</strong></a><p class="uw-footnote">'.s(\core_text::substr($note['descriptionplain'],0,160)).'</p></article>';
            }
            $out.='</section>';
        }
        return $out . self::project_widget($userid);
    }

    private static function project_widget(int $userid): string {
        if (view_as::active()) {
            return '';
        }
        $items = projects::list($userid, 'active', 0, 5);
        $html = '<section class="u-home-widget u-workspace uw-home-flow uw-panel" id="hw-projects"'
            . ' data-home-block="projects" data-home-label="Мои проекты">'
            . '<div class="uw-panel-head"><h2>Мои проекты</h2>'
            . self::link('Все проекты', ['view' => 'projects']) . '</div>';
        if (!$items) {
            $html .= '<p class="uw-empty">Нет активных проектов.</p>';
        }
        foreach ($items as $item) {
            $role = (int)$item->ownerid === $userid ? 'Мой проект' : 'В работе';
            $date = $item->enddate ? 'До ' . implode('.', array_reverse(explode('-', $item->enddate))) : 'Без срока';
            $html .= '<article class="uw-home-card"><strong>'
                . page::color_mark($item->labelcolor ?? null) . self::link(s($item->title), ['view' => 'projects', 'projectid' => (int)$item->id])
                . '</strong><div class="uw-footnote">' . $role . ' · ' . s($date) . '</div></article>';
        }
        return $html . '</section>';
    }

    private static function allowed(int $userid): bool {
        if (!service::available() || !team_access::active_actor($userid)) { return false; }
        $context = \context_system::instance();
        if (!has_capability('local/ustar:use', $context, $userid) && !team_access::company($userid)) {
            return false;
        }
        return true;
    }

    /** The fragment is read-only and available to the current authenticated actor only. */
    public static function filter_fragment(int $userid, string $filter): string {
        if (!self::allowed($userid) || view_as::active()) { return ''; }
        return self::render_kind($userid, 'other', 'Мои задачи', $filter, true);
    }

    private static function render_kind(int $userid, string $kind, string $label, string $filter, bool $fragment = false): string {
        $choices = ['active'=>'В работе','late'=>'Просрочено','review'=>'Проверка','done'=>'Завершены','all'=>'Все'];
        if (!isset($choices[$filter])) { $filter = 'active'; }
        $rows = service::rows($userid,'mine',$kind==='other'?$filter:'active',0,0,0,'',$kind, limit: 5);
        $url = new \moodle_url('/local/ustar/tasks.php',['scope'=>'mine','period'=>'all','filter'=>$kind==='other'?$filter:'active','view'=>$kind==='checklist'?'checklists':'overview']);
        $out = '<section class="u-home-widget u-workspace uw-home-flow uw-panel" id="hw-'.$kind.'"' . ($kind === 'other' && !view_as::active() ? ' data-hw-fragment="'.(new \moodle_url('/local/ustar/home_widget_fragment.php'))->out().'"' : '') . ' data-home-block="'.($kind==='checklist'?'checklists':'tasks').'" data-home-label="'.s($label).'"><div class="uw-panel-head"><h2>'.s($label).'</h2><a class="uw-btn" data-hw-all href="'.$url->out().'">Все · '.$rows['total'].'</a></div>';
        if ($kind === 'other') {
            $out .= '<nav class="hw-chips" aria-label="Статус моих задач">';
            foreach ($choices as $key=>$name) {
                $href = new \moodle_url('/local/ustar/home.php',['hwfilter'=>$key],'hw-other');
                $out .= '<a href="'.$href->out().'" data-hw-filter="'.$key.'"'.($key===$filter?' aria-current="true"':'').'>'.$name.'</a>';
            }
            $out .= '</nav>';
            if (!$fragment && service::can_create($userid) && !optional_param('hwcreate',false,PARAM_BOOL)) {
                $out .= \html_writer::link(new \moodle_url('/local/ustar/home.php',
                    ['hwfilter'=>$filter,'hwcreate'=>1],'hw-other'),'＋ Создать задачу',['class'=>'uw-btn uw-primary','data-hw-create'=>'1']);
            } else if (!$fragment && service::can_create($userid)) {
                $catalog = recipients::catalog($userid,false,true);
                $out .= '<details class="hw-add" open><summary>＋ Создать задачу</summary><form method="post" class="uw-form" action="'
                    .(new \moodle_url('/local/ustar/tasks.php'))->out().'">';
                foreach (['sesskey'=>sesskey(),'action'=>'create','kind'=>'task','assignmentrequest'=>random_string(32),
                        'timezone'=>service::policy_for($userid)['timezone'],'dueclock'=>'17:00'] as $name=>$value) {
                    $out .= \html_writer::empty_tag('input',['type'=>'hidden','name'=>$name,'value'=>$value]);
                }
                $out .= '<label>Название<input name="title" maxlength="180" required></label><label>Исполнитель<select name="quickperson" required><option value="">Выбрать</option>';
                foreach ($catalog['people'] as $uid=>$person) {
                    $out .= '<option value="'.(int)$uid.':'.recipients::token([(int)$uid]).'">'.s($person['name']).'</option>';
                }
                $out .= '</select></label><label>Срок до 17:00 · необязательно<input type="date" name="duedate"></label>'
                    .'<label><input type="checkbox" name="allowdue" value="1"> Исполнитель может менять срок</label>'
                    .'<button class="uw-btn uw-primary">Создать</button></form></details>';
            }
        }
        if ($kind === 'other') { $out .= '<div data-hw-list>'; }
        if (!$rows['total']) { $out .= '<p class="uw-empty">По выбранному фильтру задач нет.</p>'; }
        if ($kind === 'other' && !view_as::active()) {
            $out .= '<nav class="uw-home-shortcuts uw-actions" aria-label="Переходы по задачам">'
                . self::link('Мой план', ['view' => 'plan', 'scope' => 'mine'])
                . \html_writer::link(new \moodle_url('/local/ustar/messages.php', ['taskchats' => 1]), 'Чаты задач')
                . '</nav>';
        }
        $inputs = [];
        if (!view_as::active()) {
            $reportable = array_filter($rows['items'], static fn($row) => $row['kind'] !== 'retraining');
            $inputs = service::home_report_inputs($userid, array_column($reportable, 'id'));
        }
        foreach ($rows['items'] as $row) {
            $url = new \moodle_url('/local/ustar/tasks.php',['scope'=>'mine','taskid'=>$row['id']],'uw-detail');
            $out .= '<article class="uw-home-card" data-hw-task="'.(int)$row['id'].'" data-hw-version="'.(int)$row['version'].'"><div class="uw-panel-head"><strong>'.page::color_mark($row['labelcolor'] ?? null).s($row['title']).'</strong><a href="'.$url->out().'">Открыть</a></div><p class="uw-footnote"><span>'
                .s($row['dueat']?userdate($row['dueat'],'%d.%m · %H:%M',$row['timezone']):'Без срока').'</span>'
                . ($row['late'] ? ' · Просрочено' : '') . ' · '
                . (['assigned'=>'Назначена','in_progress'=>'В работе','in_review'=>'На проверке','completed'=>'Завершена','cancelled'=>'Отменена'][$row['status']]??'') . '</p>';
            if ($row['kind']==='retraining') {
                $out .= '<a class="uw-btn" href="'.(new \moodle_url('/local/ustar/forced_retraining.php'))->out().'">Пройти повторный курс</a>';
            } else if (isset($inputs[$row['id']])) {
                $t = $inputs[$row['id']];
                $answers = json_decode((string)$t->answersjson, true) ?: [];
                if (empty($t->priorreport) && !$answers && empty($t->commenttext) && empty($t->requirephoto) && !json_decode($t->definitionjson??'[]',true)) {
                    $out .= '<form method="post" action="'.$url->out().'">';
                    foreach (['sesskey'=>sesskey(),'action'=>$t->metaid?'report':'transition','taskaction'=>'submit',
                            'returnhome'=>1,'taskid'=>$t->id,'version'=>$t->version,'final'=>1] as $name=>$value) {
                        $out .= \html_writer::empty_tag('input',['type'=>'hidden','name'=>$name,'value'=>$value]);
                    }
                    $out .= '<label class="uw-field"><span>Краткий результат</span><input type="text" name="comment" required maxlength="500"></label>';
                    $out .= '<button class="uw-btn hw-ready">'.($row['requirereview']?'Сдать на проверку':'Выполнить').'</button></form>';
                }
                $out.='<details><summary class="uw-btn">Заполнить отчёт</summary><form class="uw-form" method="post" enctype="multipart/form-data" action="'.$url->out().'">';
                foreach (['sesskey'=>sesskey(),'action'=>$t->metaid?'report':'transition','taskaction'=>'submit','returnhome'=>1,
                        'taskid'=>$t->id,'version'=>$t->version,'final'=>1] as $name=>$value) {
                    $out.=\html_writer::empty_tag('input',['type'=>'hidden','name'=>$name,'value'=>$value]);
                }
                foreach (json_decode((string)$t->definitionjson, true) ?: [] as $f) {
                    if (!empty($f['assigneeid'])) { continue; }
                    $name='answer_'.$f['key']; $v=$answers[$f['key']]??'';
                    $out.='<label class="uw-field"><span>'.s($f['label']).($f['required']?' · обязательно':'').'</span>';
                    if ($f['type']==='check') { $out.=\html_writer::empty_tag('input',['type'=>'checkbox','name'=>$name,'value'=>1]+($v?['checked'=>'checked']:[])); }
                    else if ($f['type']==='text') { $out.='<textarea name="'.s($name).'">'.s((string)$v).'</textarea>'; }
                    else if ($f['type']==='number') { $out.=\html_writer::empty_tag('input',['type'=>'number','step'=>'any','name'=>$name,'value'=>$v]); }
                    else { $out.='<small>Приложите фото ниже</small>'; }
                    $out.='</label>';
                }
                $out.='<label class="uw-field"><span>Результат</span><textarea name="comment">'.s((string)$t->commenttext).'</textarea></label>';
                if ($t->metaid) { $out.='<label class="uw-field"><span>Фото · до 5 файлов, 8 МБ каждый'.($t->requirephoto?' · обязательно':'').'</span><input name="attachments[]" type="file" multiple accept="image/jpeg,image/png,image/webp"></label>'; }
                $out.='<button class="uw-btn uw-primary">Отправить на проверку</button></form></details>';
            }
            $out.='</article>';
        }
        $out.=($kind === 'other' ? '</div><p data-hw-status role="status" hidden></p>' : '') . '</section>';
        return $out;
    }

    private static function meeting_widget(int $userid): string {
        if (!meetings::allowed($userid)) {
            return '';
        }
        $now = time();
        $rows = meetings::upcoming($userid, $now, 90, 0, 3, false);
        return '<section id="home-meetings" class="u-home-widget u-workspace uw-home-flow uw-panel"'
            . ' data-home-block="meetings" data-home-label="Ближайшие встречи">'
            . '<div class="uw-panel-head"><h2>Ближайшие встречи</h2><nav class="uw-actions" aria-label="Встречи">'
            . self::link('Все встречи', ['view' => 'meetings'])
            . self::link('Календарь', ['view' => 'calendar', 'scope' => 'mine'])
            . '</nav></div>' . meeting_cards::render($rows, $now, 'home') . '</section>';
    }

    private static function link(string $label, array $params): string {
        return \html_writer::link(new \moodle_url('/local/ustar/tasks.php', $params), $label);
    }
}
