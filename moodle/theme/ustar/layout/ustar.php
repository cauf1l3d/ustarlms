<?php
defined('MOODLE_INTERNAL') || die();

global $SITE, $USER, $CFG, $SESSION;

$context = context_system::instance();

/*
 * ------------------------------------------------------------
 * USTAR ACTIVITY RUNTIME
 * ------------------------------------------------------------
 *
 * The same shell is used for:
 *
 *   /local/ustar/... -> USTAR application pages
 *   /mod/...         -> real Moodle learning activities
 *
 * Activity pages have no "view" parameter, therefore they are
 * automatically treated as part of employee Learning.
 */

$pagepath =
    $PAGE->url
        ? (string)$PAGE->url->get_path()
        : '';

$isactivityruntime =
    strpos(
        $pagepath,
        '/mod/'
    ) === 0;


/*
 * ------------------------------------------------------------
 * USTAR COURSE RUNTIME
 * ------------------------------------------------------------
 *
 * Moodle uses a separate layout for /course/view.php.
 * Treat it as part of employee Learning as well.
 */

$iscourseruntime =
    $pagepath === '/course/view.php';


$islearningruntime =
    $isactivityruntime
    ||
    $iscourseruntime;


$view =
    optional_param(
        'view',
        $islearningruntime
            ? 'learning'
            : 'home',
        PARAM_ALPHANUMEXT
    );


/*
 * ------------------------------------------------------------
 * USTAR HR WORKSPACE
 * ------------------------------------------------------------
 */

$hrpages = [
    '/local/ustar/hr.php',
];

$positionpages = [
    '/local/ustar/positions.php',
    '/local/ustar/route_studio.php',
];

$materialpages = [
    '/local/ustar/course_studio.php',
    '/local/ustar/material.php',
    '/local/ustar/assessment_studio.php',
    '/local/ustar/materials.php',
    '/local/ustar/material_create.php',
    '/local/ustar/material_bulk.php',
    '/local/ustar/material_version.php',
    '/local/ustar/material_version_action.php',
    '/local/ustar/material_ack_export.php',
    '/local/ustar/materials_studio.php',
];

$operationpages = [
    '/local/ustar/operations.php',
    '/local/ustar/brand.php',
    '/local/ustar/game_studio.php',
    '/local/ustar/competition_studio.php',
    '/local/ustar/checklist_studio.php',
    '/local/ustar/stage6_status.php',
    '/local/ustar/reward_control.php',
];

$productgrowthpages = [
    '/local/ustar/games.php',
    '/local/ustar/game.php',
    '/local/ustar/achievements.php',
    '/local/ustar/checklists.php',
    '/local/ustar/team.php',
    '/local/ustar/executive.php',
    '/local/ustar/catalog.php',
    '/local/ustar/tasks.php',
    '/local/ustar/grades.php',
];

if (in_array($pagepath, $productgrowthpages, true)) {
    $view = 'career';
}

if ($pagepath === '/local/ustar/games.php' || $pagepath === '/local/ustar/game.php') { $view = 'games'; }
if ($pagepath === '/local/ustar/catalog.php') { $view = 'catalog'; }

$catalogunlocked =
    (class_exists('\\local_ustar\\catalog')
        && \local_ustar\catalog::can_manage((int)$USER->id))
    ||
    (class_exists('\\local_ustar\\catalog_mastery')
        && \local_ustar\catalog_mastery::has_access((int)$USER->id));

$cataloglabel =
    $catalogunlocked
        ? 'Каталог'
        : 'Каталог · закрыт';

if ($pagepath === '/local/ustar/team.php' || $pagepath === '/local/ustar/executive.php') { $view = 'team'; }
if ($pagepath === '/local/ustar/achievements.php') { $view = 'achievements'; }
if (in_array($pagepath, ['/local/ustar/tasks.php', '/local/ustar/notebook.php'], true)) { $view = 'tasks'; }
if (in_array($pagepath, ['/local/ustar/feed.php', '/local/ustar/feed_admin.php'], true)) { $view = 'feed'; }
if ($pagepath === '/local/ustar/grades.php') { $view = 'career'; }

if (in_array($pagepath, [
    '/local/ustar/profile.php',
    '/local/ustar/messages.php',
    '/local/ustar/notifications.php',
], true)) {
    $view = 'home';
}

$ishrworkspace = in_array(
    $pagepath,
    array_merge(
        $hrpages,
        $positionpages,
        $materialpages,
        $operationpages
    ),
    true
);


// Keep the employee rail on delegated catalog pages.
$catalogpage = in_array($pagepath, ['/local/ustar/materials.php', '/local/ustar/material.php',
    '/local/ustar/material_create.php', '/local/ustar/material_version.php', '/local/ustar/material_version_action.php'], true);
if ($catalogpage && !has_capability('local/ustar:hr', \context_system::instance())) {
    $ishrworkspace = false;
}

