<?php
require_once(__DIR__ . '/../../config.php');

require_login();
$context = context_system::instance();
// Image URLs and catalog presenters may initialise the renderer. Configure the page first.
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/ustar/catalog.php'));
$PAGE->set_pagelayout('ustar');
$PAGE->set_title('Каталог товаров | USTAR Academy');
$PAGE->set_heading('USTAR Academy');
$PAGE->requires->css(new moodle_url('/local/ustar/stage6.css'));
$canmanage = \local_ustar\catalog::can_manage((int)$USER->id);
if (!$canmanage) {
    require_capability('local/ustar:use', $context);
}

if ($_SERVER['REQUEST_METHOD']==='GET' && get_config('local_ustar','library_rail')
        && !optional_param('editor',0,PARAM_BOOL) && !optional_param('edit',0,PARAM_INT)) {
    redirect(new moodle_url('/local/ustar/library.php',['tab'=>'catalog',
        'parent'=>optional_param('parent',0,PARAM_INT),'product'=>optional_param('product',0,PARAM_INT),'q'=>optional_param('q','',PARAM_TEXT)]));
}

$notice = '';
$failedinput = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    \local_ustar\view_as::assert_writable();
    if (!$canmanage) {
        throw new required_capability_exception($context, 'local/ustar:managecatalog', 'nopermissions', '');
    }
    $action = required_param('catalogaction', PARAM_ALPHANUMEXT);
    try {
        if ($action === 'save') {
            $id = optional_param('id', 0, PARAM_INT);
            $uploads = [];
            if (!empty($_FILES['imagefile']['name'])) {
                $uploads[\local_ustar\catalog::FILEAREA_IMAGE] = $_FILES['imagefile'];
            }
            if (!empty($_FILES['sourcefile']['name'])) {
                $uploads[\local_ustar\catalog::FILEAREA_SOURCE] = $_FILES['sourcefile'];
            }
            $record = \local_ustar\catalog::save($id, $_POST, (int)$USER->id, $uploads);
            redirect(new moodle_url('/local/ustar/catalog.php', ['editor'=>1,'edit' => (int)$record->id, 'saved' => 1]));
        }
        if ($action === 'archive') {
            \local_ustar\catalog::archive(
                required_param('id', PARAM_INT), (int)$USER->id, required_param('expectedmodified', PARAM_INT)
            );
            redirect(new moodle_url('/local/ustar/catalog.php', ['archived' => 1]));
        }
    } catch (\Throwable $e) {
        $notice = $e->getMessage();
        if ($action === 'save') {
            $failedinput = $_POST;
            if ($e instanceof \invalid_parameter_exception && \local_ustar\catalog::available()) {
                $issue = \local_ustar\catalog::parent_issue(optional_param('parentid', 0, PARAM_INT),
                    optional_param('itemtype', '', PARAM_ALPHA), optional_param('id', 0, PARAM_INT));
                if ($issue !== '') { $notice = $issue; }
            }
        }
    }
}

if (!$canmanage && !\local_ustar\catalog_mastery::has_access((int)$USER->id)) {
    $output = $PAGE->get_renderer('local_ustar');
    echo $output->header();
    echo $output->render_from_template('local_ustar/catalog_locked', [
        'learningurl' => (new moodle_url('/local/ustar/home.php', ['view' => 'learning']))->out(false),
        'examurl' => (new moodle_url('/local/ustar/route.php'))->out(false),
    ]);
    echo $output->footer();
    exit;
}

$parent = optional_param('parent', 0, PARAM_INT);
$product = optional_param('product', 0, PARAM_INT);
$q = trim(optional_param('q', '', PARAM_TEXT));
$edit = optional_param('edit', 0, PARAM_INT);
$editoropen = $canmanage && ($edit > 0 || optional_param('editor', 0, PARAM_BOOL) || $failedinput !== null);

$current = $parent ? \local_ustar\catalog::get($parent) : null;
$detail = $product ? \local_ustar\catalog::view($product) : null;
$page = max(0, min(1000000, optional_param('page', 0, PARAM_INT)));
$items = $editoropen ? [] : \local_ustar\catalog::browse($q !== '' ? null : ($parent ?: null), $q, $page * 24, 25);
$hasnext = count($items) > 24;
if ($hasnext) {
    array_pop($items);
}
$pageparams = ['parent' => $parent, 'q' => $q, 'product' => $product];
$stats = \local_ustar\catalog::stats();
$breadcrumbs = [];
if ($current) {
    $breadcrumbs = \local_ustar\catalog::ancestors((int)$current->id);
}
if ($detail && !empty($detail['parentid'])) {
    $breadcrumbs = \local_ustar\catalog::ancestors((int)$detail['id']);
}

