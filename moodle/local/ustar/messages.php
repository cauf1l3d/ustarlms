<?php
require_once(__DIR__ . '/../../config.php');

use local_ustar\{chat_channels, chat_folders, chat_preferences, chat_groups, chat_history, chat_input_error, chat_lists, chat_view, communication, task_files, workplace_color};
use local_ustar\task_workspace\discussion;

require_login();
$context = context_system::instance();
require_capability('local/ustar:use', $context);
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/ustar/messages.php'));
$PAGE->set_pagelayout('ustar');
$PAGE->add_body_class('u-messenger-page');
$PAGE->set_title('Сообщения | USTAR Academy');
$PAGE->set_heading('USTAR Academy');
$PAGE->requires->js(new moodle_url('/local/ustar/messages.js', ['v' => communication::ASSET_VERSION]));
$PAGE->requires->css(new moodle_url('/local/ustar/styles/workchat.css', ['v' => communication::ASSET_VERSION]));
$userid = (int)$USER->id;
$taskid = max(0, optional_param('taskid', 0, PARAM_INT));
$taskmode = $taskid || optional_param('taskchats', false, PARAM_BOOL);
$conversationid = $taskmode ? 0 : max(0, optional_param('conversationid', 0, PARAM_INT));
$channelmode = !$taskmode && (optional_param('channels', false, PARAM_BOOL)
    || ($conversationid && chat_channels::identify($conversationid)));

$focus = max(0, optional_param('focus', 0, PARAM_INT));
$before = $focus ? 0 : max(0, optional_param('before', 0, PARAM_INT));
$offset = $focus ? 0 : max(0, optional_param('offset', 0, PARAM_INT));
$listoffset = min(100000, max(0, optional_param('listoffset', 0, PARAM_INT)));
$q = core_text::substr(trim(optional_param('q', '', PARAM_TEXT)), 0, 120);
$find = $focus ? '' : core_text::substr(trim(optional_param('find', '', PARAM_TEXT)), 0, 120);
$notice = '';
$channelsettings = $channelmode && optional_param('channelsettings', false, PARAM_BOOL);
$channelnotice = '';
$channelerror = '';
$draft = '';
$requestid = '';
$available = !empty($CFG->messaging) && !\local_ustar\view_as::active() && \local_ustar\employment::is_active($userid);
$baseurl = new moodle_url('/local/ustar/messages.php');
$folders = $available ? chat_folders::read($userid) : [];
$folder = optional_param('folder', '', PARAM_ALPHANUM);
$folder = !$taskmode && !$channelmode && isset($folders[$folder]) ? $folder : '';
$listurl = $taskmode ? discussion::url() : ($channelmode ? chat_channels::url(0)
    : new moodle_url($baseurl, $folder ? ['folder' => $folder] : []));
