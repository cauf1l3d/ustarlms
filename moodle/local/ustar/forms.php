<?php
require_once(__DIR__.'/../../config.php');
use local_ustar\feed_forms as forms;
require_login();
$uid = (int)$USER->id;
\local_ustar\feed_access::require_actor($uid);
$admin = forms::admin();
$id = optional_param('id', 0, PARAM_INT);
$new = $admin && optional_param('new', false, PARAM_BOOL);
$base = new moodle_url('/local/ustar/forms.php');
$link = static fn($key) => new moodle_url('/local/ustar/forms.php', ['id'=>$key]);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $action = required_param('action', PARAM_ALPHA);
    $input = [
        'title'=>optional_param('title','',PARAM_TEXT),
        'description'=>optional_param('description','',PARAM_TEXT),
        'managers'=>optional_param('managers',false,PARAM_BOOL),
        'people'=>optional_param_array('people',[],PARAM_INT),
        'questions'=>$_POST['questions'] ?? [],
        'answers'=>$_POST['answers'] ?? [],
    ];
    if (!is_array($input['questions']) || !is_array($input['answers'])) {
        throw new invalid_parameter_exception('Проверьте поля формы.');
    }
    $result = forms::write($id, required_param('revision',PARAM_INT), $action, $input);
    redirect($link($result), ['save'=>'Черновик сохранён. Выберите получателей ниже.',
        'publish'=>'Форма появилась в ленте получателей.', 'close'=>'Сбор ответов закрыт.',
        'answer'=>'Ответ принят.'][$action]);
}
$form = $id ? $DB->get_record('local_ustar_forms',['id'=>$id],'*',MUST_EXIST) : null;
$mine = $id ? $DB->get_record('local_ustar_form_users',['userid'=>$uid,'formid'=>$id]) : null;
if ($form && !$admin && (!$mine || $form->status==='draft')) {
    throw new required_capability_exception(context_system::instance(),'local/ustar:admin','nopermissions','');
}
$questions = $form ? json_decode($form->questions,true,512,JSON_THROW_ON_ERROR) : [];
$rows = $admin && $id ? $DB->get_records('local_ustar_form_users',['formid'=>$id],'submitted DESC,id') : [];
$names = $rows ? \local_ustar\task_workspace\service::names(array_column($rows,'userid')) : [];
if ($admin && $rows && optional_param('csv',false,PARAM_BOOL)) {
    require_sesskey();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="form-'.$id.'.csv"');
    header('Cache-Control: private, no-store');
    $fp = fopen('php://output','wb');
    fwrite($fp,"\xEF\xBB\xBF");
    $write = static function($cells) use ($fp) {
        fputcsv($fp,array_map(static fn($v)=>preg_match('/^[\s\x00-\x1f]*[=+@-]/u',$v) ? "'".$v : $v,$cells),';','"','');
    };
    $write(array_merge(['ID','Сотрудник','Дата ответа'],array_column($questions,'label')));
    foreach ($rows as $r) {
        $write(array_merge([$r->userid,$names[$r->userid]??'—',$r->submitted?userdate($r->submitted):'Нет ответа'],
            $r->submitted?json_decode($r->answers,true):array_fill(0,count($questions),'')));
    }
    exit;
}
$PAGE->set_context(context_system::instance());
$PAGE->set_url($id?$link($id):$base);
$PAGE->set_pagelayout('ustar');
$PAGE->set_title('Формы · USTAR');
$PAGE->set_heading('Формы');
$PAGE->requires->js(new moodle_url('/local/ustar/js/feed_forms.js'));
echo $OUTPUT->header();
echo '<div class="u-product-page" style="max-width:880px;margin:auto;overflow-wrap:anywhere">';
echo '<nav class="d-flex flex-wrap gap-2 mb-3"><a class="u-btn" href="feed.php">Лента</a>'
    .'<a class="u-btn" href="forms.php">Формы</a>'
    .($admin?'<a class="u-btn u-btn--primary" href="forms.php?new=1">＋ Создать форму</a>':'').'</nav>';
$start = '<form method="post" class="u-card p-3 mb-3"><input type="hidden" name="sesskey" value="'.sesskey().'">'
    .'<input type="hidden" name="revision" value="'.(int)($form->revision??0).'">';
