<?php
require_once(__DIR__.'/../../config.php');
use local_ustar\contributions as rewards;
require_login();
require_capability('local/ustar:use', context_system::instance());
\local_ustar\view_as::assert_writable();
if (\core\session\manager::is_loggedinas()) {
    throw new moodle_exception('Завершите вход от имени другого пользователя.');
}
$uid = (int)$USER->id;
$tariffmanager = \local_ustar\reward_control::can_manage($uid);
$manager = rewards::can_moderate($uid);
$url = new moodle_url('/local/ustar/contributions.php');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $action = required_param('action', PARAM_ALPHA);
    if ($action === 'submit') {
        rewards::submit(required_param('category', PARAM_ALPHA), required_param('body', PARAM_TEXT), optional_param('materialid',0,PARAM_INT), \local_ustar\task_files::uploaded());
    } else if ($action === 'moderators') {
        rewards::configure_moderators(required_param('moderatorids', PARAM_RAW_TRIMMED), required_param('moderatorrevision', PARAM_ALPHANUM));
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
    redirect($url, $action === 'submit' ? 'Проверьте статус в разделе «Мои заявки». Повторная отправка не создаёт дубликат.' : 'Изменения сохранены.');
}
$PAGE->set_context(context_system::instance());
$PAGE->set_url($url);
$PAGE->set_pagelayout('ustar');
$PAGE->set_title('Инициативы и Обратная связь');
$PAGE->set_heading('Инициативы и Обратная связь');
echo $OUTPUT->header();
$rates = rewards::rates();
$form = '<form method="post" enctype="multipart/form-data" class="u-card p-3 mb-3"><input type="hidden" name="sesskey" value="'.sesskey().'">'
    . '<input type="hidden" name="revision" value="'.rewards::revision().'">';
$options = [];
echo '<div class="u-product-page"><h1>Инициативы и Обратная связь</h1>';
if ($tariffmanager) {
    echo '<form method="post" class="u-card p-3 mb-3"><input type="hidden" name="sesskey" value="'.sesskey().'">'
        .'<input type="hidden" name="moderatorrevision" value="'.rewards::moderator_revision().'">'
        .'<h2>Модераторы инициатив</h2><p>Назначенные сотрудники получают доступ ко всей очереди и вложениям, могут принимать заявки по действующему тарифу. Тарифы, сбросы и остальные права не передаются. Владелец сохраняет доступ.</p>'
        .'<label class="d-block">ID учётных записей через запятую (до 30)<textarea name="moderatorids" maxlength="600" class="form-control" rows="2">'.s(implode(', ', rewards::moderator_ids())).'</textarea></label>'
        .'<p>Пустой список снимает все делегированные полномочия. '
        .html_writer::link(new moodle_url('/local/ustar/admin_feed_roles.php'), 'Проверить ID в «Доступ и роли сотрудников»').'.</p>';
    foreach (rewards::moderator_ids() as $moderatorid) {
        $moderator = core_user::get_user($moderatorid);
        echo '<p class="mb-1">ID '.$moderatorid.' · '.($moderator && !$moderator->deleted ? s(fullname($moderator)) : 'Недоступная запись').'</p>';
    }
    echo '<button class="u-btn" name="action" value="moderators">Сохранить список модераторов</button></form>';
    echo $form.'<h2>Тарифы USCOIN</h2><p>Ноль отключает выплату. Применяется тариф на момент решения.</p>';
}
foreach (rewards::TYPES as $key => $label) {
    if ($key !== 'guide') {
        $options[$key] = $label.' · '.$rates[$key].' USCOIN';
    }
    if ($tariffmanager) {
        echo '<label class="d-block">'.s($label).' <input type="number" min="0" max="10000" required name="rate_'.$key.'" value="'.$rates[$key].'"></label>';
    }
}
if ($tariffmanager) {
    echo '<button class="u-btn" name="action" value="rates">Сохранить тарифы</button></form>';
} else if (\local_ustar\accounts::participates($uid)) {
    $materials = rewards::materials();
    $picker = $materials ? html_writer::select($materials, 'materialid', 0, [0=>'Без материала из студии'],
        ['aria-label'=>'Мой материал','class'=>'form-control my-2']) : '';
    echo $form.'<h2>Новая заявка</h2><p>Опишите замеченную ошибку без паролей и личных данных. Для материала укажите название, ссылку из студии и пользу для коллег.</p>'
        .html_writer::select($options,'category','',false,['aria-label'=>'Тип заявки','class'=>'form-control'])
        .$picker.'<textarea class="form-control my-3" aria-label="Описание" name="body" minlength="12" maxlength="3000" required></textarea>'
        .'<label class="d-block mb-3">Вложения · до 5 файлов по 10 МБ (JPG, PNG, WebP, PDF)<input class="form-control" type="file" multiple name="attachments[]" accept=".png,.jpg,.jpeg,.webp,.pdf"></label>'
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
    if ($manager) {
        $author = core_user::get_user($row->userid);
        echo ($author && !$author->deleted ? s(fullname($author)) : 'Удалённая учётная запись').' · ';
    }
    echo userdate($row->timecreated).'<p>'.nl2br(s($row->description)).'</p>';
    $ctx = context_system::instance()->id;
    foreach (get_file_storage()->get_area_files($ctx,'local_ustar','initiative',$row->id,'id',false) as $file) {
        echo html_writer::link(moodle_url::make_pluginfile_url($ctx,'local_ustar','initiative',$row->id,'/',
            $file->get_filename(),true), s($file->get_filename()).' · '.display_size($file->get_filesize()), ['class'=>'u-btn']);
    }
    if ($row->materialid) {
        $blueprint = $DB->get_record('local_ustar_content_blueprints',['contentid'=>$row->materialid], 'sourcejson,sourceversion');
        echo '<p>Материал №'.(int)$row->materialid.' · версия '.(int)$row->sourceversion.'</p>';
        if (!$blueprint || (int)$blueprint->sourceversion !== (int)$row->sourceversion) {
            echo '<p>Версия изменилась или недоступна. Требуется новая заявка.</p>';
        } else {
            $visual = isset(json_decode($blueprint->sourcejson)->visualproject);
            if ($visual ? \local_ustar\course_studio::can_author($uid) : \local_ustar\material_studio::can_manage($uid)) {
                $editor = $visual ? new moodle_url('/local/ustar/course_studio.php',['materialid'=>$row->materialid])
                    : new moodle_url('/local/ustar/materials_studio.php',['id'=>$row->materialid]);
                echo html_writer::link($editor, 'Открыть в студии', ['class'=>'u-btn','target'=>'_blank','rel'=>'noopener']);
            }
        }
    }
    if ($manager && $state === 'pending' && (int)$row->userid !== $uid) {
        echo $form.'<input type="hidden" name="id" value="'.$row->id.'">'
            .html_writer::select($options,'category',$row->category,false,['aria-label'=>'Оценка','class'=>'form-control'])
            .'<textarea name="note" class="form-control my-3" placeholder="Результат проверки или правки для автора" maxlength="1000" required></textarea>'
            .'<button class="u-btn u-btn--primary" name="action" value="approve">Принять и начислить</button>'
            .'<button class="u-btn" name="action" value="reject">Отклонить</button></form>';
    } else {
        echo $state === 'pending' ? 'Заявка на проверке' : s($row->decision).' · '.(int)$row->coins.' USCOIN';
    }
    echo '</article>';
}
echo $OUTPUT->paging_bar($DB->count_records(rewards::TABLE,$filter),$page,20,new moodle_url($url,['state'=>$state]));
echo '</div>'.$OUTPUT->footer();
