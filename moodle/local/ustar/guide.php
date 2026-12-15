<?php
require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('local/ustar:use', context_system::instance());
$role = \local_ustar\academy_guide::role();
$labels = ['employee' => 'Сотрудник', 'manager' => 'Руководитель подразделения', 'hrd' => 'HRD', 'executive' => 'Генеральный директор'];
$PAGE->set_url('/local/ustar/guide.php');
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('ustar');
$PAGE->set_title('Гид по Академии');
$PAGE->set_heading('Гид по Академии');
$slide = max(0, optional_param('slide', 0, PARAM_INT));
$slides = [
    ['round','С чего начать','Главная','Маршрут','Первый урок','Откройте назначенный маршрут. Начните с первого доступного шага и проверьте, что прогресс сохранился.','route.php'],
    ['thinking','План на день','Календарь','Задача','Отчёт','Выберите день, откройте поручение и проверьте срок. Отметьте пункты, приложите результат и отправьте на проверку.','tasks.php?view=calendar'],
    ['support','Как уточнить задачу','Сообщения','Диалог','Ответ','Найдите коллегу и ответьте на нужное сообщение. Для шумного диалога настройте уведомления.','messages.php'],
    ['admin','Работа над проектом','Проекты','Карточка','Сроки','Откройте доступный проект и сверьте свои задачи с календарём. Если срок под угрозой, заранее предупредите руководителя.','tasks.php?view=projects'],
];
$special = [
    'manager'=>['admin','Контроль команды','Аналитика','Просрочки','Проверка','Выберите команду и месяц. Проверьте просрочки и отчёты на проверке. При возврате укажите, что исправить.','tasks.php?view=analytics'],
    'hrd'=>['admin','Запуск обучения','Команда','Сотрудник','Маршрут','Проверьте отдел и должность в карточке сотрудника. Сверьте назначенные курсы с его маршрутом и найдите незавершённые шаги.','team.php'],
    'executive'=>['admin','Обзор компании','Руководство','Отделы','Сравнение','Выберите долю сотрудников и диаграмму. Проверьте число людей без назначения и выгрузите таблицу для обсуждения.','executive.php'],
    'employee'=>['support','Где найти инструкцию','База знаний','Поиск','Материал','Ищите по названию товара или операции. Откройте карточку и проверьте инструкцию перед выполнением.','knowledge.php'],
];
if ($role !== '') {
    $slides[] = $special[$role];
    $slides[] = ['success','За что дают USCOIN','Заявка','Проверка','Награда','Предложите полезный материал или сообщите об ошибке. Размер награды зависит от решения модератора. За рабочее поручение награда начисляется после принятия по действующим правилам.','contributions.php'];
}
$total = count($slides);
if ($role !== '' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $current = (int)($SESSION->ustarintro[$role] ?? 1);
    if ($slide === $total && $current === $total && optional_param('answer', '', PARAM_ALPHA) !== 'accepted') {
        redirect(new moodle_url('/local/ustar/guide.php',['slide'=>$slide]), 'Отправка запускает проверку. Попробуйте ещё раз.');
    }
    if ($slide === $current && $slide >= 1 && $slide <= $total) {
        if ($slide === $total && optional_param('answer', '', PARAM_ALPHA) === 'accepted') {
            \local_ustar\contributions::finish_guide();
            unset($SESSION->ustarintro[$role]);
            redirect(new moodle_url('/local/ustar/guide.php'), 'Вводный курс завершён. Начисления можно проверить в достижениях.');
        }
        if ($slide < $total) {
            $SESSION->ustarintro[$role] = ++$slide;
        }
    }
    redirect(new moodle_url('/local/ustar/guide.php',['slide'=>$slide]));
}
echo $OUTPUT->header();
echo html_writer::start_div('u-product-page');
echo html_writer::tag('h1', 'Гид по Академии · ' . s($labels[$role] ?? 'Просмотр'));
if ($role !== '') {
    $current = min($total, max(1, (int)($SESSION->ustarintro[$role] ?? 1)));
    $stage = $slide > 0 ? min($current, $slide) : 1;
    [$pose,$title,$one,$two,$three,$text,$link] = $slides[$stage-1];
    echo '<section class="u-card p-4 mb-4" data-ustar-intro><div class="d-flex align-items-center flex-wrap">'
        . '<img width="112" height="112" style="object-fit:contain" alt="Устар" src="'
        . $OUTPUT->image_url('brand/mascot-'.$pose,'theme_ustar')->out().'"><div style="flex:1 1 220px">';
    if (!$slide) {
        echo '<h2>Я Устар, ваш гид по Академии</h2><p>Шесть коротких экранов · '.s($labels[$role]).'</p>';
        echo '<p>Нажимайте «Далее» на каждом экране и ответьте на вопрос в конце. Переходить в разделы необязательно. Прогресс сохраняется до выхода из текущей сессии.</p>';
        if (\local_ustar\accounts::participates((int)$USER->id) && !$DB->record_exists(\local_ustar\contributions::TABLE,
                ['userid'=>$USER->id,'category'=>'guide'])) {
            echo '<p>За первое прохождение и верный ответ · '.\local_ustar\contributions::rates()['guide'].' USCOIN</p>';
        }
        echo html_writer::link(new moodle_url('/local/ustar/guide.php',['slide'=>$current]),
            $current > 1 ? 'Продолжить обзор' : 'Быстрый обзор', ['class'=>'u-btn u-btn--primary']);
    } else {
        echo '<small>Экран '.$stage.' из '.$total.'</small><progress style="width:100%" value="'.$stage.'" max="'.$total.'"></progress>'
            .'<h2>'.s($title).'</h2><div class="d-flex flex-wrap align-items-center">';
        foreach ([$one,$two,$three] as $i=>$label) {
            echo ($i ? ' → ' : '').'<strong class="p-2 m-1 rounded" style="background:var(--u-brand,#8a2846);color:white">'.s($label).'</strong>';
        }
        echo '</div><p>'.s($text).'</p>'.html_writer::link(new moodle_url('/local/ustar/'.$link),'Открыть раздел ↗',['target'=>'_blank','rel'=>'noopener']);
        if ($stage < $current) {
            echo ' '.html_writer::link(new moodle_url('/local/ustar/guide.php',['slide'=>$stage+1]),'Далее',['class'=>'u-btn']);
        } else {
            echo '<form method="post" action="?slide='.$stage.'"><input type="hidden" name="sesskey" value="'.sesskey().'">';
            if ($stage === $total) {
                echo '<fieldset class="my-3"><legend>Когда начисляется награда за поручение с положительным тарифом?</legend>'
                    .'<label><input required type="radio" name="answer" value="sent"> При отправке отчёта</label> '
                    .'<label><input type="radio" name="answer" value="accepted"> После принятия</label></fieldset>';
            }
            echo '<button class="u-btn u-btn--primary">'.($stage===$total?'Проверить ответ':'Далее').'</button></form>';
        }
        if ($stage > 1) { echo html_writer::link(new moodle_url('/local/ustar/guide.php',['slide'=>$stage-1]),'Назад').' · '; }
        echo html_writer::link(new moodle_url('/local/ustar/guide.php'),'Все инструкции');
    }
    echo '</div></div></section>';
    if ($slide) {
        echo html_writer::end_div().$OUTPUT->footer();
        exit;
    }
}
echo html_writer::tag('p', 'Открывайте разделы по порядку. При первом посещении появятся подсказки. Ссылка повторного запуска позволяет вернуться к объяснению. Закрытие подсказки не завершает обучение и не начисляет награду.', ['class' => 'u-guide-intro']);
if ($role === '') { echo $OUTPUT->notification('Выйдите из режима «Просмотр как», чтобы пройти гид под своей учётной записью.', 'info'); }
foreach (\local_ustar\academy_guide::chapters($role) as $chapter) {
    echo html_writer::start_tag('section', ['class' => 'u-card u-guide-chapter']);
    echo html_writer::tag('h2', s($chapter['title']));
    echo html_writer::tag('p', s($chapter['goal']));
    if (!empty($chapter['entry'])) {
        echo html_writer::link(new moodle_url($chapter['entry']), 'Открыть раздел →', ['class' => 'u-btn u-btn--primary']);
    } else { echo html_writer::tag('p', s($chapter['how'])); }
    echo html_writer::start_tag('details', ['class' => 'u-guide-details']);
    echo html_writer::tag('summary', 'Прочитать инструкцию целиком');
    foreach ($chapter['steps'] as $step) {
        echo html_writer::tag('h3', s($step[1]));
        echo html_writer::tag('p', s($step[2]));
    }
    echo html_writer::end_tag('details');
    echo html_writer::end_tag('section');
}
echo html_writer::end_div();
echo $OUTPUT->footer();