$icons = [
    'home' => '<svg class="u-icon u-navitem__icon" viewBox="0 0 24 24" aria-hidden="true">'
        . '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/><path d="M9 21v-7h6v7"/>'
        . '</svg>',

    'feed' => '<svg class="u-icon u-navitem__icon" viewBox="0 0 24 24" aria-hidden="true">'
        . '<rect x="3" y="4" width="18" height="16" rx="2"/>'
        . '<path d="M7 9h10M7 13h10M7 17h6"/>'
        . '</svg>',

    'learning' => '<svg class="u-icon u-navitem__icon" viewBox="0 0 24 24" aria-hidden="true">'
        . '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M4 4h16v16H6.5A2.5 2.5 0 0 1 4 17.5z"/>'
        . '</svg>',

    'knowledge' => '<svg class="u-icon u-navitem__icon" viewBox="0 0 24 24" aria-hidden="true">'
        . '<path d="M2 6.5A2.5 2.5 0 0 1 4.5 4H10a2 2 0 0 1 2 2v14a2 2 0 0 0-2-2H4.5A2.5 2.5 0 0 0 2 20.5z"/>'
        . '<path d="M22 6.5A2.5 2.5 0 0 0 19.5 4H14a2 2 0 0 0-2 2v14a2 2 0 0 1 2-2h5.5a2.5 2.5 0 0 1 2.5 2.5z"/>'
        . '</svg>',

    'game' => '<svg class="u-icon u-navitem__icon" viewBox="0 0 24 24" aria-hidden="true">'
        . '<path d="M8.5 8h7a5.5 5.5 0 0 1 5.3 7l-1 3.4a2.3 2.3 0 0 1-3.8 1l-2-1.8h-4l-2 1.8a2.3 2.3 0 0 1-3.8-1L3.2 15a5.5 5.5 0 0 1 5.3-7z"/>'
        . '<path d="M7 12h4M9 10v4M16.5 11.5h.01M18.5 13.5h.01"/>'
        . '</svg>',

    'growth' => '<svg class="u-icon u-navitem__icon" viewBox="0 0 24 24" aria-hidden="true">'
        . '<path d="M3 17 9 11l4 4 8-9"/><path d="M14 6h7v7"/>'
        . '</svg>',

    'search' => '<svg class="u-icon" viewBox="0 0 24 24" aria-hidden="true">'
        . '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.6-3.6"/>'
        . '</svg>',

    'bell' => '<svg class="u-icon" viewBox="0 0 24 24" aria-hidden="true">'
        . '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/>'
        . '<path d="M10 21h4"/>'
        . '</svg>',

    'message' => '<svg class="u-icon" viewBox="0 0 24 24" aria-hidden="true">'
        . '<path d="M4 5h16v11H8l-4 4z"/><path d="M8 9h8M8 12h5"/>'
        . '</svg>',

    'collapse' => '<svg class="u-icon" viewBox="0 0 24 24" aria-hidden="true">'
        . '<rect x="3" y="3" width="18" height="18" rx="2"/>'
        . '<path d="M9 3v18"/><path d="m15 9-3 3 3 3"/>'
        . '</svg>',

    'admin' => '<svg class="u-icon u-navitem__icon" viewBox="0 0 24 24" aria-hidden="true">'
        . '<circle cx="12" cy="12" r="3"/>'
        . '<path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-2.8 2.8-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.6V21h-4v-.1a1.7 1.7 0 0 0-1-1.6 1.7 1.7 0 0 0-1.9.3l-.1.1L4.2 17l.1-.1a1.7 1.7 0 0 0 .3-1.9A1.7 1.7 0 0 0 3 14H3v-4h.1a1.7 1.7 0 0 0 1.6-1 1.7 1.7 0 0 0-.3-1.9L4.2 7 7 4.2l.1.1a1.7 1.7 0 0 0 1.9.3A1.7 1.7 0 0 0 10 3h4a1.7 1.7 0 0 0 1 1.6 1.7 1.7 0 0 0 1.9-.3l.1-.1L19.8 7l-.1.1a1.7 1.7 0 0 0-.3 1.9 1.7 1.7 0 0 0 1.6 1h.1v4H21a1.7 1.7 0 0 0-1.6 1z"/>'
        . '</svg>',
];

$homeurl = new moodle_url('/local/ustar/home.php');
$academyhome = [
    'label' => 'Главная', 'short' => 'Главная', 'url' => $homeurl->out(false),
    'icon' => $icons['home'], 'active' => $pagepath === '/local/ustar/home.php' && $view === 'home',
];