$inboxaction = $_SERVER['REQUEST_METHOD'] === 'POST' ? optional_param('action', '', PARAM_ALPHA) : '';
$livesearch = $inboxaction === 'inboxsearch';
$inbox = $livesearch || $inboxaction === 'inbox';
if ($inbox) {
    require_sesskey();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!$available) {
        http_response_code(403);
        echo json_encode(['ok' => false]);
        exit;
    }
    \core\session\manager::write_close();
    // Read the list without opening a thread or acknowledging any messages.
    $taskid = $conversationid = 0;
}
if (!$inbox && $available && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $action = optional_param('action', '', PARAM_ALPHA);
    if ($channelsettings && $action === '') {
        $action = required_param('command', PARAM_ALPHA);
    }
    try {
        if ($action === 'send' && ($taskid || $conversationid)) {
            $draft = optional_param('message', '', PARAM_TEXT);
            $requestid = required_param('requestid', PARAM_ALPHANUMEXT);
            communication::send($userid, $conversationid, $draft, task_files::uploaded(), $requestid, $taskid, optional_param('replyto', 0, PARAM_INT));
        } else if ($action === 'chatmute' && ($taskid || $conversationid)) {
            chat_preferences::set_muted($userid, $conversationid, $taskid, required_param('muted', PARAM_BOOL));
        } else if (in_array($action, ['listpin', 'listunpin'], true) && ($taskid || $conversationid)) {
            chat_lists::change($userid, $conversationid, $taskid, $action === 'listpin');
            if (optional_param('fragment', false, PARAM_BOOL)) {
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
                echo json_encode(['ok' => true, 'pinned' => $action === 'listpin']);
                exit;
            }
        } else if ($channelmode && $action === 'channelcreate') {
            $conversationid = chat_channels::create($userid, required_param('name', PARAM_TEXT),
                optional_param_array('members', [], PARAM_INT), required_param('requestid', PARAM_ALPHANUM));
            redirect(chat_channels::url($conversationid, ['channelsettings' => 1]));
        } else if ($channelmode && $action === 'channelleave') {
            chat_channels::change($userid, $conversationid, $action, []);
            redirect(chat_channels::url(0));
        } else if ($channelmode && in_array($action, chat_channels::EDIT_ACTIONS, true)) {
            $channelsettings = true;
            if ($action === 'channelbulk' && !optional_param('confirmbulk', false, PARAM_BOOL)) {
                throw new chat_input_error('Подтвердите добавление сотрудников.');
            }
            $channelnotice = chat_channels::change($userid, $conversationid, $action,
                optional_param_array('members', [], PARAM_INT), optional_param('name', '', PARAM_TEXT));
        } else if (!$taskmode && !$channelmode && $action === 'start') {
            $conversationid = communication::start($userid, required_param('userid', PARAM_INT));
        } else if (!$taskmode && !$channelmode && $action === 'deletechat') {
            \local_ustar\chat_groups::delete_for_user($userid, $conversationid);
            redirect($baseurl);
        } else if (!$taskmode && $action === 'create') {
            $conversationid = chat_groups::create($userid, required_param('name', PARAM_TEXT),
                optional_param_array('members', [], PARAM_INT));
        } else if (!$taskmode && in_array($action, ['foldercreate', 'folderrename', 'folderdelete', 'foldermove', 'folderup', 'folderdown'], true)) {
            $targetfolder = $action === 'foldermove' ? optional_param('targetfolder', '', PARAM_ALPHANUM) : $folder;
            $folder = chat_folders::change($userid, $action, $targetfolder, $conversationid,
                optional_param('name', '', PARAM_TEXT), optional_param('foldercolor', null, PARAM_ALPHA),
                $action === 'folderrename' ? optional_param('folderhidden', false, PARAM_BOOL) : null);
            if ($action !== 'foldermove' || !$conversationid) {
                redirect(new moodle_url($baseurl, ['folderpanel' => 1] + ($folder ? ['folder' => $folder] : [])));
            }
        } else if (!$taskmode && in_array($action, ['rename', 'add', 'remove', 'transfer', 'avatar', 'clearavatar'], true)) {
            chat_groups::change($userid, $conversationid, $action, optional_param('name', '', PARAM_TEXT),
                optional_param_array('members', [], PARAM_INT), $action === 'avatar' ? task_files::uploaded('avatar') : []);
        } else {
            throw new invalid_parameter_exception('Неизвестное действие.');
        }
        if ($channelnotice === '') {
            redirect($taskid ? discussion::url($taskid) : communication::conversation_url($conversationid, $folder ? ['folder' => $folder] : []));
        }
    } catch (invalid_parameter_exception | required_capability_exception $e) {
        $notice = $e instanceof chat_input_error ? $e->notice : $e->getMessage();
        if ($channelsettings) {
            $channelerror = $notice;
        }
        if (in_array($action, ['listpin', 'listunpin'], true) && optional_param('fragment', false, PARAM_BOOL)) {
            http_response_code($e instanceof chat_input_error ? 400 : 403);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(['ok' => false, 'error' => $e instanceof chat_input_error ? $e->notice : 'Чат недоступен.']);
            exit;
        }
    }
}

