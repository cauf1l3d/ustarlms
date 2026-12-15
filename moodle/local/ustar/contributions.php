<?php
require_once(__DIR__.'/../../config.php');
use local_ustar\contributions as rewards;
require_login();
require_capability('local/ustar:use', context_system::instance());
\local_ustar\view_as::assert_writable();
$uid = (int)$USER->id;
$manager = \local_ustar\reward_control::can_manage($uid);
$url = new moodle_url('/local/ustar/contributions.php');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $action = required_param('action', PARAM_ALPHA);
    if ($action === 'submit') {
        rewards::submit(required_param('category', PARAM_ALPHA), required_param('body', PARAM_TEXT), optional_param('materialid',0,PARAM_INT));
    } else if ($action === 'rates') {
        $rates = [];
        foreach (rewards::TYPES as $key => $label) {
            $rates[$key] = required_param('rate_'.$key, PARAM_INT);
        }
        rewards::configure($rates, required_param('revision', PARAM_ALPHANUM));
    } else if (in_array($action, ['approve','reject'], true)) {
        rewards::decide(required_param('id', PARAM_INT), required_param('category', PARAM_ALPHA),
            required_param('note', PARAM_TEXT), $action === 'approve', required_param('revision', PARAM_ALPHANUM));
    } else {
        throw new invalid_parameter_exception('Неизвестное действие');
    }
    redirect($url);
}
$PAGE->set_context(context_system::instance());
$PAGE->set_url($url);
$PAGE->set_pagelayout('ustar');
$PAGE->set_title('Инициативы и USCOIN');
$PAGE->set_heading('Инициативы и USCOIN');
echo $OUTPUT->header();
$rates = rewards::rates();
$form = '<form method="post" class="u-card p-3 mb-3"><input type="hidden" name="sesskey" value="'.sesskey().'">'
    . '<input type="hidden" name="revision" value="'.rewards::revision().'">';
$options = [];
echo '<div class="u-product-page"><h1>Инициативы и USCOIN</h1>';
if ($manager) {
    echo $form.'<h2>Тарифы USCOIN</h2><p>Ноль отключает выплату. Применяется тариф на момент решения.</p>';
}
foreach (rewards::TYPES as $key => $label) {
    if ($key !== 'guide') {
        $options[$key] = $label.' · '.$rates[$key].' USCOIN';
    }
    if ($manager) {
        echo '<label class="d-block">'.s($label).' <input type="number" min="0" max="10000" required name="rate_'.$key.'" value="'.$rates[$key].'"></label>';
    }
}
if ($manager) {
    echo '<button class="u-btn" name="action" value="rates">Сохранить тарифы</button></form>';
} else if (\local_ustar\accounts::participates($uid)) {
    $materials = rewards::materials();
    $picker = $materials ? html_writer::select($materials, 'materialid', 0, [0=>'Без материала из студии'],
        ['aria-label'=>'Мой материал','class'=>'form-control my-2']) : '';
    echo $form.'<h2>Новая заявка</h2><p>Опишите замеченную ошибку без паролей и личных данных. Для материала укажите название, ссылку из студии и пользу для коллег.</p>'
        .html_writer::select($options,'category','',false,['aria-label'=>'Тип заявки','class'=>'form-control'])
        .$picker.'<textarea class="form-control my-3" aria-label="Описание" name="body" minlength="12" maxlength="3000" required></textarea>'
        .'<button class="u-btn u-btn--primary" value="submit" name="action">Отправить на проверку</button></form>';
}
$states = ['pending'=>'На проверке','approved'=>'Одобрено','rejected'=>'Отклонено'];
$state = optional_param('state','pending',PARAM_ALPHA);
if (!isset($states[$state])) { $state = 'pending'; }
echo '<h2>'.($manager ? 'Очередь модерации' : 'Мои заявки').'</h2>';
foreach ($states as $key=>$label) {
    $filter = ['status'=>$key] + ($manager ? [] : ['userid'=>$uid]);
    echo html_writer::link(new moodle_url($url,['state'=>$key]), $label.' · '.$DB->count_records(rewards::TABLE,$filter),
        ['class'=>'u-btn'.($state===$key?' u-btn--primary':'')]);
}
$page = max(0, optional_param('page',0,PARAM_INT));
$filter = ['status'=>$state] + ($manager ? [] : ['userid'=>$uid]);
$rows = $DB->get_records(rewards::TABLE,$filter,'id DESC','*',$page*20,20);
foreach ($rows as $row) {
    echo '<article class="u-card p-3 mt-3" style="overflow-wrap:anywhere"><h3>#'.$row->id.' · '.s(rewards::TYPES[$row->category]).'</h3>';
    if ($manager) { echo s(fullname(core_user::get_user($row->userid))).' · '; }
    echo userdate($row->timecreated).'<p>'.nl2br(s($row->description)).'</p>';
    if ($row->materialid && \local_ustar\course_studio::can_author($uid)) {
        echo html_writer::link(new moodle_url('/local/ustar/course_studio.php',['materialid'=>$row->materialid]),
            'Открыть в студии · №'.$row->materialid, ['class'=>'u-btn','target'=>'_blank','rel'=>'noopener']);
    }
    if ($manager && $state === 'pending') {
        echo $form.'<input type="hidden" name="id" value="'.$row->id.'">'
            .html_writer::select($options,'category',$row->category,false,['aria-label'=>'Оценка','class'=>'form-control'])
            .'<textarea name="note" class="form-control my-3" placeholder="Результат проверки или правки для автора" maxlength="1000" required></textarea>'
            .'<button class="u-btn u-btn--primary" name="action" value="approve">Принять и начислить</button>'
            .'<button class="u-btn" name="action" value="reject">Отклонить</button></form>';
    } else {
        echo s($row->decision).' · '.(int)$row->coins.' USCOIN';
    }
    echo '</article>';
}
echo $OUTPUT->paging_bar($DB->count_records(rewards::TABLE,$filter),$page,20,new moodle_url($url,['state'=>$state]));
echo '</div>'.$OUTPUT->footer();
