<?php
require_once(__DIR__ . '/../../config.php');

require_login();

global $USER;

$context = context_system::instance();
require_capability('local/ustar:use', $context);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    \local_ustar\view_as::assert_writable();
    $action = required_param('action', PARAM_ALPHA);
    if ($action === 'all') {
        \local_ustar\communication::mark_all_notifications((int)$USER->id);
    } else if ($action === 'ack') {
        $receipt = \local_ustar\connect\notification_acknowledgement::handle($_SERVER['REQUEST_METHOD'], [
            'id' => required_param('id', PARAM_RAW),
            'source' => required_param('source', PARAM_RAW),
            'sesskey' => required_param('sesskey', PARAM_RAW),
        ]);
    } else if ($action === 'read') {
        $id = required_param('id', PARAM_INT);
        \local_ustar\communication::mark_notification((int)$USER->id, $id,
            optional_param('source', 'local', PARAM_ALPHA));
    }
    if (optional_param('inline', 0, PARAM_BOOL) && in_array($action, ['all', 'read', 'ack'], true)) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        $acktime = (int)($receipt['acknowledged_at'] ?? 0);
        echo json_encode(['ok' => true, 'action' => $action,
            'unread' => \local_ustar\communication::counts((int)$USER->id)['notifications'],
            'label' => $action === 'ack' ? get_string('notification_acknowledged', 'local_ustar')
                . ($acktime ? ' · ' . userdate($acktime, '%d.%m.%Y %H:%M') : '') : get_string('notification_read', 'local_ustar')]);
        exit;
    }
    redirect(new moodle_url('/local/ustar/notifications.php'));
}

$before = ['time' => optional_param('beforetime', 0, PARAM_INT), 'id' => optional_param('beforeid', 0, PARAM_INT),
    'source' => optional_param('beforesource', '', PARAM_ALPHA)];
$cursor = $before['time'] > 0 && $before['id'] > 0 && in_array($before['source'], ['local', 'moodle'], true);
$rows = \local_ustar\communication::notifications((int)$USER->id, 21, $cursor ? $before : null);
$next = '';
if (count($rows) > 20) {
    array_pop($rows);
    $last = end($rows);
    $next = (new moodle_url('/local/ustar/notifications.php', ['beforetime' => $last['timecreated'],
        'beforeid' => $last['id'], 'beforesource' => $last['source']]))->out(false);
}
$unread = \local_ustar\communication::counts((int)$USER->id)['notifications'];

$data = [
    'notifications' => $rows, 'nexturl' => $next,
    'hasnotifications' => !empty($rows),
    'unread' => $unread,
    'hasunread' => $unread > 0,
    'sesskey' => sesskey(),
    'acklabel' => get_string('notification_ack', 'local_ustar'),
    'acknowledgedlabel' => get_string('notification_acknowledged', 'local_ustar'),
    'readlabel' => get_string('notification_read', 'local_ustar'),
    'bellicon' => \local_ustar\ui::icon('bell', 'u-feature-icon'),
];

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/ustar/notifications.php'));
$PAGE->set_pagelayout('ustar');
$PAGE->set_title('Уведомления | USTAR Academy');
$PAGE->set_heading('USTAR Academy');

$output = $PAGE->get_renderer('local_ustar');
if (optional_param('portion', 0, PARAM_BOOL)) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo $output->render_from_template('local_ustar/notifications', $data);
    exit;
}
$PAGE->requires->js(new moodle_url('/local/ustar/js/notifications.js', ['v' => '20261229-qa04.1']));
echo $output->header();
echo $output->render_from_template('local_ustar/notifications', $data);
echo $output->footer();