if ($ishrworkspace) {

    $navitems = [
        $academyhome,
        [
            'label' =>
                'Сотрудники',

            'short' =>
                'Люди',

            'url' =>
                (
                    new moodle_url(
                        '/local/ustar/hr.php'
                    )
                )->out(false),

            'icon' =>
                $icons['home'],

            'active' =>
                in_array(
                    $pagepath,
                    $hrpages,
                    true
                ),
        ],

        [
            'label' =>
                'Модели должностей',

            'short' =>
                'Модели',

            'url' =>
                (
                    new moodle_url(
                        '/local/ustar/positions.php'
                    )
                )->out(false),

            'icon' =>
                $icons['learning'],

            'active' =>
                in_array(
                    $pagepath,
                    $positionpages,
                    true
                ),
        ],

        [
            'label' =>
                'Материалы',

            'short' =>
                'Материалы',

            'url' =>
                (
                    new moodle_url(
                        '/local/ustar/materials.php'
                    )
                )->out(false),

            'icon' =>
                $icons['knowledge'],

            'active' =>
                in_array(
                    $pagepath,
                    $materialpages,
                    true
                ),
        ],

        [
            'label' =>
                'Контроль',

            'short' =>
                'Контроль',

            'url' =>
                (
                    new moodle_url(
                        '/local/ustar/operations.php'
                    )
                )->out(false),

            'icon' =>
                $icons['growth'],

            'active' =>
                in_array(
                    $pagepath,
                    $operationpages,
                    true
                ),
        ],
    ];

} else {

    $navitems = [
        $academyhome,
        ['label'=>'Лента','short'=>'Лента','url'=>(new moodle_url('/local/ustar/feed.php'))->out(false),'icon'=>$icons['feed'],'active'=>$view==='feed'],
        ['label'=>'Обучение','short'=>'Учёба','url'=>(new moodle_url('/local/ustar/home.php',['view'=>'learning']))->out(false),'icon'=>$icons['learning'],'active'=>$view==='learning'],
        ['label'=>'Игры','short'=>'Игры','url'=>(new moodle_url('/local/ustar/games.php'))->out(false),'icon'=>$icons['game'],'active'=>$view==='games','mobile'=>false],
        ['label'=>'База знаний','short'=>'Знания','url'=>(new moodle_url('/local/ustar/knowledge.php',['view'=>'knowledge']))->out(false),'icon'=>$icons['knowledge'],'active'=>$view==='knowledge'],
        ['label'=>$cataloglabel,'short'=>'Каталог','url'=>(new moodle_url('/local/ustar/catalog.php'))->out(false),'icon'=>$icons['knowledge'],'active'=>$view==='catalog'],
        ['label'=>'Команда','short'=>'Команда','url'=>(new moodle_url('/local/ustar/team.php'))->out(false),'icon'=>$icons['growth'],'active'=>$view==='team'],
        ['label'=>'Достижения','short'=>'Рейтинг','url'=>(new moodle_url('/local/ustar/achievements.php'))->out(false),'icon'=>$icons['growth'],'active'=>$view==='achievements'],
        ['label'=>'Задачи','short'=>'Задачи','url'=>(new moodle_url('/local/ustar/tasks.php'))->out(false),'icon'=>$icons['growth'],'active'=>$view==='tasks'],
    ];
}

$pagelabels = [
    'home' => 'Главная',
    'feed' => 'Лента',
    'learning' => 'Обучение',
    'games' => 'Игры',
    'knowledge' => 'Знания',
    'career' => 'Развитие',
    'catalog' => 'Каталог',
    'team' => 'Команда',
    'achievements' => 'Достижения',
    'tasks' => 'Задачи',
];

$controlpagelabels = [
    '/local/ustar/library.php' => 'Библиотека',
    '/local/ustar/library_check.php' => 'Проверка знаний',
    '/local/ustar/library_manage.php' => 'Управление Библиотекой',
    '/local/ustar/reward_control.php' => 'Управление наградами',
    '/local/ustar/notebook.php' => 'Личный блокнот',
    '/local/ustar/hr.php' => 'Сотрудники',
    '/local/ustar/positions.php' => 'Модели должностей',
    '/local/ustar/route_studio.php' => 'Маршруты обучения',
    '/local/ustar/materials.php' => 'Материалы',
    '/local/ustar/material_create.php' => 'Новый материал',
    '/local/ustar/material_bulk.php' => 'Массовая загрузка',
    '/local/ustar/material_version.php' => 'Новая версия',
    '/local/ustar/material_version_action.php' => 'Версии',
    '/local/ustar/material_ack_export.php' => 'Журнал ознакомления',
    '/local/ustar/materials_studio.php' => 'Курсы, SCORM и аттестации',
    '/local/ustar/material_player.php' => 'Материал',
    '/local/ustar/operations.php' => 'Контроль',
    '/local/ustar/brand.php' => 'Оформление',
    '/local/ustar/game_studio.php' => 'Игровые задания',
    '/local/ustar/competition_studio.php' => 'Соревнования',
    '/local/ustar/checklist_studio.php' => 'Редактор чек-листов',
    '/local/ustar/stage6_status.php' => 'Состояние сервисов',
    '/local/ustar/games.php' => 'Игровые задания',
    '/local/ustar/game.php' => 'Игровые задания',
    '/local/ustar/achievements.php' => 'Достижения',
    '/local/ustar/checklists.php' => 'Чек-листы',
    '/local/ustar/team.php' => 'Команда',
    '/local/ustar/executive.php' => 'Руководство',
    '/local/ustar/catalog.php' => 'Каталог',
    '/local/ustar/tasks.php' => 'Задачи',
    '/local/ustar/feed.php' => 'Лента',
    '/local/ustar/feed_admin.php' => 'Настройки Ленты',
    '/local/ustar/grades.php' => 'Грейды',
    '/local/ustar/view_as.php' => 'Просмотр как',
    '/local/ustar/legacy.php' => 'Legacy UI',
    '/local/ustar/profile.php' => 'Личный кабинет',
    '/local/ustar/messages.php' => 'Сообщения',
    '/local/ustar/notifications.php' => 'Уведомления',
];

$pagelabel =
    $controlpagelabels[$pagepath]
    ?? ($pagelabels[$view] ?? 'USTAR Academy');

$firstname = trim((string)($USER->firstname ?? ''));
$lastname = trim((string)($USER->lastname ?? ''));

$initials = '';

if ($firstname !== '') {
    $initials .= core_text::strtoupper(
        core_text::substr($firstname, 0, 1)
    );
}

if ($lastname !== '') {
    $initials .= core_text::strtoupper(
        core_text::substr($lastname, 0, 1)
    );
}

if ($initials === '') {
    $initials = 'U';
}

$branding = [];