$conversations = [];
$pins = $available && !$channelmode ? chat_lists::pins($userid)[$taskmode ? 'tasks' : 'dialogs'] : [];
if ($available) {
    $conversations = match (true) {
        $taskmode => discussion::inbox($userid, $listoffset, $q),
        $channelmode => chat_channels::list_for($userid, $q, $listoffset),
        $folder !== '' => communication::folder_conversations($userid, $folders[$folder]['ids'], $listoffset, $q),
        $q !== '' => communication::groups_by_title($userid, $q, $listoffset),
        default => communication::conversations($userid, chat_history::PAGE_SIZE + 1, $listoffset),
    };
}
$hasmorechats = count($conversations) > chat_history::PAGE_SIZE;
$conversations = array_slice($conversations, 0, chat_history::PAGE_SIZE);
if ($pins) {
    $pinnedrows = [];
    if (!$listoffset) {
        $ids = $folder !== '' ? array_intersect($pins, $folders[$folder]['ids']) : $pins;
        $rows = $taskmode ? discussion::inbox($userid, 0, $q, $pins) : communication::folder_conversations($userid, $ids, 0, $q);
        $pinnedrows = array_column($rows, null, 'id');
    }
    // Keep the original offset contract. Pinned rows are shown once, above the first page.
    $conversations = array_column($conversations, null, 'id');
    foreach (array_reverse($pins) as $id) {
        $row = $conversations[$id] ?? $pinnedrows[$id] ?? null;
        unset($conversations[$id]);
        if (!$listoffset && $row && ($q === '' || $taskmode || $folder !== '' || !empty($row['isgroup']))) {
            $row['pinned'] = true;
            $row['url'] ??= communication::conversation_url($id)->out(false);
            $conversations = [$id => $row] + $conversations;
        }
    }
    $conversations = array_values($conversations);
}
// Page each source independently. Only the authenticated member list can contribute channel rows.
if ($available && !$taskmode && !$channelmode && $folder === '') {
    $channels = chat_channels::list_for($userid, $q, $listoffset);
    $hasmorechats = $hasmorechats || count($channels) > chat_history::PAGE_SIZE;
    $combined = array_column($conversations, null, 'id');
    foreach (array_slice($channels, 0, chat_history::PAGE_SIZE) as $channel) {
        $combined[$channel['id']] = $channel;
    }
    $conversations = array_values($combined);
    usort($conversations, static function(array $a, array $b): int {
        $pinned = !empty($b['pinned']) <=> !empty($a['pinned']);
        return $pinned ?: (!empty($a['pinned']) ? 0 : (($b['timecreated'] ?? 0) <=> ($a['timecreated'] ?? 0)));
    });
}
$conversations = chat_lists::decorate_positions($conversations);
if ($folder !== '') {
    foreach ($conversations as &$row) {
        $row['url'] = communication::conversation_url($row['id'], ['folder' => $folder])->out(false);
    }
    unset($row);
}
$pageurl = static function (int $offset) use ($listurl, $q): string {
    $url = clone $listurl;
    $url->param('listoffset', max(0, $offset));
    if ($q !== '') {
        $url->param('q', $q);
    }
    return $url->out(false);
};
$listdata = [
    'conversations' => $conversations, 'hasconversations' => (bool)$conversations, 'hasmorechats' => $hasmorechats,
    'haspreviouschats' => $listoffset > 0, 'morechatsurl' => $pageurl($listoffset + chat_history::PAGE_SIZE),
    'previouschatsurl' => $pageurl($listoffset - chat_history::PAGE_SIZE),
    'taskmode' => $taskmode, 'channelmode' => $channelmode, 'folder' => $folder, 'filtered' => $q !== '', 'searchq' => $q,
    'listsearchlabel' => $taskmode ? 'Название задачи' : ($channelmode ? 'Название канала' : 'Имя, отдел, группа или канал'),
    'groupicon' => \local_ustar\ui::icon('team'), 'personicon' => \local_ustar\ui::icon('profile'),
];
$listdata['inboxversion'] = hash('sha256', serialize([$conversations, $hasmorechats, $folder, $q, $listoffset, $taskmode]));
$searchresults = [];
if (($livesearch || !$inbox) && $available && !$taskmode && !$channelmode && $folder === '' && $q !== '') {
    $searchresults = communication::search_users($userid, $q);
}
$searchdata = ['searchresults' => $searchresults, 'hassearchresults' => (bool)$searchresults,
    'showsearchchats' => !$searchresults || $hasmorechats || $conversations];
