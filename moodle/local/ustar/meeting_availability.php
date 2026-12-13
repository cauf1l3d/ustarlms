<?php
define('AJAX_SCRIPT', true);
require_once(__DIR__ . '/../../config.php');

use local_ustar\briefing\{commands, input_error, meeting_options, meeting_recurrence, meetings};

require_login();
require_capability('local/ustar:use', context_system::instance());
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}
try {
    require_sesskey();
    \core\session\manager::write_close();
    $options = meeting_options::from_request();
    [$start, $end] = meeting_options::interval(required_param('starttime', PARAM_RAW_TRIMMED),
        optional_param('endtime', '', PARAM_RAW_TRIMMED), $options);
    $actor = (int)$USER->id;
    $meeting = optional_param('meetingid', 0, PARAM_INT);
    $room = required_param('roomid', PARAM_INT);
    $participants = optional_param_array('participants', [], PARAM_INT);
    $result = meetings::availability($actor, $meeting, $room, $start, $end, $participants, $options['allday']);
    $rule = commands::recurrence_request();
    if (!$meeting && $rule['frequency'] !== 'none') {
        $definition = meeting_recurrence::definition($rule, $start, $end, $options);
        $zone = new DateTimeZone($options['zone']);
        $day = new DateTimeImmutable($definition['anchor'], $zone);
        $through = $day->modify('+1 year');
        $dates = [];
        for (; $day < $through && count($dates) < ($definition['count'] ?: 12) && count($dates) < 12;
                $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            if ($definition['until'] && $date > $definition['until']) {
                break;
            }
            if (!meeting_recurrence::matches($day, $definition)) {
                continue;
            }
            try {
                [$from, $to] = meeting_recurrence::slot($day, $definition);
                $same = $from === $start ? $result : meetings::availability($actor, 0, $room, $from, $to, $participants, $options['allday']);
                $dates[] = ['date' => $day->format('d.m.Y'),
                    'free' => $same['roomfree'] && $same['capacityok'] && (!$options['busy'] || $same['organizerfree']),
                    'busy' => count($same['busy'])];
            } catch (\invalid_parameter_exception $error) {
                $dates[] = ['date' => $day->format('d.m.Y'), 'free' => false, 'busy' => 0];
            }
        }
        $result['dates'] = $dates;
    }
    echo json_encode(['ok' => true] + $result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (input_error $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->user_message()], JSON_UNESCAPED_UNICODE);
} catch (required_capability_exception $e) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Проверка занятости недоступна для вашей роли.'], JSON_UNESCAPED_UNICODE);
} catch (moodle_exception $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Проверьте дату, время и состав встречи.'], JSON_UNESCAPED_UNICODE);
}