if (class_exists('\local_ustar\structure')) {
    try {
        $branding = \local_ustar\structure::get(
            \local_ustar\structure::NAME_BRANDING
        );
    } catch (\Throwable $e) {
        $branding = [];
    }
}

$brandname = trim((string)($branding['brandName'] ?? 'USTAR'));
$productname =
    $ishrworkspace
        ? 'Центр управления'
        : 'Академия';

$lightlogofile = __DIR__ . '/../pix/brand/logo-onlight.png';
$darklogofile = __DIR__ . '/../pix/brand/logo-ondark.png';

$brandlogo = is_readable($lightlogofile)
    ? $OUTPUT->image_url('brand/logo-onlight', 'theme_ustar')->out(false)
    : '';

$brandlogodark = is_readable($darklogofile)
    ? $OUTPUT->image_url('brand/logo-ondark', 'theme_ustar')->out(false)
    : $brandlogo;

$canadmin = is_siteadmin($USER)
    || has_capability('local/ustar:admin', $context);

$canhr = has_capability('local/ustar:hr', $context);
$isrecruiter = $canhr
    && class_exists('\\local_ustar\\hr_access')
    && \local_ustar\hr_access::is_recruiter((int)$USER->id);
$canexec = has_capability('local/ustar:executive', $context);
$canmanager = has_capability('local/ustar:viewteam', $context);

if ($canadmin) {
    $rolelabel = 'Администратор Академии';
} else if ($canhr) {
    $rolelabel = 'HR / Академия';
} else if ($canexec) {
    $rolelabel = 'Руководство';
} else if ($canmanager) {
    $rolelabel = 'Руководитель';
} else {
    $rolelabel = 'Сотрудник';
}


/*
 * ------------------------------------------------------------
 * POSITION-AWARE PRODUCT SHELL
 * ------------------------------------------------------------
 *
 * The USTAR position is the business identity shown to the user.
 * Protected workspaces still rely on Moodle capabilities.
 */
$positionlabel = '';
$positiondepartment = '';
try {
    if (class_exists('\local_ustar\position_access') && !empty($USER->id)) {
        $shellposition = \local_ustar\position_access::position_for_user((int)$USER->id);
        if ($shellposition) {
            $positionlabel = trim((string)($shellposition['name'] ?? ''));
            $positiondepartment = trim((string)($shellposition['department'] ?? ''));
        }
    }
} catch (\Throwable $e) {
    $positionlabel = '';
    $positiondepartment = '';
}

if (!$canadmin && $positionlabel !== '') {
    $rolelabel = $positionlabel;
}

/* HR always works in the HR shell, not in the generic employee shell. */
if (!$canadmin && $canhr) {
    $productname = 'HR / Академия';
    $homeurl = new moodle_url('/local/ustar/hr.php');
    $navitems = [
        $academyhome,
        ['label'=>'Панель HR','short'=>'HR','url'=>$homeurl->out(false),'icon'=>$icons['admin'],'active'=>in_array($pagepath,$hrpages,true)],
        ['label'=>'Лента','short'=>'Лента','url'=>(new moodle_url('/local/ustar/feed.php'))->out(false),'icon'=>$icons['feed'],'active'=>$view==='feed'],
        ['label'=>'Команда','short'=>'Команда','url'=>(new moodle_url('/local/ustar/team.php'))->out(false),'icon'=>$icons['growth'],'active'=>$view==='team'],
    ];
    if (!$isrecruiter) {
        $navitems[] = ['label'=>'Должности','short'=>'Должности','url'=>(new moodle_url('/local/ustar/positions.php'))->out(false),'icon'=>$icons['learning'],'active'=>in_array($pagepath,$positionpages,true)];
        $navitems[] = ['label'=>'Оргструктура','short'=>'Структура','url'=>(new moodle_url('/local/ustar/organization_settings.php'))->out(false),'icon'=>$icons['growth'],'active'=>$pagepath==='/local/ustar/organization_settings.php'];
    }
    $navitems = array_merge($navitems, [
        ['label'=>'Материалы','short'=>'Материалы','url'=>(new moodle_url('/local/ustar/materials.php'))->out(false),'icon'=>$icons['knowledge'],'active'=>in_array($pagepath,$materialpages,true)],
        ['label'=>'Контроль','short'=>'Контроль','url'=>(new moodle_url('/local/ustar/operations.php'))->out(false),'icon'=>$icons['growth'],'active'=>in_array($pagepath,$operationpages,true)],
        ['label'=>'Проверка аттестаций','short'=>'Проверка','url'=>(new moodle_url('/local/ustar/hr_quiz_grading.php'))->out(false),'icon'=>$icons['learning'],'active'=>in_array($pagepath,['/local/ustar/hr_quiz_grading.php','/local/ustar/hr_quiz_attempt.php'],true)],
        ['label'=>$cataloglabel,'short'=>'Каталог','url'=>(new moodle_url('/local/ustar/catalog.php'))->out(false),'icon'=>$icons['knowledge'],'active'=>$view==='catalog'],
        ['label'=>'Задачи','short'=>'Задачи','url'=>(new moodle_url('/local/ustar/tasks.php'))->out(false),'icon'=>$icons['growth'],'active'=>$view==='tasks'],
    ]);
}