$output = $PAGE->get_renderer('local_ustar');
if ($inbox) {
    if ($livesearch) {
        $data = $listdata + $searchdata + ['sesskey' => sesskey(), 'messagesurl' => $baseurl->out(false)];
        echo json_encode(['ok' => true, 'html' => $output->render_from_template('local_ustar/chat_search_results', $data)],
            JSON_THROW_ON_ERROR);
        exit;
    }
    $same = optional_param('version', '', PARAM_ALPHANUM) === $listdata['inboxversion'];
    echo json_encode(['ok' => true, 'version' => $listdata['inboxversion'],
        'html' => $same ? null : $output->render_from_template('local_ustar/chat_inbox', $listdata)], JSON_THROW_ON_ERROR);
    exit;
}
$foldertabs = [];
$colorchoices = static fn(string $current): array => array_map(static fn(string $color, string $label): array => [
    'key' => $color, 'label' => $label, 'selected' => $color === $current,
], array_keys(workplace_color::OPTIONS), array_values(workplace_color::OPTIONS));
foreach ($folders as $id => $entry) {
    // PHP converts numeric preference keys to integers. Request identifiers remain strings.
    $foldertabs[] = ['color' => $entry['color'], 'hiddenfolder' => $entry['hidden'],
        'colors' => $colorchoices($entry['color']), 'folderid' => $id, 'foldername' => $entry['name'], 'active' => (string)$id === $folder,
        'assigned' => in_array($conversationid, $entry['ids'], true),
        'url' => (new moodle_url($baseurl, ['folder' => $id]))->out(false)];
}
$current = null;
$posturl = $taskid ? discussion::url($taskid) : communication::conversation_url($conversationid, $folder ? ['folder' => $folder] : []);
if ($available && ($taskid || $conversationid)) {
    try {
        $current = $taskid ? discussion::thread($userid, $taskid, $before, null, !$before && !$focus && $find === '', $find, [], $focus)
            : communication::conversation($userid, $conversationid, $offset, $before, $find, $focus);
        $current += ['muted' => chat_preferences::muted($userid, $conversationid, $taskid),
            'presence' => $taskid ? '' : chat_preferences::direct_presence($userid, $conversationid)];
        $current += ['find' => $find, 'searchurl' => $baseurl->out(false), 'resetfindurl' => $posturl->out(false)];
        if ($channelsettings && !empty($current['managechannel'])) {
            $current['channeleditor'] = chat_channels::editor($userid, $conversationid)
                + ['channelnotice' => $channelnotice, 'channelerror' => $channelerror];
            $notice = '';
        }
    } catch (invalid_parameter_exception $e) {
        $notice = 'Чат или страница истории недоступны.';
        $taskid = $conversationid = 0;
    }
}
$webpushkey = $available ? \local_ustar\webpush::public_key($userid) : '';
if ($webpushkey !== '') {
    $PAGE->requires->js(new moodle_url('/local/ustar/webpush.js', ['v' => \local_ustar\mobile_app::VERSION]));
}
$taskchatcount = 0;
if ($available && class_exists('\\local_ustar\\workplace_attention')) {
    try {
        $taskchatcount = \local_ustar\workplace_attention::taskchat_count($userid);
    } catch (Throwable $e) {
        // Keep the messenger available while the attention storage is being upgraded.
    }
}
$data = $listdata + chat_view::composer($posturl, $draft, $requestid) + $searchdata + [
    'taskchatcount' => $taskchatcount, 'hastaskchats' => $taskchatcount > 0,
    'taskchatbadge' => $taskchatcount > 99 ? '99+' : $taskchatcount,
    'webpushkey' => $webpushkey, 'webpushurl' => (new moodle_url('/local/ustar/webpush.php'))->out(false),
    'channelsettingsicon' => \local_ustar\ui::icon('settings', 'u-feature-icon'),
    'bellicon' => \local_ustar\ui::icon('bell'),
    'available' => $available, 'foldername' => $folders[$folder]['name'] ?? '',
    'foldertabs' => $foldertabs, 'hasfolders' => (bool)$folders,
    'visiblefolders' => array_values(array_filter($foldertabs, static fn(array $entry): bool => !$entry['hiddenfolder'])),
    'foldercolors' => $colorchoices('neutral'), 'openfolders' => (bool)$folder || optional_param('folderpanel', 0, PARAM_BOOL),
    'taskicon' => \local_ustar\ui::icon('check'), 'foldericon' => \local_ustar\ui::icon('folder'),
    'sidebaricon' => \local_ustar\ui::icon('sidebar'), 'plusicon' => \local_ustar\ui::icon('plus'),
    'viewerid' => $userid,
    'candeletechat' => !$taskmode && !$channelmode && $current !== null && $conversationid > 0
        && \core_message\api::can_delete_conversation($userid, $conversationid),
    'pinnable' => !$channelmode && $current !== null && (!$taskid || !empty($current['hasmessages'])),
    'currentpinned' => in_array($taskid ?: $conversationid, $pins, true),
    'notice' => $notice, 'taskid' => $taskid,
    'current' => $current, 'hascurrent' => $current !== null, 'conversationid' => $conversationid,
    'cancreate' => $available && !$channelmode && chat_groups::can_create($userid),
    'cancreatechannel' => $available && $channelmode && chat_groups::can_create($userid),
    'channelrequest' => bin2hex(random_bytes(16)), 'channelsurl' => chat_channels::url(0)->out(false),
    'chatdepartments' => array_values(\local_ustar\people::department_map(\local_ustar\structure::get(\local_ustar\structure::NAME_STRUCTURE))),
    'listurl' => $listurl->out(false), 'tasksurl' => discussion::url()->out(false),
    'messagesurl' => $baseurl->out(false), 'nativeurl' => (new moodle_url('/message/index.php'))->out(false),
    'messageicon' => \local_ustar\ui::icon('message', 'u-feature-icon'),
    'searchicon' => \local_ustar\ui::icon('search', 'u-feature-icon'),
];
echo $output->header();
echo $output->render_from_template('local_ustar/messages', $data);
echo $output->footer();