$button = static fn($action,$label)=>'<button class="u-btn u-btn--primary mt-3" name="action" value="'.$action.'">'.$label.'</button>';
$states = ['draft'=>'Черновик','open'=>'Открыта','closed'=>'Закрыта'];
if (!$form && !$new) {
    echo '<h1>'.($admin?'Управление формами':'Мои формы').'</h1>';
    $list = $admin ? $DB->get_records('local_ustar_forms',[],'id DESC','id,title,status') :
        $DB->get_records_sql('SELECT f.id,f.title,f.status,r.submitted FROM {local_ustar_forms} f
            JOIN {local_ustar_form_users} r ON r.formid=f.id WHERE r.userid=? ORDER BY f.id DESC',[$uid]);
    if (!$list) { echo '<p>Пока нет форм.</p>'; }
    foreach ($list as $item) {
        $status = !empty($item->submitted)?'Ответ принят':$states[$item->status];
        echo html_writer::link($link($item->id),s($item->title).' · '.$status,['class'=>'u-card d-block p-3 mb-2']);
    }
} else if (!$form || $form->status==='draft') {
    echo '<h1>'.($form?'Редактор формы':'Новая форма').'</h1>'.$start
        .'<label class="d-block">Название<input class="form-control" name="title" maxlength="200" required value="'.s($form->title??'').'"></label>'
        .'<label class="d-block">Описание<textarea class="form-control" name="description" maxlength="2000">'.s($form->description??'').'</textarea></label>'
        .'<div id="questions">';
    foreach ($questions ?: [[]] as $i=>$q) {
        $key='questions['.$i.']';
        echo '<fieldset class="border rounded p-3 my-3"><legend>Вопрос '.($i+1).'</legend>'
            .'<input class="form-control mb-2" aria-label="Текст вопроса" name="'.$key.'[label]" required maxlength="250" value="'.s($q['label']??'').'">'
            .'<select class="form-control" aria-label="Тип ответа" name="'.$key.'[type]">';
        foreach (forms::TYPES as $type=>$label) {
            echo '<option value="'.$type.'"'.(($q['type']??'')===$type?' selected':'').'>'.$label.'</option>';
        }
        echo '</select><label class="mt-2">Варианты ответа, каждый с новой строки<textarea class="form-control" name="'.$key.'[options]">'
            .s(implode("\n",$q['options']??[])).'</textarea></label><div class="d-flex gap-3 flex-wrap align-items-center">'
            .'<label><input type="checkbox" name="'.$key.'[required]" value="1" '.(($q['required']??true)?'checked':'').'> Обязательный</label>'
            .'<button type="button" class="u-btn" data-remove>Удалить вопрос</button></div></fieldset>';
    }
    echo '</div><button type="button" class="u-btn mt-3" id="addquestion">＋ Вопрос</button> '
        .$button('save','Сохранить черновик').'</form>';
    if ($form) {
        echo $start.'<h2>Кому отправить</h2><p>После публикации вопросы и список получателей фиксируются.</p>'
            .'<label><input type="checkbox" name="managers" value="1"> Все действующие руководители</label>'
            .'<input type="search" class="form-control my-2" id="findperson" placeholder="Поиск по имени или номеру">'
            .'<div id="people" style="max-height:300px;overflow:auto">';
        foreach (forms::people() as $person=>$name) {
            echo '<label class="d-block p-1"><input type="checkbox" name="people[]" value="'.$person.'"> '.s($name).'</label>';
        }
        echo '</div>'.$button('publish','Опубликовать в ленте').'</form>';
    }
} else {
    echo '<h1>'.s($form->title).'</h1><p>'.nl2br(s($form->description)).'</p>';
    if ($mine && $mine->submitted) { echo '<p>Ваш ответ принят · '.userdate($mine->submitted).'</p>'; }
    if ($form->status==='closed') { echo '<p>Сбор ответов закрыт.</p>'; }
    if ($mine && !$mine->submitted && $form->status==='open') {
        echo $start.'<p>Администратор увидит ваше имя и ответы. Отправить можно один раз.</p>';
        foreach ($questions as $i=>$q) {
            $name='answers['.$i.']';
            $required=$q['required']?' required':'';
            echo '<fieldset class="mb-4"><legend>'.s($q['label']).($required?' *':'').'</legend>';
            if ($q['options']) {
                $many=$q['type']==='many';
                foreach ($q['options'] as $k=>$label) {
                    echo '<label class="d-block"><input type="'.($many?'checkbox':'radio').'" value="'.$k.'" name="'
                        .$name.($many?'[]':'').'"'.($many?'':$required).'> '.s($label).'</label>';
                }
            } else if ($q['type']==='long') {
                echo '<textarea class="form-control" maxlength="4000" name="'.$name.'"'.$required.'></textarea>';
            } else {
                echo '<input class="form-control" type="'.($q['type']==='short'?'text':$q['type']).'" step="any" maxlength="250" name="'.$name.'"'.$required.'>';
            }
            echo '</fieldset>';
        }
        echo $button('answer','Отправить ответы').'</form>';
    }
    if ($admin) {
        $done=count(array_filter($rows,static fn($r)=>$r->submitted));
        echo '<h2>Ответили '.$done.' из '.count($rows).'</h2>';
        echo html_writer::link(new moodle_url($link($id),['csv'=>1,'sesskey'=>sesskey()]),'Скачать CSV',['class'=>'u-btn mb-3']);
        foreach ($rows as $r) {
            echo '<details class="u-card p-3 mb-2"><summary>'.s($names[$r->userid]??'№'.$r->userid).' · '
                .($r->submitted?userdate($r->submitted):'Нет ответа').'</summary>';
            foreach (json_decode($r->answers,true) as $i=>$value) {
                echo '<h4>'.s($questions[$i]['label']).'</h4><p>'.nl2br(s($value)).'</p>';
            }
            echo '</details>';
        }
        if ($form->status==='open') { echo $start.$button('close','Закрыть сбор ответов').'</form>'; }
    }
}
echo '</div>'.$OUTPUT->footer();