/* Executive account opens on the company-level dashboard. */
if (!$canadmin && !$canhr && $canexec) {
    $productname = 'Панель руководства';
    $homeurl = new moodle_url('/local/ustar/executive.php');
    $navitems = [
        $academyhome,
        ['label'=>'Компания','short'=>'Компания','url'=>$homeurl->out(false),'icon'=>$icons['growth'],'active'=>$pagepath==='/local/ustar/executive.php'],
        ['label'=>'Лента','short'=>'Лента','url'=>(new moodle_url('/local/ustar/feed.php'))->out(false),'icon'=>$icons['feed'],'active'=>$view==='feed'],
        ['label'=>'Команда','short'=>'Команда','url'=>(new moodle_url('/local/ustar/team.php'))->out(false),'icon'=>$icons['growth'],'active'=>$view==='team' && $pagepath!=='/local/ustar/executive.php'],
        ['label'=>$cataloglabel,'short'=>'Каталог','url'=>(new moodle_url('/local/ustar/catalog.php'))->out(false),'icon'=>$icons['knowledge'],'active'=>$view==='catalog'],
        ['label'=>'Достижения','short'=>'Рейтинг','url'=>(new moodle_url('/local/ustar/achievements.php'))->out(false),'icon'=>$icons['growth'],'active'=>$view==='achievements'],
        ['label'=>'Задачи','short'=>'Задачи','url'=>(new moodle_url('/local/ustar/tasks.php'))->out(false),'icon'=>$icons['growth'],'active'=>$view==='tasks'],
    ];
}

/* Department heads get a manager-first shell while retaining learning tools. */
if (!$canadmin && !$canhr && !$canexec && $canmanager) {
    $productname = 'Панель руководителя';
    $homeurl = new moodle_url('/local/ustar/team.php');
    $navitems = [
        $academyhome,
        ['label'=>'Моя команда','short'=>'Команда','url'=>$homeurl->out(false),'icon'=>$icons['growth'],'active'=>$view==='team'],
        ['label'=>'Лента','short'=>'Лента','url'=>(new moodle_url('/local/ustar/feed.php'))->out(false),'icon'=>$icons['feed'],'active'=>$view==='feed'],
        ['label'=>'Обучение','short'=>'Учёба','url'=>(new moodle_url('/local/ustar/home.php',['view'=>'learning']))->out(false),'icon'=>$icons['learning'],'active'=>$view==='learning'],
        ['label'=>'Игры','short'=>'Игры','url'=>(new moodle_url('/local/ustar/games.php'))->out(false),'icon'=>$icons['game'],'active'=>$view==='games','mobile'=>false],
        ['label'=>$cataloglabel,'short'=>'Каталог','url'=>(new moodle_url('/local/ustar/catalog.php'))->out(false),'icon'=>$icons['knowledge'],'active'=>$view==='catalog'],
        ['label'=>'Достижения','short'=>'Рейтинг','url'=>(new moodle_url('/local/ustar/achievements.php'))->out(false),'icon'=>$icons['growth'],'active'=>$view==='achievements'],
        ['label'=>'База знаний','short'=>'Знания','url'=>(new moodle_url('/local/ustar/knowledge.php',['view'=>'knowledge']))->out(false),'icon'=>$icons['knowledge'],'active'=>$view==='knowledge'],
        ['label'=>'Задачи','short'=>'Задачи','url'=>(new moodle_url('/local/ustar/tasks.php'))->out(false),'icon'=>$icons['growth'],'active'=>$view==='tasks'],
    ];
}

// Visibility follows the same domain permission as the destination page.
if (class_exists('\\local_ustar\\reward_control')
        && \local_ustar\reward_control::can_manage((int)$USER->id)
        && !\local_ustar\view_as::active()) {
    if ($pagepath === '/local/ustar/reward_control.php') {
        foreach ($navitems as &$item) { $item['active'] = false; }
        unset($item);
    }
    $navitems[] = ['label' => 'Управление наградами', 'short' => 'Награды',
        'url' => (new moodle_url('/local/ustar/reward_control.php'))->out(false),
        'icon' => $icons['growth'], 'active' => $pagepath === '/local/ustar/reward_control.php'];
}

/*
 * ------------------------------------------------------------
 * USTAR ACTIVITY CONTEXT
 * ------------------------------------------------------------
 *
 * Moodle remains the activity runtime.
 * USTAR adds product navigation and a clear return path.
 */

$activityruntime =
    !empty($PAGE->cm)
    &&
    !empty($PAGE->course)
    &&
    (int)$PAGE->course->id !== SITEID;

$activitytitle = '';
$activitycourse = '';
$activitytype = '';
$activitybackurl = '';

if ($activityruntime) {

    $courseid =
        (int)$PAGE->course->id;

    $activitytitle =
        format_string(
            $PAGE->cm->name,
            true,
            [
                'context' =>
                    $PAGE->context,
            ]
        );

    $activitycourse =
        format_string(
            $PAGE->course->fullname,
            true,
            [
                'context' =>
                    context_course::instance(
                        $courseid
                    ),
            ]
        );

    try {

        $activitytype =
            get_string(
                'modulename',
                'mod_' . $PAGE->cm->modname
            );

    } catch (\Throwable $e) {

        $activitytype =
            core_text::strtoupper(
                (string)$PAGE->cm->modname
            );
    }

    $activitybackurl =
        (
            new moodle_url(
                '/local/ustar/home.php',
                [
                    'view' =>
                        'learning',

                    'courseid' =>
                        $courseid,

                ]
            )
        )->out(false);

    /*
     * Activity pages always belong to Learning in the
     * product navigation.
     */
    $pagelabel = 'Обучение';
}



