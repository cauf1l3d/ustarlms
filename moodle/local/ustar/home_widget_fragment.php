<?php
require_once(__DIR__ . '/../../config.php');
require_login();
$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/ustar/home_widget_fragment.php'));
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit;
}
if (\local_ustar\employment::resolve((int)$USER->id)['status'] === \local_ustar\employment::PENDING) {
    http_response_code(403);
    exit;
}
$filter = optional_param('hwfilter', 'active', PARAM_ALPHA);
$html = \local_ustar\task_workspace\home_cards::filter_fragment((int)$USER->id, $filter);
if ($html === '') {
    http_response_code(403);
    exit;
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
echo $html;
