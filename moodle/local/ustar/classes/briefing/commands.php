<?php
namespace local_ustar\briefing;

use local_ustar\task_workspace\calendar;

defined('MOODLE_INTERNAL') || die();

/** Session-protected commands from the Tasks workspace. */
final class commands {
    public static function run(string $action, int $actor, array $state): array {
        $params = ['view' => $state['view'], 'scope' => $state['scope'], 'saved' => 1];
        $week = $state['briefweek'];
        $department = $state['briefdept'];
        $id = $state['meetingid'];
        switch ($action) {
            case 'brief_template':
                $labels = required_param_array('brief_label', PARAM_TEXT);
                $types = required_param_array('brief_type', PARAM_ALPHA);
                $required = required_param_array('brief_required', PARAM_BOOL);
                $ids = optional_param_array('brief_question', [], PARAM_ALPHANUM);
                $modes = optional_param_array('brief_display', [], PARAM_ALPHA);
                $tones = [];
                foreach (report_fields::CHANGES as $change => $label) {
                    $tones[$change] = optional_param_array('brief_tone_' . $change, [], PARAM_ALPHA);
                }
                $words = [];
                foreach (report_fields::KEYWORDS as $tone => $label) {
                    $words[$tone] = optional_param_array('brief_words_' . $tone, [], PARAM_TEXT);
                }
                $fields = [];
                foreach ($labels as $key => $label) {
                    $fields[] = ['label' => trim($label), 'type' => $types[$key] ?? '', 'required' => $required[$key] ?? false,
                        'questionid' => $ids[$key] ?? '', 'display' => ['mode' => $modes[$key] ?? 'off',
                            'tones' => array_map(static fn(array $values): ?string => $values[$key] ?? null, $tones),
                            'words' => array_map(static fn(array $values): string => $values[$key] ?? '', $words)]];
                }
                service::save_template($actor, $department, required_param('briefrevision', PARAM_INT),
                    required_param('brieftitle', PARAM_TEXT), required_param('brieforder', PARAM_INT),
                    optional_param('briefactive', false, PARAM_BOOL), $fields);
                return $params + ['briefsection' => 'settings', 'briefweek' => $week, 'briefdept' => $department];

            case 'brief_report':
                $form = service::form($actor, $department, $week);
                $answers = [];
                foreach ($form['fields'] as $key => $field) {
                    $answers[$key] = optional_param('briefanswer_' . $key, '', PARAM_RAW);
                }
                service::save_report($actor, $department, $week, required_param('briefrevision', PARAM_INT),
                    required_param('templateversion', PARAM_INT), $answers, required_param('submitreport', PARAM_BOOL));
                return $params + ['briefsection' => 'report', 'briefweek' => $week, 'briefdept' => $department];

            case 'brief_minutes':
                service::save_minutes($actor, $week, required_param('briefrevision', PARAM_INT),
                    optional_param('briefminutes', '', PARAM_RAW));
                return $params + ['briefsection' => 'minutes', 'briefweek' => $week];

            case 'brief_schedule':
                meetings::schedule($actor, required_param('deadline', PARAM_INT), required_param('briefroom', PARAM_INT));
                return $params + ['briefsection' => 'settings', 'briefweek' => $week];

            case 'meeting_files':
                $uploads = \local_ustar\task_files::uploaded();
                $revision = required_param('briefrevision', PARAM_INT);
                service::write('bookings',static function() use ($actor,$id,$uploads,$revision) {
                    global $DB;
                    $detail = meetings::detail($actor,$id);
                    $row = $detail['meeting'];
                    if (!$detail['owner'] || !meetings::can_book($actor) || $row->cancelled || !$uploads) {
                        throw new input_error('Выберите файлы для действующей встречи.');
                    }
                    service::assert_revision($row,$revision);
                    meetings::store_documents($id,$actor,$uploads);
                    $DB->update_record('local_ustar_meetings',(object)['id'=>$id,'revision'=>$revision+1]);
                });
                return $params + ['meetingid'=>$id];
            case 'meeting_room':
                meetings::save_room($actor, required_param('roomid', PARAM_INT), required_param('briefrevision', PARAM_INT),
                    required_param('roomname', PARAM_TEXT), required_param('capacity', PARAM_INT),
                    optional_param('roomactive', false, PARAM_BOOL));
                return $params + ['meetingsection' => 'rooms'];

            case 'meeting_save':
                $uploads = \local_ustar\task_files::uploaded();
                if ($uploads && $id) { throw new input_error('Добавьте файлы в карточке встречи.'); }
                $options = meeting_options::from_request();
                [$start, $end] = meeting_options::interval(required_param('starttime', PARAM_RAW_TRIMMED),
                    optional_param('endtime', '', PARAM_RAW_TRIMMED), $options);
                $extra = optional_param_array('slot_begin', [], PARAM_RAW_TRIMMED);
                $ends = optional_param_array('slot_finish', [], PARAM_RAW_TRIMMED);
                $title = required_param('meetingtitle', PARAM_TEXT);
                $agenda = optional_param('agenda', '', PARAM_RAW);
                $key = required_param('meetingkey', PARAM_ALPHANUM);
                $room = required_param('roomid', PARAM_INT);
                $participants = optional_param_array('participants', [], PARAM_INT);
                $rule = self::recurrence_request();
                if ($uploads && ($rule['frequency'] !== 'none' || $extra || $ends)) {
                    throw new input_error('Для серии и нескольких дат добавляйте файлы отдельно в каждой карточке.');
                }
                if ($rule['frequency'] !== 'none') {
                    if ($extra || $ends) {
                        throw new input_error('Повторение настраивается при создании серии без отдельных интервалов.');
                    }
                    $ids = meetings::save_series($actor, $key, $title, $agenda, $room, $start, $end, $participants, $options, $rule, $id, required_param('briefrevision', PARAM_INT));
                    return $params + ['meetingid' => reset($ids), 'seriescreated' => 1];
                }
                if (!$id && ($extra || $ends)) {
                    if ((!$options['allday'] && count($extra) !== count($ends)) || count($extra) > 11 || count($ends) > 11) {
                        throw new input_error('Проверьте количество интервалов.');
                    }
                    $slots = [[$start, $end]];
                    foreach ($extra as $index => $begin) {
                        $finish = $ends[$index] ?? '';
                        if ($begin !== '' || $finish !== '') {
                            $slots[] = meeting_options::interval($begin, $finish, $options);
                        }
                    }
                    if (count($slots) > 1) {
                        $ids = meetings::save_slots($actor, $key, $title, $agenda, $room, $slots, $participants, $options);
                        return $params + ['meetingid' => reset($ids), 'booked' => count($ids)];
                    }
                }
                $id = meetings::save($actor, $id, required_param('briefrevision', PARAM_INT), $key, $title, $agenda,
                    $room, $start, $end, $participants, $options, $uploads);
                return $params + ['meetingid' => $id];

            case 'meeting_stop_series':
                meetings::stop_series($actor, required_param('seriesid', PARAM_INT), required_param('seriesrevision', PARAM_INT));
                return $params + ['meetingid' => $id];

            case 'meeting_cancel':
                meetings::cancel($actor, $id, required_param('briefrevision', PARAM_INT));
                return $params + ['meetingid' => $id];

            case 'meeting_rsvp':
                meetings::respond($actor, $id, required_param('briefrevision', PARAM_INT), required_param('rsvp', PARAM_ALPHA),
                    optional_param('expectedrsvp', null, PARAM_ALPHA));
                return $params + ['meetingid' => $id];

            default:
                throw new input_error('Неизвестное действие брифинга.');
        }
    }

    public static function recurrence_request(): array {
        return ['frequency' => optional_param('meetingfreq', 'none', PARAM_ALPHA),
            'every' => optional_param('meetingevery', 1, PARAM_INT),
            'days' => optional_param_array('meetingdays', [], PARAM_INT),
            'ends' => optional_param('meetingends', 'never', PARAM_ALPHA),
            'count' => optional_param('meetingcount', 10, PARAM_INT),
            'until' => optional_param('meetinguntil', '', PARAM_RAW_TRIMMED)];
    }

    public static function local_time(string $value, string $zone = service::ZONE): int {
        if (!preg_match('/\A(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})\z/', $value, $match)) {
            throw new input_error('Укажите дату и время встречи.');
        }
        try {
            return calendar::timestamp($match[1], $match[2], $zone);
        } catch (\invalid_parameter_exception $error) {
            throw new input_error('Проверьте дату и время встречи.');
        }
    }
}