/*
 * ------------------------------------------------------------
 * USTAR SCORM ROUTE CONTINUATION
 * ------------------------------------------------------------
 */
$ustarscormroute = false;
$ustarscormcmid = 0;

if (
    $pagepath === '/mod/scorm/player.php'
    &&
    !empty($SESSION->ustar_scorm_route)
    &&
    (int)($SESSION->ustar_scorm_route['cmid'] ?? 0) > 0
) {

    /*
     * player.php does not reliably expose $PAGE->cm at the
     * point where the USTAR layout is built. The route launcher
     * already stored the authoritative cmid in the session.
     */
    $ustarscormroute = true;
    $ustarscormcmid =
        (int)$SESSION->ustar_scorm_route['cmid'];

    $scormroutejs =
        $CFG->dirroot
        . '/local/ustar/scorm_route_return.js';

    $PAGE->requires->js(
        new moodle_url(
            '/local/ustar/scorm_route_return.js',
            [
                'v' =>
                    is_readable($scormroutejs)
                        ? filemtime($scormroutejs)
                        : time(),
            ]
        )
    );
}


$brandcss = '';
if (class_exists('\local_ustar\branding')) {
    try {
        $brandcss = \local_ustar\branding::inline_css();
    } catch (\Throwable $e) {
        $brandcss = '';
    }
}

$attentionactor = (int)$USER->id;
$attentionavailable = class_exists('\local_ustar\workplace_attention')
    && \local_ustar\workplace_attention::allowed($attentionactor);
$attentionstart = time();
$communicationcounts = ['messages' => 0, 'notifications' => 0, 'tasks' => 0];
if ($attentionavailable) {
    try {
        $communicationcounts = \local_ustar\workplace_attention::counts($attentionactor);
    } catch (\Throwable $e) {
        // The shell remains available while the storage is being upgraded.
    }
    $attentionversion = \local_ustar\workplace_attention::VERSION;
    $PAGE->requires->js(new moodle_url('/local/ustar/workplace_attention.js', ['v' => $attentionversion]));
    $PAGE->requires->css(new moodle_url('/local/ustar/styles/workplace_attention.css', ['v' => $attentionversion]));
}
$counter = static function(string $kind, string $label) use ($communicationcounts): array {
    $count = (int)$communicationcounts[$kind];
    return ['kind' => $kind, 'label' => $label, 'count' => $count, 'badge' => $count > 99 ? '99+' : $count];
};
// Layouts run after STATE_PRINTING_HEADER. Pass classes to body_attributes().
$widthclass = in_array($pagepath, ['/local/ustar/notebook.php', '/local/ustar/library.php', '/local/ustar/catalog.php', '/local/ustar/messages.php'], true)
    ? 'u-personal-wide' : 'u-standard-width';

$preset = (string)get_user_preferences('local_ustar_preset', 'graphite', (int)$USER->id);
if (!in_array($preset, ['yellow','graphite','ocean','forest','berry','sand','lavender','mint','coral','indigo','rose','ice'], true)) { $preset = 'graphite'; }

$PAGE->requires->js_call_amd('theme_ustar/shell', 'init');
if ($attentionavailable && !empty($CFG->messaging)) {
    $PAGE->requires->js(new moodle_url('/local/ustar/chat_presence.js', ['v' => '20261210']));
}


$viewasactive = class_exists('\local_ustar\view_as') && \local_ustar\view_as::active();
$viewasposition = '';
// A manager sees the decision queue even if their HR/executive role selects a different shell.
$canapprovegrades = !$viewasactive && \local_ustar\organization_model::is_manager((int)$USER->id);
if ($viewasactive) {
    $pid = \local_ustar\view_as::position_id();
    foreach ((\local_ustar\structure::get(\local_ustar\structure::NAME_STRUCTURE)['positions'] ?? []) as $vp) {
        if ((string)$vp['id'] === $pid) { $viewasposition = (string)$vp['name']; break; }
    }
}

if (class_exists('\local_ustar\employment') && !empty($USER->id)
        && \local_ustar\employment::resolve((int)$USER->id)['status'] === \local_ustar\employment::PENDING) {
    $homeurl = new moodle_url('/local/ustar/profile.php');
    $productname = 'Профиль · ожидает подтверждения';
    $navitems = [[
        'label' => 'Мой профиль', 'short' => 'Профиль', 'url' => $homeurl->out(false),
        'icon' => $icons['home'], 'active' => true,
    ]];
}