$data = [
    'q' => $q,
    'items' => $items,
    'prevpage' => $page ? (new moodle_url('/local/ustar/catalog.php', $pageparams + ['page' => $page - 1]))->out(false) : '',
    'nextpage' => $hasnext ? (new moodle_url('/local/ustar/catalog.php', $pageparams + ['page' => $page + 1]))->out(false) : '',
    'hasitems' => !empty($items),
    'title' => $current ? format_string($current->title) : 'Каталог товаров',
    'subtitle' => $current
        ? 'Товарные знания по выбранному разделу.'
        : 'Рабочий ассортимент: товары, материалы и проверки знаний для торгового зала.',
    'rooturl' => (new moodle_url('/local/ustar/catalog.php'))->out(false),
    'breadcrumbs' => $breadcrumbs,
    'hasbreadcrumbs' => !empty($breadcrumbs),
    'detail' => $detail,
    'hasdetail' => (bool)$detail,
    'canmanage' => $canmanage,
    'editoropen' => $editoropen,
    'editorurl' => (new moodle_url('/local/ustar/catalog.php', ['editor'=>1,'parent'=>$parent]))->out(false),
    'manageurl' => (new moodle_url('/local/ustar/catalog.php', ['editor'=>1]))->out(false) . '#catalog-records',
    'editurl' => $detail ? (new moodle_url('/local/ustar/catalog.php',
        ['editor'=>1, 'edit' => (int)$detail['id']]))->out(false) . '#catalog-editor' : '',
    'fallbackimage' => $OUTPUT->image_url('brand/ustar-course-placeholder', 'theme_ustar')->out(false),
    'catalogicon' => \local_ustar\ui::icon('knowledge', 'u-feature-icon'),
    'stats' => [
        'groups' => (int)$stats['groups'],
        'subgroups' => (int)$stats['subgroups'],
        'cards' => (int)$stats['cards'],
        'products' => (int)$stats['products'],
        'assessments' => (int)$stats['assessments'],
    ],
    'searching' => $q !== '',
];


$output = $PAGE->get_renderer('local_ustar');
echo $output->header();
if ($notice !== '') {
    echo $OUTPUT->notification(s($notice), 'notifyproblem');
}
if (optional_param('saved', 0, PARAM_BOOL)) {
    echo $OUTPUT->notification('Карточка каталога сохранена.', 'notifysuccess');
}
if (optional_param('archived', 0, PARAM_BOOL)) {
    echo $OUTPUT->notification('Карточка перенесена в архив. История сохранена.', 'notifysuccess');
}
echo $output->render_from_template('local_ustar/catalog', $data);

