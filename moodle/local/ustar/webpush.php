<?php
define('AJAX_SCRIPT', true);
require_once(__DIR__ . '/../../config.php');

use local_ustar\{chat_access_exception, communication, webpush};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/ustar/webpush.php'));
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    require_login(null, false, null, false, true);
    $sessionkey = optional_param('sesskey', '', PARAM_RAW);
    if ($sessionkey === '' || !confirm_sesskey($sessionkey)) {
        throw new chat_access_exception('Сессия Академии устарела.');
    }
    $userid = (int)$USER->id;
    communication::require_actor($userid);
    if (webpush::public_key($userid) === '') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Уведомления для этой учётной записи недоступны.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $action = required_param('action', PARAM_ALPHA);
    $endpoint = '';
    switch ($action) {
        case 'status':
            $endpoint = optional_param('endpoint', '', PARAM_RAW);
            break;
        case 'subscribe':
            $raw = required_param('subscription', PARAM_RAW);
            $subscription = strlen($raw) <= 2048 ? json_decode($raw, true) : null;
            if (!is_array($subscription)) {
                throw new invalid_parameter_exception('Не удалось прочитать подписку браузера.');
            }
            webpush::subscribe($userid, $subscription);
            echo json_encode(['ok' => true, 'active' => true]);
            exit;
        case 'unsubscribe':
            webpush::unsubscribe($userid);
            break;
        default:
            throw new invalid_parameter_exception('Неизвестное действие.');
    }
    echo json_encode(['ok' => true, 'active' => webpush::current($userid, $endpoint)]);
} catch (Throwable $error) {
    $denied = $error instanceof chat_access_exception || $error instanceof required_capability_exception
        || $error instanceof require_login_exception;
    $invalid = $error instanceof invalid_parameter_exception;
    http_response_code($denied ? 403 : ($invalid ? 400 : 500));
    $message = $denied ? 'Войдите в Академию под рабочей учётной записью.' : ($invalid ? $error->getMessage()
        : 'Не удалось сохранить настройку уведомлений. Повторите попытку.');
    echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
}