// One employee Library entry; authoring tools retain their own existing destinations.
if (get_config('local_ustar','library_rail') && class_exists('\\local_ustar\\library_access')
        && \local_ustar\library_access::eligible((int)$USER->id)) {
    $unified=[];$inserted=false;
    $libraryactive=in_array($pagepath,['/local/ustar/library.php','/local/ustar/library_check.php','/local/ustar/library_manage.php'],true);
    foreach ($navitems as $item) {
        $target=parse_url($item['url'],PHP_URL_PATH);
        if (in_array($target,['/local/ustar/knowledge.php','/local/ustar/catalog.php'],true)
                && !str_contains($item['url'],'editor=')) {
            if (!$inserted) { $unified[]=['label'=>'Библиотека','short'=>'Библиотека','url'=>(new moodle_url('/local/ustar/library.php'))->out(false),
                'icon'=>$icons['knowledge'],'active'=>$libraryactive];$inserted=true; }
            continue;
        }
        $unified[]=$item;
    }
    if (!$inserted) { $unified[]=['label'=>'Библиотека','short'=>'Библиотека','url'=>(new moodle_url('/local/ustar/library.php'))->out(false),
        'icon'=>$icons['knowledge'],'active'=>$libraryactive]; }
    if ($libraryactive) { foreach ($unified as &$item) { if ($item['label']!=='Библиотека') { $item['active']=false; } }unset($item); }
    $navitems=$unified;

    // Knowledge used to lead administrators to Materials. Keep that entrance
    // separate from the employee Library; the workspace already has its own rail.
    if ($canadmin && $canhr && !$viewasactive && !$ishrworkspace) {
        $navitems[] = ['label' => 'Центр управления', 'short' => 'Управление',
            'url' => (new moodle_url('/local/ustar/materials.php'))->out(false),
            'icon' => $icons['admin'], 'active' => false];
    }
}

$messengernav = [];
if ($attentionavailable && !empty($CFG->messaging)) {
    $messengernav = [
        'label' => 'Мессенджер', 'short' => 'Сообщения', 'icon' => $icons['message'],
        'url' => (new moodle_url('/local/ustar/messages.php'))->out(false),
        'active' => $pagepath === '/local/ustar/messages.php',
        'counter' => $counter('messages', 'Мессенджер'),
    ];
}
if ($attentionavailable) {
    $worknav = [];
    if (!$ishrworkspace) {
        if ($messengernav) {
            $worknav[] = $messengernav;
        }
        if (\local_ustar\task_workspace\service::available()) {
            $oncalendar = $pagepath === '/local/ustar/tasks.php' && optional_param('view', '', PARAM_ALPHA) === 'calendar';
            $worknav[] = [
                'label' => 'Календарь', 'short' => 'Календарь', 'icon' => \local_ustar\ui::icon('calendar'),
                'url' => (new moodle_url('/local/ustar/tasks.php',
                    ['view' => 'calendar', 'scope' => 'mine']))->out(false),
                'active' => $oncalendar, 'mobile' => false,
            ];
        }
    }
    foreach ($navitems as &$item) {
        if (parse_url($item['url'], PHP_URL_PATH) === '/local/ustar/tasks.php') {
            $item['icon'] = \local_ustar\ui::icon('check');
            $item['counter'] = $counter('tasks', 'Задачи');
            if (!empty($oncalendar)) {
                $item['active'] = false;
            }
        }
    }
    unset($item);
    if ($worknav) {
        array_splice($navitems, 1, 0, $worknav);
    }
}

if (!$viewasactive && has_capability('local/ustar:use', \context_system::instance())) {
    $feedback = ['label'=>'Инициативы и Обратная связь', 'short'=>'Обратная связь',
        'url'=>(new moodle_url('/local/ustar/contributions.php'))->out(false),
        'icon'=>\local_ustar\ui::icon('message'), 'active'=>$pagepath === '/local/ustar/contributions.php',
        'mobile'=>false];
    array_splice($navitems, min(4,count($navitems)), 0, [$feedback]);
}

// Keep individually delegated tools out of the four primary mobile slots.
if (!$canadmin && !$viewasactive && class_exists(\local_ustar\employee_roles::class)) {
    $paths = array_map(static fn($item) => parse_url($item['url'], PHP_URL_PATH), $navitems);
    foreach (\local_ustar\employee_roles::shortcuts((int)$USER->id) as $path => $label) {
        if (!in_array($path, $paths, true)) {
            $navitems[] = ['label' => $label, 'short' => $label, 'url' => (new moodle_url($path))->out(false),
                'icon' => $icons['admin'], 'active' => $path === '/local/ustar/materials.php' ? $catalogpage : $pagepath === $path, 'mobile' => false];
        }
    }
}

$mobilenavitems = array_values(array_filter($navitems, static function(array $item): bool {
    return !array_key_exists('mobile', $item) || !empty($item['mobile']);
}));
if (!$ishrworkspace && $messengernav) {
    $mobilenavitems = array_values(array_filter($mobilenavitems, static fn(array $item): bool =>
        !in_array(parse_url($item['url'], PHP_URL_PATH), ['/local/ustar/library.php', '/local/ustar/messages.php'], true)));
    $mobilenavitems = array_slice($mobilenavitems, 0, 3);
    if ($pagepath === '/local/ustar/messages.php') {
        foreach ($mobilenavitems as &$item) { $item['active'] = false; }
        unset($item);
    }
    $mobilenavitems[] = ['counter' => $counter('messages', 'Сообщения')] + $messengernav;
} else {
    $mobilenavitems = array_slice($mobilenavitems, 0, 4);
}

// Keep the bottom bar independent of the rail order and existing permissions.
$railorder = array_flip(['Главная', 'Мессенджер', 'Календарь', 'Задачи', 'Лента', 'Команда', 'Моя команда']);
usort($navitems, static fn($a, $b) => ($railorder[$a['label']] ?? 10) <=> ($railorder[$b['label']] ?? 10));

// Render the plugin's navigation presenter: this shell omits standard_footer_html.
$routecontinue = \local_ustar\route_continue::footer_button();
if (in_array($pagepath, ['/mod/page/view.php', '/mod/book/view.php', '/mod/resource/view.php', '/mod/folder/view.php'], true)) {
    $PAGE->requires->js(new moodle_url('/local/ustar/route_continue.js', ['v' => '20260911']));
}
if ($ustarscormroute) {
    $PAGE->requires->css(new moodle_url('/local/ustar/styles/route_flow.css', ['v' => '20260911']));
}