if ($editoropen) {
    $records = \local_ustar\catalog::editor_records((int)$USER->id);
    $editing = null;
    foreach ($records as $record) {
        if ((int)$record->id === $edit) {
            $editing = $record;
            break;
        }
    }
    if ($failedinput !== null) {
        // Keep the submitted revision: a retry must not silently overwrite a concurrent edit.
        $editing = (object)['id' => (int)($failedinput['id'] ?? 0),
            'timemodified' => (int)($failedinput['expectedmodified'] ?? 0)];
    }
    $value = static function(string $name, string $default = '') use ($editing, $failedinput): string {
        if ($failedinput !== null && isset($failedinput[$name]) && is_scalar($failedinput[$name])) {
            return (string)$failedinput[$name];
        }
        return $editing && isset($editing->$name) ? (string)$editing->$name : $default;
    };
    $currenttype = $value('itemtype', \local_ustar\catalog::TYPE_GROUP);
    $currentparent = (int)$value('parentid', (string)$parent);
    $attributes = $value('attributesjson');
    if ($attributes !== '') {
        $decoded = json_decode($attributes, true);
        if (is_array($decoded)) {
            $attributes = implode("\n", array_map(
                static fn($key, $item): string => $key . ': ' . (is_scalar($item) ? $item : ''),
                array_keys($decoded), array_values($decoded)
            ));
        }
    }
    if ($failedinput !== null) { $attributes = $value('attributes'); }
    echo html_writer::start_tag('section', ['class' => 'u-catalog-editor', 'id' => 'catalog-editor',
        'aria-label' => 'Редактор каталога']);
    echo html_writer::tag('h2', $editing ? 'Редактирование карточки' : 'Новая карточка каталога');
    echo html_writer::tag('p', 'Начните с типа и места в каталоге. Затем добавьте описание и файлы. История изменений сохраняется.');
    echo html_writer::start_tag('form', ['method' => 'post', 'enctype' => 'multipart/form-data', 'action' => (new moodle_url('/local/ustar/catalog.php'))->out(false)]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'catalogaction', 'value' => 'save']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $editing ? (int)$editing->id : 0]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'expectedmodified', 'value' => $editing ? (int)$editing->timemodified : 0]);
    echo html_writer::start_tag('fieldset', ['class' => 'u-catalog-editor__group']);
    echo html_writer::tag('legend', '1. Место в каталоге');
    echo html_writer::tag('label', 'Название', ['for' => 'catalog-title']);
    echo html_writer::empty_tag('input', ['type' => 'text', 'id' => 'catalog-title', 'name' => 'title', 'required' => 'required', 'maxlength' => 255, 'value' => $value('title'), 'class' => 'form-control']);
    echo html_writer::tag('label', 'Тип карточки', ['for' => 'catalog-type']);
    $options = [
        \local_ustar\catalog::TYPE_GROUP => 'Раздел',
        \local_ustar\catalog::TYPE_SUBGROUP => 'Категория',
        \local_ustar\catalog::TYPE_PRODUCT => 'Товар',
        \local_ustar\catalog::TYPE_MATERIAL => 'Материал',
        \local_ustar\catalog::TYPE_ASSESSMENT => 'Проверка знаний',
    ];
    echo html_writer::select($options, 'itemtype', $currenttype, false, ['id' => 'catalog-type', 'class' => 'form-select']);
    echo html_writer::tag('label', 'Место в каталоге', ['for' => 'catalog-parent']);
    $parenttype = \local_ustar\catalog::parent_type($currenttype);
    $parentoptions = [0 => ['label' => 'Корень каталога', 'type' => '']];
    $parentmap = [];
    foreach ($options as $type => $label) { $parentmap[$type] = \local_ustar\catalog::parent_type($type); }
    $parentlabels = [];
    foreach ($records as $candidate) { $parentlabels[(int)$candidate->id] = format_string((string)$candidate->title); }
    foreach ($records as $candidate) {
        if ($editing && (int)$candidate->id === (int)$editing->id) { continue; }
        if (empty($candidate->active) || !in_array($candidate->itemtype,
                [\local_ustar\catalog::TYPE_GROUP, \local_ustar\catalog::TYPE_SUBGROUP], true)) { continue; }
        $parentoptions[(int)$candidate->id] = ['type' => (string)$candidate->itemtype,
            'label' => ((string)$candidate->itemtype === \local_ustar\catalog::TYPE_SUBGROUP
                && isset($parentlabels[(int)$candidate->parentid]) ? $parentlabels[(int)$candidate->parentid] . ' / ' : '')
                . $parentlabels[(int)$candidate->id]];
    }
    $currentvalid = isset($parentoptions[$currentparent]) && $parentoptions[$currentparent]['type'] === $parenttype;
    echo html_writer::start_tag('select', ['id' => 'catalog-parent', 'name' => 'parentid', 'class' => 'form-select',
        'required' => 'required', 'aria-describedby' => 'catalog-parent-hint']);
    echo html_writer::tag('option', '— Выберите место —', ['value' => '', 'data-parent-placeholder' => '1']
        + (!$currentvalid ? ['selected' => 'selected'] : []));
    foreach ($parentoptions as $id => $entry) {
        $attrs = ['value' => $id, 'data-parent-type' => $entry['type']];
        if ($entry['type'] !== $parenttype) { $attrs += ['disabled' => 'disabled', 'hidden' => 'hidden']; }
        if ($currentvalid && $id === $currentparent) { $attrs['selected'] = 'selected'; }
        echo html_writer::tag('option', s($entry['label']), $attrs);
    }
    echo html_writer::end_tag('select');
    echo html_writer::tag('p', 'Раздел → категория → товар, материал или проверка знаний.',
        ['id' => 'catalog-parent-hint', 'aria-live' => 'polite']);
    $PAGE->requires->js_init_code('(' . <<< 'JS'
function(parentTypes) {
    const kind = document.getElementById('catalog-type');
    const parent = document.getElementById('catalog-parent');
    const hint = document.getElementById('catalog-parent-hint');
    if (!kind || !parent || !hint) { return; }
    const update = () => {
        const required = parentTypes[kind.value];
        const previous = parent.value;
        let count = 0;
        for (const option of parent.options) {
            if (option.hasAttribute('data-parent-placeholder')) { continue; }
            const allowed = option.dataset.parentType === required;
            option.disabled = !allowed;
            option.hidden = !allowed;
            if (allowed) { count++; }
        }
        const selected = Array.from(parent.options).find(option => option.value === previous && !option.disabled);
        parent.value = required === '' ? '0' : (selected ? previous : '');
        hint.textContent = required === '' ? 'Раздел размещается в корне каталога.'
            : (required === 'group' ? 'Выберите раздел для категории.' : 'Выберите категорию для карточки.');
        if (!count) { hint.textContent += ' Сначала создайте ' + (required === 'group' ? 'раздел.' : 'категорию.'); }
    };
    kind.addEventListener('change', update);
    update();
}
JS
        . ')(' . json_encode($parentmap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');');
    echo html_writer::end_tag('fieldset');
    echo html_writer::start_tag('fieldset', ['class' => 'u-catalog-editor__group']);
    echo html_writer::tag('legend', '2. Описание и свойства');
    echo html_writer::tag('label', 'Краткое описание', ['for' => 'catalog-summary']);
    echo html_writer::tag('textarea', s($value('summary')), ['id' => 'catalog-summary', 'name' => 'summary', 'rows' => 2, 'class' => 'form-control']);
    echo html_writer::tag('label', 'Полное описание', ['for' => 'catalog-description']);
    echo html_writer::tag('textarea', s($value('description')), ['id' => 'catalog-description', 'name' => 'description', 'rows' => 5, 'class' => 'form-control']);
    echo html_writer::tag('label', 'Артикул', ['for' => 'catalog-sku']);
    echo html_writer::empty_tag('input', ['type' => 'text', 'id' => 'catalog-sku', 'name' => 'sku', 'value' => $value('sku'), 'class' => 'form-control']);
    echo html_writer::tag('label', 'Свойства: по одному в строке «Название: значение»', ['for' => 'catalog-attributes']);
    echo html_writer::tag('textarea', s($attributes), ['id' => 'catalog-attributes', 'name' => 'attributes', 'rows' => 4, 'class' => 'form-control']);
    echo html_writer::end_tag('fieldset');
    echo html_writer::start_tag('fieldset', ['class' => 'u-catalog-editor__group']);
    echo html_writer::tag('legend', '3. Изображение и файл');
    echo html_writer::tag('label', 'Ссылка на изображение (необязательно)', ['for' => 'catalog-image-url']);
    echo html_writer::empty_tag('input', ['type' => 'url', 'id' => 'catalog-image-url', 'name' => 'imageurl', 'value' => $value('imageurl'), 'class' => 'form-control']);
    echo html_writer::tag('label', 'Или загрузите изображение', ['for' => 'catalog-image-file']);
    echo html_writer::empty_tag('input', ['type' => 'file', 'id' => 'catalog-image-file', 'name' => 'imagefile', 'accept' => 'image/jpeg,image/png,image/webp,image/gif']);
    echo html_writer::tag('label', 'Исходный файл карточки (необязательно)', ['for' => 'catalog-source-file']);
    echo html_writer::empty_tag('input', ['type' => 'file', 'id' => 'catalog-source-file', 'name' => 'sourcefile']);
    echo html_writer::end_tag('fieldset');
    echo html_writer::tag('label', 'Порядок показа', ['for' => 'catalog-sort']);
    echo html_writer::empty_tag('input', ['type' => 'number', 'id' => 'catalog-sort', 'name' => 'sortorder', 'value' => $value('sortorder', '0'), 'class' => 'form-control']);
    echo html_writer::empty_tag('input', ['type' => 'submit', 'value' => 'Сохранить карточку', 'class' => 'u-btn u-btn--primary']);
    echo html_writer::end_tag('form');
    if ($editing && (int)$editing->id > 0) {
        echo html_writer::start_tag('form', ['method' => 'post', 'action' => (new moodle_url('/local/ustar/catalog.php'))->out(false)]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'catalogaction', 'value' => 'archive']);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => (int)$editing->id]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'expectedmodified', 'value' => (int)$editing->timemodified]);
        echo html_writer::empty_tag('input', ['type' => 'submit', 'value' => 'Архивировать карточку', 'class' => 'u-btn u-btn--secondary']);
        echo html_writer::end_tag('form');
    }
    echo html_writer::tag('p', html_writer::link(new moodle_url('/local/ustar/catalog.php',['editor'=>1]), 'Создать новую карточку', ['class' => 'u-btn']));
    echo html_writer::tag('h3', 'Карточки каталога', ['id'=>'catalog-records']);
    echo html_writer::start_tag('ul', ['class' => 'u-catalog-editor__list']);
    foreach ($records as $record) {
        echo html_writer::tag('li', html_writer::link(
            new moodle_url('/local/ustar/catalog.php', ['editor'=>1, 'edit' => (int)$record->id]),
            format_string((string)$record->title) . ' · ' . s((string)$record->itemtype)
        ));
    }
    echo html_writer::end_tag('ul');
    echo html_writer::end_tag('section');
}
echo $output->footer();
