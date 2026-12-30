<?php
define('AJAX_SCRIPT', true);
require_once(__DIR__ . '/../../config.php');

use local_ustar\{chat_actions, chat_channels, chat_preferences, chat_reactions, chat_history, chat_input_error, chat_receipt_view, communication, task_files};
use local_ustar\task_workspace\discussion;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}
$context = context_system::instance();
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/ustar/messages_api.php'));
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$postlimit = get_real_size(ini_get('post_max_size'));
if ($postlimit > 0 && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $postlimit) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => 'Размер запроса превышает лимит сервера. Отправьте файлы отдельно.']);
    exit;
}
try {
    require_login();
    require_capability('local/ustar:use', $context);
    require_sesskey();
    $userid = (int)$USER->id;
    $action = required_param('action', PARAM_ALPHA);
    // Native messages, read receipts and uploads use DB/locks. They do not save browser session data.
    \core\session\manager::write_close();
    if ($action === 'department') {
        echo json_encode(['ok' => true, 'users' => communication::department_users($userid, required_param('departmentid', PARAM_ALPHANUMEXT))]);
        exit;
    }
    if ($action === 'search') {
        echo json_encode(['ok' => true, 'users' => communication::search_users($userid, required_param('q', PARAM_TEXT))]);
        exit;
    }
    if ($action === 'channelpeople') {
        $id = max(0, optional_param('conversationid', 0, PARAM_INT));
        echo json_encode(['ok' => true, 'users' => chat_channels::invite_candidates(
            $userid, $id, required_param('q', PARAM_TEXT))], JSON_THROW_ON_ERROR);
        exit;
    }
    if ($action === 'channelsettings') {
        $id = required_param('conversationid', PARAM_INT);
        $command = optional_param('command', '', PARAM_ALPHA);
        $notice = '';
        if ($command !== '') {
            if (!in_array($command, chat_channels::EDIT_ACTIONS, true)) {
                throw new chat_input_error('Неизвестное действие.');
            }
            if ($command === 'channelbulk' && !optional_param('confirmbulk', false, PARAM_BOOL)) {
                throw new chat_input_error('Подтвердите добавление сотрудников.');
            }
            $notice = chat_channels::change($userid, $id, $command, optional_param_array('members', [], PARAM_INT),
                optional_param('name', '', PARAM_TEXT));
        }
        $editor = chat_channels::editor($userid, $id);
        $html = $PAGE->get_renderer('local_ustar')->render_from_template('local_ustar/chat_channel_editor', $editor);
        echo json_encode(['ok' => true, 'html' => $html, 'title' => $editor['channelname'], 'notice' => $notice],
            JSON_THROW_ON_ERROR);
        exit;
    }
    if ($action === 'activity') {
        chat_preferences::record_activity($userid);
        echo json_encode(['ok' => true]);
        exit;
    }
    if (!in_array($action, ['send', 'poll', 'edit', 'pin', 'unpin', 'receipt', 'react', 'chatmute'], true)) {
        throw new invalid_parameter_exception('Неизвестное действие.');
    }
    $conversationid = optional_param('conversationid', 0, PARAM_INT);
    $taskid = optional_param('taskid', 0, PARAM_INT);
    if (($taskid > 0) === ($conversationid > 0) || $taskid < 0 || $conversationid < 0) {
        throw new invalid_parameter_exception('Выберите чат.');
    }
    if ($action === 'chatmute') {
        $mute = required_param('muted', PARAM_BOOL);
        chat_preferences::set_muted($userid, $conversationid, $taskid, $mute);
        echo json_encode(['ok' => true, 'muted' => $mute]);
        exit;
    }
    if ($action === 'react') {
        $messageid = required_param('messageid', PARAM_INT);
        chat_reactions::set($userid, $conversationid, $taskid, $messageid, optional_param('reaction', '', PARAM_TEXT));
        echo json_encode(['ok' => true, 'reactions' => chat_reactions::states($userid, [$messageid])[$messageid] ?? []]);
        exit;
    }
    if ($action === 'receipt') {
        $details = chat_receipt_view::details($userid, $conversationid, $taskid, required_param('messageid', PARAM_INT));
        echo json_encode(['ok' => true] + $details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        exit;
    }
    $delta = optional_param('delta', false, PARAM_BOOL);
    $known = $delta ? optional_param_array('known', [], PARAM_INT) : [];
    $revisions = $delta ? optional_param_array('revisions', [], PARAM_INT) : [];
    $quotes = $delta ? optional_param_array('quotes', [], PARAM_INT) : [];
    if (max(count($known), count($revisions), count($quotes)) > chat_history::PAGE_SIZE) {
        throw new invalid_parameter_exception('Некорректная страница чата.');
    }
    if ($action === 'send') {
        communication::send($userid, $conversationid, optional_param('message', '', PARAM_TEXT), task_files::uploaded(),
            required_param('requestid', PARAM_ALPHANUMEXT), $taskid, optional_param('replyto', 0, PARAM_INT));
    } else if ($action !== 'poll') {
        chat_actions::mutate($userid, $conversationid, $taskid, $action, required_param('messageid', PARAM_INT),
            optional_param('message', '', PARAM_TEXT), optional_param('revision', 0, PARAM_INT));
    }
    $read = $action === 'send' || optional_param('read', false, PARAM_BOOL);
    if ($taskid) {
        $thread = discussion::thread($userid, $taskid, 0, $delta ? $known : null, $read || !$delta, '', $revisions, 0, $quotes);
    } else {
        $thread = $delta ? communication::update($userid, $conversationid, $known, $read, $revisions, $quotes)
            : communication::conversation($userid, $conversationid);
    }
    $html = '';
    if (!$delta || $thread['messages']) {
        $html = $PAGE->get_renderer('local_ustar')->render_from_template('local_ustar/messages_thread',
            $delta ? ['fragment' => true, 'messages' => $thread['messages'], 'hasmessages' => true] : $thread);
    }
    $result = ['ok' => true, 'html' => $html, 'cansend' => $thread['cansend']];
    if (!$taskid && optional_param('presence', false, PARAM_BOOL)) {
        $result['presence'] = chat_preferences::direct_presence($userid, $conversationid);
    }
    echo json_encode($result + ($delta ? [
        'delta' => true, 'receipts' => (object)$thread['receipts'], 'reactions' => (object)$thread['reactions'], 'feedcards' => (object)$thread['feedcards'], 'pin' => $thread['pin'], 'ids' => $thread['ids'], 'olderurl' => $thread['hasolder'] ? $thread['olderurl'] : '',
    ] : ['signature' => hash('sha256', $html)]), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    $known = $e instanceof invalid_parameter_exception || $e instanceof required_capability_exception;
    $scanner = $e instanceof \core\antivirus\scanner_exception;
    $session = $e instanceof \require_login_exception || ($e instanceof moodle_exception && $e->errorcode === 'invalidsesskey');
    $denied = $e instanceof \local_ustar\chat_access_exception || $e instanceof required_capability_exception;
    http_response_code($denied ? 403 : ($session ? 401 : ($known || $scanner ? 400 : 500)));
    $message = match (true) {
        $e instanceof chat_input_error => $e->notice,
        $scanner => 'Антивирусная проверка не разрешила отправку вложения.',
        $known => $e->getMessage(),
        default => 'Действие не выполнено. Проверьте подключение и доступ к чату.',
    };
    echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
}