$guiderole = \local_ustar\academy_guide::role();
if ($guiderole !== '') {
    $guidecss = $CFG->dirroot . '/local/ustar/styles/academy_guide.css';
    $PAGE->requires->css(new moodle_url('/local/ustar/styles/academy_guide.css', [
        'v' => is_readable($guidecss) ? filemtime($guidecss) : '20260912',
    ]));
}

$templatecontext = [
    'harmony' => true,
    'designswitch' => false,
    'harmonyroot' => $CFG->wwwroot . '/theme/ustar/pix/brand',
    'canapprovegrades' => $canapprovegrades,
    'gradeapprovalsurl' => (new moodle_url('/local/ustar/grades.php', ['view' => 'team']))->out(false),
    'routecontinue' => $routecontinue,
    'profilesettingsurl' => (new moodle_url('/local/ustar/profile_settings.php'))->out(false),
    'logouturl' => (new moodle_url('/login/logout.php', ['sesskey' => sesskey()]))->out(false),
    'guiderole' => $guiderole,
    'guideurl' => (new moodle_url('/local/ustar/guide.php'))->out(false),
    'output' => $OUTPUT,

    'bodyattributes' =>
        $OUTPUT->body_attributes(
            $activityruntime
                ? [
                    'u-shell-page',
                    $widthclass,
                    'u-activity-runtime',
                ]
                : [
                    'u-shell-page',
                    $widthclass,
                ]
        )
        .
        (
            $ustarscormroute
                ? ' data-ustar-scorm-cmid="' . $ustarscormcmid . '"'
                    . ' data-ustar-scorm-launch="' . s((string)($SESSION->ustar_scorm_route['launchid'] ?? '')) . '"'
                    . ' data-ustar-scorm-status-url="'
                    . s(
                        (
                            new moodle_url(
                                '/local/ustar/scorm_route_status.php'
                            )
                        )->out(false)
                    )
                    . '"'
                    . ' data-ustar-route-url="'
                    . s(
                        (
                            new moodle_url(
                                '/local/ustar/route.php'
                            )
                        )->out(false)
                    )
                    . '"'
                : ''
        ),

    'brandname' => $brandname,
    'productname' => $productname,
    'brandlogo' => $brandlogo,
    'brandlogodark' => $brandlogodark,

    'pagelabel' => $pagelabel,
    'rolelabel' => $rolelabel,

    'activityruntime' =>
        $activityruntime,

    'activitytitle' =>
        $activitytitle,

    'activitycourse' =>
        $activitycourse,

    'activitytype' =>
        $activitytype,

    'activitybackurl' =>
        $activitybackurl,

    'fullname' => fullname($USER),
    'initials' => $initials,

    'navitems' => $navitems,
    'mobilenavitems' => $mobilenavitems,

    'homeurl' => $homeurl->out(false),

    'searchurl' => (
        new moodle_url('/local/ustar/knowledge.php', ['view' => 'knowledge'])
    )->out(false),

    'messagesurl' => (
        new moodle_url('/local/ustar/messages.php')
    )->out(false),

    'notificationsurl' => (
        new moodle_url('/local/ustar/notifications.php')
    )->out(false),

    'profileurl' => (
        new moodle_url('/local/ustar/profile.php')
    )->out(false),

    'attention' => $attentionavailable ? [
        'url' => (new moodle_url('/local/ustar/workplace_attention.php'))->out(false),
        'since' => $attentionstart, 'actor' => $attentionactor,
    ] : null,
    'messagecounter' => $counter('messages', 'Сообщения'),
    'notificationcounter' => $counter('notifications', 'Уведомления'),
    'taskmenucounter' => $counter('tasks', 'Все разделы Академии'),

    'brandcss' => $brandcss,
    'preset' => $preset,
    'searchapiurl' => (new moodle_url('/local/ustar/search_api.php'))->out(false),
    'prefurl' => (new moodle_url('/local/ustar/user_prefs.php'))->out(false),
    'sesskey' => sesskey(),

    'isadmin' => $canadmin,
    'canviewas' => $canadmin || has_capability('local/ustar:viewas', $context),
    'viewasactive' => $viewasactive,
    'viewasposition' => $viewasposition,
    'viewasurl' => (new moodle_url('/local/ustar/view_as.php'))->out(false),
    'canlegacy' => false,
    'legacyurl' => (new moodle_url('/local/ustar/legacy.php'))->out(false),
    'adminurl' => (
        new moodle_url('/admin/')
    )->out(false),

    'searchicon' => $icons['search'],
    'messageicon' => $icons['message'],
    'bellicon' => $icons['bell'],
    'collapseicon' => $icons['collapse'],
    'adminicon' => $icons['admin'],
];

// The custom shell does not render Moodle's standard user navigation where
// tool_usertours normally bootstraps itself. Keep the native engine and start
// its normal AMD bootstrap explicitly once for eligible USTAR users.
if ($guiderole !== '' && class_exists('\\tool_usertours\\helper')) {
    \tool_usertours\helper::bootstrap();
}

echo $OUTPUT->render_from_template(
    'theme_ustar/shell',
    $templatecontext
);
