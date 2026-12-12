<?php
define('AJAX_SCRIPT', true);
require_once(__DIR__ . '/../../config.php');

use local_ustar\{communication, workplace_attention};

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}
require_login();
require_sesskey();
$actor = (int)$USER->id;
if (!workplace_attention::allowed($actor)) {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    exit;
}
\core\session\manager::write_close();

$notice = optional_param('noticeid', 0, PARAM_INT);
if ($notice > 0) {
    try {
        communication::mark_notification($actor, $notice, required_param('source', PARAM_ALPHA));
        echo json_encode(['ok' => true]);
    } catch (invalid_parameter_exception | dml_missing_record_exception $error) {
        http_response_code(404);
        echo json_encode(['ok' => false]);
    }
    exit;
}
$events = workplace_attention::recent($actor, optional_param('since', time(), PARAM_INT));
$revision = hash('sha256', implode(',', array_column($events, 'key')));
$known = optional_param('revision', '', PARAM_ALPHANUM);
echo json_encode(['ok' => true, 'time' => time(), 'revision' => $revision, 'events' => $events,
    'counts' => $known !== $revision ? workplace_attention::counts($actor) : null],
    JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
