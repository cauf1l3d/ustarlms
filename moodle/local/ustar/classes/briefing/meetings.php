<?php
namespace local_ustar\briefing;

use local_ustar\{accounts, employment, team_access, view_as, workflow_notifications};
use local_ustar\task_workspace\{calendar, service as tasks};

defined('MOODLE_INTERNAL') || die();

/** Shared room occupancy and participant calendars; meeting details are private to participants. */
final class meetings {
    public const RESPONSES = ['pending' => 'Ожидает ответа', 'accepted' => 'Принято', 'declined' => 'Отклонено'];

    public static function allowed(int $actor): bool {
        return service::available() && !view_as::active() && team_access::active_actor($actor);
    }

    public static function can_book(int $actor): bool {
        return self::allowed($actor) && has_capability('local/ustar:use', \context_system::instance(), $actor);
    }

    public static function rooms(int $actor, bool $includeinactive = false,
            int $offset = 0, int $limit = 0, ?int $priorityat = null, string $color = ''): array {
        global $DB;
        if (!self::allowed($actor) || ($includeinactive && !service::admin($actor))) {
            service::deny();
        }
        return $DB->get_records('local_ustar_meeting_rooms', $includeinactive ? [] : ['active' => 1], 'name ASC, id ASC');
    }

    public static function save_room(int $actor, int $id, int $revision, string $name, int $capacity, bool $active): void {
        global $DB;
        tasks::actor($actor);
        if (!service::admin($actor)) {
            service::deny();
        }
        $name = trim($name);
        if ($name === '' || \core_text::strlen($name) > 150 || $capacity < 0 || $capacity > 1000) {
            throw new input_error('Укажите название и вместимость переговорной.');
        }
        service::write('bookings', static function() use ($DB, $id, $revision, $name, $capacity, $active) {
            $old = $id ? $DB->get_record('local_ustar_meeting_rooms', ['id' => $id], '*', MUST_EXIST) : null;
            service::assert_revision($old, $revision);
            if (!$active && $id && ((int)get_config('local_ustar', 'briefing_room') === $id
                    || $DB->record_exists_select('local_ustar_meetings', 'roomid = :room AND cancelled = 0 AND endat > :now',
                        ['room' => $id, 'now' => time()]))) {
                throw new input_error('Сначала перенесите предстоящие бронирования этой переговорной.');
            }
            $row = (object)['name' => $name, 'capacity' => $capacity, 'active' => (int)$active, 'revision' => $revision + 1];
            if ($old) {
                $row->id = $old->id;
                $DB->update_record('local_ustar_meeting_rooms', $row);
            } else {
                $DB->insert_record('local_ustar_meeting_rooms', $row);
            }
        });
    }

    public static function schedule(int $actor, int $deadline, int $roomid): void {
        global $DB;
        tasks::actor($actor);
        if (!service::admin($actor)) {
            service::deny();
        }
        if ($deadline < 0 || $deadline > 6 * 24 * 60) {
            throw new input_error('Укажите срок сдачи в минутах до брифинга, от 0 до 8 640.');
        }
        service::write('bookings', static function() use ($DB, $deadline, $roomid) {
            if ($roomid) {
                $DB->get_record('local_ustar_meeting_rooms', ['id' => $roomid, 'active' => 1], '*', MUST_EXIST);
                $bookings = $DB->get_recordset_select('local_ustar_meetings', 'roomid = :room AND cancelled = 0 AND endat > :now',
                    ['room' => $roomid, 'now' => time()], '', 'id,startat,endat');
                try {
                    foreach ($bookings as $booking) {
                        if (self::overlaps_briefing($booking->startat, $booking->endat)) {
                            throw new input_error('В переговорной уже есть бронирование на время брифинга.');
                        }
                    }
                } finally {
                    $bookings->close();
                }
            }
            set_config('briefing_deadline_minutes', $deadline, 'local_ustar');
            set_config('briefing_room', $roomid, 'local_ustar');
        });
    }

    public static function overlaps_briefing(int $start, int $end): bool {
        $anchor = service::week_start(service::current_week($start));
        if ($anchor + service::MEETING_DURATION <= $start) {
            $anchor += WEEKSECS;
        }
        return $start < $anchor + service::MEETING_DURATION && $end > $anchor;
    }

    public static function eligible_participants(int $actor, ?array $selected = null): array {
        global $DB;
        if (!self::can_book($actor)) {
            service::deny();
        }
        if ($selected === []) {
            return [];
        }
        $out = [];
        $fields = 'u.id, u.' . implode(', u.', \core_user\fields::get_name_fields());
        $params = ['actor' => $actor, 'accountfield' => accounts::FIELD, 'active' => employment::ACTIVE];
        $where = 'u.id > 1 AND u.id <> :actor AND u.deleted = 0 AND u.suspended = 0';
        if ($selected !== null) {
            [$in, $ids] = $DB->get_in_or_equal($selected, SQL_PARAMS_NAMED, 'invitee');
            $where .= ' AND u.id ' . $in;
            $params += $ids;
        }
        $users = $DB->get_records_sql("SELECT $fields, d.data AS accounttype
                  FROM {user} u
             LEFT JOIN {local_ustar_employment} e ON e.userid = u.id
             LEFT JOIN {user_info_field} f ON f.shortname = :accountfield
             LEFT JOIN {user_info_data} d ON d.userid = u.id AND d.fieldid = f.id
                 WHERE $where AND (e.id IS NULL OR e.status = :active)
              ORDER BY u.lastname, u.firstname, u.id", $params);
        foreach ($users as $person) {
            if (!is_siteadmin($person->id) && !in_array(trim((string)$person->accounttype),
                    [accounts::TYPE_SERVICE, accounts::TYPE_TEST], true)) {
                $out[(int)$person->id] = fullname($person);
            }
        }
        return $out;
    }

    private static function member(int $meetingid, int $actor): ?\stdClass {
        global $DB;
        return $DB->get_record('local_ustar_meeting_members', ['meetingid' => $meetingid, 'userid' => $actor]) ?: null;
    }

    private static function participants(int $id): array {
        global $DB;
        return $DB->get_records_select('local_ustar_meeting_members', "meetingid = :id AND rsvp <> 'removed'", ['id' => $id], 'id ASC');
    }

    public static function detail(int $actor, int $id): array {
        global $DB;
        if (!self::allowed($actor)) {
            service::deny();
        }
        $row = $DB->get_record('local_ustar_meetings', ['id' => $id]);
        $member = $row && (int)$row->ownerid !== $actor ? self::member($id, $actor) : null;
        if (!$row || ((int)$row->ownerid !== $actor && (!$member || $member->rsvp === 'removed'))) {
            service::deny();
        }
        $owner = (int)$row->ownerid === $actor;
        return ['meeting' => $row, 'member' => $member, 'owner' => $owner,
            'participants' => $owner ? self::participants($id) : []];
    }

    private static function same_details(\stdClass $row, array $proposed, array $participants): bool {
        $saved = array_map('intval', array_column(self::participants((int)$row->id), 'userid'));
        sort($saved, SORT_NUMERIC);
        return (string)$row->title === $proposed['title'] && (string)$row->agenda === $proposed['agenda']
            && (int)$row->roomid === $proposed['roomid'] && (int)$row->startat === $proposed['startat']
            && (int)$row->endat === $proposed['endat'] && $saved === $participants
            && meeting_options::read($row) == service::decode($proposed['optionsjson']);
    }

    private static function busy_people(array $userids, int $start, int $end, int $exclude): array {
        global $DB;
        [$owners, $ownerids] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'owner');
        [$members, $memberids] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'member');
        $busy = $DB->get_fieldset_sql("SELECT m.ownerid AS userid
              FROM {local_ustar_meetings} m
             WHERE m.ownerid $owners AND m.cancelled = 0 AND m.showsbusy = 1
                   AND m.startat < :ownerend AND m.endat > :ownerstart AND m.id <> :ownerexclude
             UNION
            SELECT p.userid
              FROM {local_ustar_meeting_members} p
              JOIN {local_ustar_meetings} m ON m.id = p.meetingid
             WHERE p.userid $members AND p.rsvp = 'accepted' AND m.cancelled = 0 AND m.showsbusy = 1
                   AND m.startat < :memberend AND m.endat > :memberstart AND m.id <> :memberexclude",
            $ownerids + $memberids + ['ownerstart' => $start, 'ownerend' => $end, 'ownerexclude' => $exclude,
                'memberstart' => $start, 'memberend' => $end, 'memberexclude' => $exclude]);
        return array_fill_keys($busy, true);
    }

    private static function assert_free(int $actor, int $start, int $end, int $exclude): void {
        if (self::busy_people([$actor], $start, $end, $exclude)) {
            throw new input_error('В вашем календаре на это время уже есть встреча.');
        }
    }

    private static function room_busy(int $roomid, int $start, int $end, int $exclude): bool {
        global $DB;
        return ((int)get_config('local_ustar', 'briefing_room') === $roomid && self::overlaps_briefing($start, $end))
            || $DB->record_exists_select('local_ustar_meetings',
                'roomid = :room AND cancelled = 0 AND startat < :endtime AND endat > :starttime AND id <> :meeting',
                ['room' => $roomid, 'endtime' => $end, 'starttime' => $start, 'meeting' => $exclude]);
    }

    private static function validate_interval(int $start, int $end, bool $allday = false): void {
        $now = time();
        if ($start <= $now || $start > $now + YEARSECS || $end <= $start || $end - $start > DAYSECS + ($allday ? 2 * HOURSECS : 0)) {
            throw new input_error('Выберите будущий интервал до 24 часов в пределах года.');
        }
    }

    /** A privacy-preserving preflight. The booking lock still arbitrates all writes. */
    public static function availability(int $actor, int $meetingid, int $roomid, int $start, int $end, array $selected, bool $allday = false): array {
        tasks::actor($actor);
        if (!self::can_book($actor) || ($meetingid && !self::detail($actor, $meetingid)['owner'])) {
            service::deny();
        }
        self::validate_interval($start, $end, $allday);
        $ids = array_values(array_unique(array_map('intval', $selected)));
        if (count($ids) > 100) {
            throw new input_error('Добавьте до 100 участников.');
        }
        $eligible = self::eligible_participants($actor, $ids);
        if (count($eligible) !== count($ids)) {
            throw new input_error('Проверьте состав участников. Часть сотрудников недоступна.');
        }
        $room = $roomid ? (self::rooms($actor)[$roomid] ?? null) : null;
        if ($roomid && !$room) {
            throw new input_error('Переговорная больше недоступна.');
        }
        $busy = self::busy_people([$actor, ...$ids], $start, $end, $meetingid);
        return ['organizerfree' => !isset($busy[$actor]), 'busy' => array_values(array_intersect_key($eligible, $busy)),
            'roomfree' => !$roomid || !self::room_busy($roomid, $start, $end, $meetingid),
            'capacityok' => !$room || !$room->capacity || count($ids) + 1 <= $room->capacity];
    }

    /** Within the booking transaction, after checking the meeting owner. */
    public static function store_documents(int $id, int $actor, array $uploads): void {
        tasks::actor($actor);
        $detail = self::detail($actor,$id);
        if (!$detail['owner'] || $detail['meeting']->cancelled || !self::can_book($actor)) { service::deny(); }
        $fs = get_file_storage();
        $ctx = \context_system::instance()->id;
        $existing = $fs->get_area_files($ctx,'local_ustar','meeting_docs',$id,'id',false);
        $size = array_sum(array_map(static fn($f)=>$f->get_filesize(),$existing));
        if (count($existing)+count($uploads)>10 || $size+array_sum(array_column($uploads,'size'))>100*1024*1024) {
            throw new input_error('Лимит встречи — 10 файлов и 100 МБ.');
        }
        foreach ($uploads as $file) {
            $name = $file['filename'];
            if (!preg_match('/\.(pdf|docx|xlsx|pptx|txt|png|jpe?g|webp)$/iD',$name)
                    || $fs->file_exists($ctx,'local_ustar','meeting_docs',$id,'/',$name)) {
                throw new input_error('Недопустимый формат или имя уже занято.');
            }
            $fs->create_file_from_pathname(['contextid'=>$ctx,'component'=>'local_ustar','filearea'=>'meeting_docs',
                'itemid'=>$id,'filepath'=>'/','filename'=>$name,'userid'=>$actor],$file['tmp']);
        }
    }

    public static function save(int $actor, int $id, int $revision, string $requestkey, string $title, string $agenda,
            int $roomid, int $start, int $end, array $participants, array $options = [], array $uploads = []): int {
        tasks::actor($actor);
        if (!self::can_book($actor)) {
            service::deny();
        }
        $title = trim($title);
        $agenda = trim($agenda);
        if ($title === '' || \core_text::strlen($title) > 200 || \core_text::strlen($agenda) > 12000
                || !preg_match('/\A[A-Za-z0-9]{20,64}\z/', $requestkey)) {
            throw new input_error('Проверьте название и повестку встречи.');
        }
        $participants = array_values(array_unique(array_filter(array_map('intval', $participants), static fn($id) => $id !== $actor)));
        sort($participants, SORT_NUMERIC);
        if (count($participants) > 100) {
            throw new input_error('Добавьте до 100 участников.');
        }
        $options = meeting_options::validate($options);
        return service::write('bookings', static function() use ($actor, $id, $revision, $requestkey, $title,
                $agenda, $roomid, $start, $end, $participants, $options, $uploads) {
            if (!$id) {
                self::check_slot_count($actor, $requestkey, 1);
            }
            return self::save_locked($actor, $id, $revision, $requestkey, $title, $agenda, $roomid, $start, $end, $participants, $options, uploads: $uploads);
        });
    }

    /** A series of discrete slots, saved and conflict-checked in one booking transaction. */
    public static function save_slots(int $actor, string $requestkey, string $title, string $agenda,
            int $roomid, array $slots, array $participants, array $options = []): array {
        tasks::actor($actor);
        if (!self::can_book($actor)) {
            service::deny();
        }
        $title = trim($title);
        $agenda = trim($agenda);
        $participants = array_values(array_unique(array_filter(array_map('intval', $participants),
            static fn($id) => $id !== $actor)));
        sort($participants, SORT_NUMERIC);
        if ($title === '' || \core_text::strlen($title) > 200 || \core_text::strlen($agenda) > 12000
                || !preg_match('/\A[A-Za-z0-9]{20,64}\z/', $requestkey) || count($participants) > 100
                || count($slots) < 2 || count($slots) > 12) {
            throw new input_error('Проверьте название, повестку и интервалы (от 2 до 12).');
        }
        $options = meeting_options::validate($options);
        return service::write('bookings', static function() use ($actor, $requestkey, $title, $agenda, $roomid, $slots, $participants, $options) {
            $size = count($slots);
            self::check_slot_count($actor, $requestkey, $size);
            $ids = [];
            foreach (array_values($slots) as $index => [$start, $end]) {
                // Per-slot keys preserve safe retry behavior across a lost HTTP response.
                $key = self::slot_key($actor, $requestkey, $size, $index);
                try {
                    $ids[] = self::save_locked($actor, 0, 0, $key, $title, $agenda, $roomid, $start, $end, $participants, $options);
                } catch (input_error $error) {
                    throw new input_error(userdate($start, '%d.%m.%Y %H:%M', service::ZONE)
                        . ' · ' . $error->user_message());
                }
            }
            return $ids;
        });
    }

    private static function check_slot_count(int $actor, string $requestkey, int $size): void {
        global $DB;
        if ($size && $DB->record_exists('local_ustar_meeting_series', ['ownerid' => $actor, 'requestkey' => $requestkey])) {
            throw new conflict();
        }
        $otherkeys = $size === 1 ? [] : [$requestkey];
        foreach (range(2, 12) as $count) {
            if ($count !== $size) {
                $otherkeys[] = self::slot_key($actor, $requestkey, $count, 0);
            }
        }
        [$others, $params] = $DB->get_in_or_equal($otherkeys, SQL_PARAMS_NAMED, 'otherkey');
        if ($DB->record_exists_select('local_ustar_meetings', "ownerid = :actor AND requestkey $others",
                $params + ['actor' => $actor])) {
            throw new conflict();
        }
    }

    private static function slot_key(int $actor, string $requestkey, int $count, int $index): string {
        return hash('sha256', "meeting-slots:$actor:$requestkey:$count:$index");
    }

    private static function save_locked(int $actor, int $id, int $revision, string $requestkey, string $title,
            string $agenda, int $roomid, int $start, int $end, array $participants, array $options, int $seriesid = 0, array $responses = [], array $uploads = []): int {
        global $DB;
        $proposed = ['title' => $title, 'agenda' => $agenda, 'roomid' => $roomid, 'startat' => $start, 'endat' => $end,
            'labelcolor' => $options['color'], 'optionsjson' => service::encode($options), 'showsbusy' => (int)$options['busy']];
        if (!$id && $revision !== 0) {
            throw new conflict();
        }
        if ($id) {
            $previous = self::detail($actor, $id);
            if (!$previous['owner'] || $previous['meeting']->cancelled) {
                service::deny();
            }
            $stored = (int)$previous['meeting']->revision;
            if (($stored === $revision || $stored === $revision + 1)
                    && self::same_details($previous['meeting'], $proposed, $participants)) {
                return $id;
            }
            service::assert_revision($previous['meeting'], $revision);
            if ($previous['meeting']->startat <= time()) {
                service::deny();
            }
        } else {
            $existing = $DB->get_record('local_ustar_meetings', ['requestkey' => $requestkey, 'ownerid' => $actor]);
            if ($existing) {
                if (!$existing->cancelled && self::same_details($existing, $proposed, $participants)) {
                    if ($uploads) {
                        $fs = get_file_storage();
                        foreach ($uploads as $file) {
                            $old = $fs->get_file(\context_system::instance()->id,'local_ustar','meeting_docs',$existing->id,'/',$file['filename']);
                            if (!$old || $old->get_contenthash() !== sha1_file($file['tmp'])) { throw new conflict(); }
                        }
                    }
                    return (int)$existing->id;
                }
                throw new conflict();
            }
            $previous = null;
        }
        self::validate_interval($start, $end, $options['allday']);
        if (count(self::eligible_participants($actor, $participants)) !== count($participants)) {
            throw new input_error('Один из участников больше не работает в Академии.');
        }
        if ($roomid) {
            $room = $DB->get_record('local_ustar_meeting_rooms', ['id' => $roomid, 'active' => 1]);
            if (!$room) {
                throw new input_error('Переговорная больше недоступна. Выберите другую.');
            }
            if ($room->capacity && count($participants) + 1 > $room->capacity) {
                throw new input_error('Участников больше, чем мест в переговорной.');
            }
            if (self::room_busy($roomid, $start, $end, $id)) {
                throw new input_error('Переговорная занята в выбранное время.');
            }
        }
        if ($options['busy']) {
            self::assert_free($actor, $start, $end, $id);
        }
        $remindat = $options['reminder'] ? $start - $options['reminder'] * MINSECS : 0;
        if ($previous && (int)$previous['meeting']->startat === $start
                && meeting_options::read($previous['meeting'])['reminder'] === $options['reminder']) {
            $remindat = (int)$previous['meeting']->remindat;
        }
        $row = (object)($proposed + ['ownerid' => $actor, 'cancelled' => 0, 'revision' => $revision + 1, 'remindat' => $remindat]);
        if ($previous) {
            $row->id = $id;
            $DB->update_record('local_ustar_meetings', $row);
        } else {
            $row->requestkey = $requestkey;
            $row->seriesid = $seriesid;
            $id = (int)$DB->insert_record('local_ustar_meetings', $row);
            if ($uploads) { self::store_documents($id,$actor,$uploads); }
        }
        $old = $previous ? array_column($previous['participants'], null, 'userid') : [];
        $changedslot = $previous && ((int)$previous['meeting']->startat !== $start
            || (int)$previous['meeting']->endat !== $end || (int)$previous['meeting']->roomid !== $roomid);
        foreach ($participants as $participant) {
            if (!isset($old[$participant])) {
                $removed = self::member($id, $participant);
                if ($removed) {
                    $DB->set_field('local_ustar_meeting_members', 'rsvp', 'pending', ['id' => $removed->id]);
                } else {
                    $DB->insert_record('local_ustar_meeting_members',
                        (object)['meetingid' => $id, 'userid' => $participant, 'rsvp' => $responses[$participant] ?? 'pending']);
                }
            } else if ($changedslot && $previous['meeting']->seriesid) {
                if ($options['busy'] && $old[$participant]->rsvp === 'accepted'
                        && self::busy_people([$participant], $start, $end, $id)) {
                    throw new input_error('У участника серии уже есть встреча в это время.');
                }
            } else if ($changedslot) {
                $DB->set_field('local_ustar_meeting_members', 'rsvp', 'pending', ['id' => $old[$participant]->id]);
            }
            if (isset($responses[$participant])) {
                continue;
            }
            self::notify($participant, $id, $row->revision, isset($old[$participant]) ? 'updated' : 'invited');
        }
        foreach (array_diff(array_keys($old), $participants) as $removed) {
            $DB->set_field('local_ustar_meeting_members', 'rsvp', 'removed', ['id' => $old[$removed]->id]);
            self::notify((int)$removed, $id, $row->revision, 'removed');
        }
        return $id;
    }

    /** Store the rule and reserve the first planning window under the existing booking lock. */
    public static function save_series(int $actor, string $key, string $title, string $agenda, int $roomid,
            int $start, int $end, array $participants, array $options, array $recurrence, int $convert = 0, int $revision = 0): array {
        global $DB;
        tasks::actor($actor);
        if (!self::can_book($actor)) {
            service::deny();
        }
        $title = trim($title);
        $agenda = trim($agenda);
        $participants = array_values(array_unique(array_filter(array_map('intval', $participants), static fn(int $id): bool => $id !== $actor)));
        sort($participants, SORT_NUMERIC);
        if ($title === '' || \core_text::strlen($title) > 200 || \core_text::strlen($agenda) > 12000
                || !preg_match('/\A[A-Za-z0-9]{20,64}\z/', $key) || count($participants) > 100) {
            throw new input_error('Проверьте название, повестку и участников встречи.');
        }
        $options = meeting_options::validate($options);
        if ($end <= $start) {
            throw new input_error('Время окончания должно быть позже начала.');
        }
        $rule = meeting_recurrence::definition($recurrence, $start, $end, $options);
        $definition = ['title' => $title, 'agenda' => $agenda, 'roomid' => $roomid, 'participants' => $participants,
            'options' => $options, 'rule' => $rule, 'startat' => $start, 'endat' => $end];
        if ($convert) {
            $definition['source'] = $convert;
        }
        return service::write('bookings', static function() use ($DB, $actor, $key, $definition, $rule, $start, $end, $options, $convert, $revision) {
            $existing = $DB->get_record('local_ustar_meeting_series', ['ownerid' => $actor, 'requestkey' => $key]);
            if ($existing) {
                $original = service::decode($existing->definitionjson);
                unset($original['responses']);
                if ($original !== $definition) {
                    throw new conflict();
                }
                $first = $DB->get_field_sql('SELECT MIN(id) FROM {local_ustar_meetings} WHERE seriesid = ?', [$existing->id]);
                if (!$first) {
                    throw new conflict();
                }
                return [(int)$first];
            }
            self::validate_interval($start, $end, $options['allday']);
            self::check_slot_count($actor, $key, 0);
            $series = (object)['ownerid' => $actor, 'requestkey' => $key, 'definitionjson' => service::encode($definition),
                'scanat' => calendar::timestamp($rule['anchor'], '00:00', $rule['zone']), 'generated' => 0,
                'status' => 'active', 'revision' => 1];
            $series->id = (int)$DB->insert_record('local_ustar_meeting_series', $series);
            if ($convert) {
                $detail = self::detail($actor, $convert);
                $old = $detail['meeting'];
                if (!$detail['owner'] || $old->seriesid || $old->cancelled || $old->startat <= time()) {
                    service::deny();
                }
                service::assert_revision($old, $revision);
                self::save_locked($actor, $convert, $revision, $key, $definition['title'], $definition['agenda'],
                    $definition['roomid'], $start, $end, $definition['participants'], $options);
                $changed = (int)$DB->get_field('local_ustar_meetings','revision',['id'=>$convert]) !== $revision;
                $DB->update_record('local_ustar_meetings', (object)['id'=>$convert, 'seriesid'=>$series->id,
                    'revision'=>$revision + 1]);
                foreach (self::participants($convert) as $person) {
                    $DB->set_field('local_ustar_meeting_members','rsvp','pending',['id'=>$person->id]);
                    if (!$changed) { self::notify((int)$person->userid, $convert, $revision + 1, 'updated'); }
                }
            }
            return self::advance_series($series, time(), true);
        });
    }

    private static function advance_series(\stdClass $series, int $now, bool $initial = false): array {
        global $DB;
        $definition = service::decode($series->definitionjson);
        $rule = $definition['rule'];
        $zone = calendar::timezone($rule['zone']);
        $day = (new \DateTimeImmutable('@' . $series->scanat))->setTimezone($zone)->setTime(0, 0);
        $through = $day->setTimestamp($now)->setTime(0, 0)->modify('+' . meeting_recurrence::HORIZON . ' days');
        if ($initial && $through <= $day) {
            $through = $day->modify('+1 day');
        }
        $ids = [];
        $generated = (int)$series->generated;
        for ($i = 0; $day < $through && $i < 90; $day = $day->modify('+1 day'), $i++) {
            $date = $day->format('Y-m-d');
            if (($rule['count'] && $generated >= $rule['count']) || ($rule['until'] && $date > $rule['until'])) {
                $series->status = 'finished';
                break;
            }
            if (!meeting_recurrence::matches($day, $rule)) {
                continue;
            }
            $generated++;
            if ($initial && !empty($definition['source']) && $date === $rule['anchor']) {
                $ids[] = (int)$definition['source'];
                continue;
            }
            try {
                [$start, $end] = $date === $rule['anchor']
                    ? [$definition['startat'], $definition['endat']] : meeting_recurrence::slot($day, $rule);
                if ($start <= $now && !$initial) {
                    continue;
                }
                $slotkey = hash('sha256', "meeting-series:{$series->id}:$date");
                $responses = $definition['responses'] ?? [];
                if (!empty($definition['options']['busy'])) {
                    foreach ($responses as $uid=>$answer) {
                        if ($answer === 'accepted' && self::busy_people([(int)$uid], $start, $end, 0)) {
                            unset($responses[$uid]);
                        }
                    }
                }
                $ids[] = self::save_locked((int)$series->ownerid, 0, 0, $slotkey, $definition['title'], $definition['agenda'],
                    $definition['roomid'], $start, $end, $definition['participants'], $definition['options'], (int)$series->id, $responses);
            } catch (\invalid_parameter_exception $error) {
                $why = $error instanceof input_error ? $error->user_message() : 'В этом часовом поясе время недоступно.';
                if ($initial) {
                    throw new input_error($date . ' · ' . $why);
                }
                workflow_notifications::enqueue((int)$series->ownerid, 'meeting_series_conflict', 'Встреча серии пропущена',
                    $date . ' · ' . $why, '/local/ustar/tasks.php?view=meetings', "meeting-series-conflict:{$series->id}:$date");
            }
        }
        if ($rule['count'] && $generated >= $rule['count']) {
            $series->status = 'finished';
        }
        $DB->update_record('local_ustar_meeting_series', (object)['id' => $series->id, 'scanat' => $day->getTimestamp(),
            'generated' => $generated, 'status' => $series->status]);
        return $ids;
    }

    public static function series_for_owner(int $actor, int $id): ?\stdClass {
        global $DB;
        return $id ? ($DB->get_record('local_ustar_meeting_series', ['id' => $id, 'ownerid' => $actor]) ?: null) : null;
    }

    public static function stop_series(int $actor, int $id, int $revision): void {
        global $DB;
        tasks::actor($actor);
        service::write('bookings', static function() use ($DB, $actor, $id, $revision) {
            $series = self::series_for_owner($actor, $id);
            if (!$series) {
                service::deny();
            }
            if ($series->status === 'stopped' && (int)$series->revision === $revision + 1) {
                return;
            }
            service::assert_revision($series, $revision);
            $DB->update_record('local_ustar_meeting_series', (object)['id' => $series->id,
                'status' => 'stopped', 'revision' => $revision + 1]);
            $future = $DB->get_records_select('local_ustar_meetings', 'seriesid = :series AND cancelled = 0 AND startat > :now',
                ['series' => $id, 'now' => time()], 'startat, id', 'id, revision');
            foreach ($future as $meeting) {
                self::cancel_locked((int)$meeting->id, (int)$meeting->revision, self::participants((int)$meeting->id));
            }
        });
    }

    /** Advance only due series. Keep appointment generation independent of page views. */
    public static function maintain(int $now): void {
        global $DB;
        if (!service::available()) {
            return;
        }
        $series = $DB->get_records_select('local_ustar_meeting_series', "status = 'active' AND scanat < :cutoff",
            ['cutoff' => $now + (meeting_recurrence::HORIZON - 1) * DAYSECS], 'scanat, id', 'id', 0, 20);
        foreach (array_keys($series) as $id) {
            service::write('bookings', static function() use ($DB, $id, $now) {
                $row = $DB->get_record('local_ustar_meeting_series', ['id' => $id, 'status' => 'active']);
                if ($row && self::can_book((int)$row->ownerid)) {
                    self::advance_series($row, $now);
                } else if ($row) {
                    $DB->update_record('local_ustar_meeting_series', (object)['id' => $id, 'status' => 'stopped',
                        'revision' => (int)$row->revision + 1]);
                }
            });
        }
        self::remind($now);
    }

    private static function remind(int $now): void {
        global $DB;
        $due = 'remindat > 0 AND remindat <= :now AND startat > :start AND cancelled = 0';
        $time = ['now' => $now, 'start' => $now];
        $rows = $DB->get_records_select('local_ustar_meetings', $due, $time, 'remindat, id', 'id', 0, 100);
        foreach (array_keys($rows) as $id) {
            service::write('bookings', static function() use ($DB, $id, $due, $time) {
                $meeting = $DB->get_record_select('local_ustar_meetings', 'id = :id AND ' . $due, ['id' => $id] + $time);
                if (!$meeting) {
                    return;
                }
                $participants = $DB->get_fieldset_select('local_ustar_meeting_members', 'userid',
                    'meetingid = :id AND rsvp = :yes', ['id' => $id, 'yes' => 'accepted']);
                foreach ([(int)$meeting->ownerid, ...$participants] as $userid) {
                    $userid = (int)$userid;
                    if (!self::allowed($userid)) {
                        continue;
                    }
                    workflow_notifications::enqueue($userid, 'meeting_reminder', 'Скоро встреча', $meeting->title,
                        '/local/ustar/tasks.php?view=meetings&meetingid=' . $id,
                        "meeting-reminder:$id:{$meeting->revision}:$userid");
                }
                $DB->set_field('local_ustar_meetings', 'remindat', 0, ['id' => $id]);
            });
        }
    }

    private static function cancel_locked(int $id, int $revision, array $participants): void {
        global $DB;
        $DB->update_record('local_ustar_meetings', (object)['id' => $id, 'cancelled' => 1, 'revision' => $revision + 1, 'remindat' => 0]);
        foreach ($participants as $person) {
            self::notify((int)$person->userid, $id, $revision + 1, 'cancelled');
        }
    }

    public static function cancel(int $actor, int $id, int $revision): void {
        global $DB;
        tasks::actor($actor);
        service::write('bookings', static function() use ($DB, $actor, $id, $revision) {
            $detail = self::detail($actor, $id);
            if (!$detail['owner']) {
                service::deny();
            }
            if ($detail['meeting']->cancelled && (int)$detail['meeting']->revision === $revision + 1) {
                return;
            }
            if ($detail['meeting']->cancelled || $detail['meeting']->startat <= time()) {
                service::deny();
            }
            service::assert_revision($detail['meeting'], $revision);
            self::cancel_locked($id, $revision, $detail['participants']);
        });
    }

    public static function move(int $actor, int $id, int $revision, int $start): void {
        tasks::actor($actor);
        if (!self::can_book($actor)) { service::deny(); }
        service::write('bookings', static function() use ($actor, $id, $revision, $start) {
            $detail = self::detail($actor, $id);
            $m = $detail['meeting'];
            $options = meeting_options::read($m);
            if (!$detail['owner'] || $m->cancelled || $m->startat <= time() || $options['allday']) {
                service::deny();
            }
            service::assert_revision($m, $revision);
            $people = array_map('intval', array_column($detail['participants'], 'userid'));
            sort($people, SORT_NUMERIC);
            self::save_locked($actor, $id, $revision, $m->requestkey, $m->title, $m->agenda, $m->roomid,
                $start, $start + ($m->endat - $m->startat), $people, $options);
        });
    }

    public static function respond(int $actor, int $id, int $revision, string $response, ?string $expected = null): void {
        global $DB;
        tasks::actor($actor);
        if (!in_array($response, ['accepted', 'declined'], true)) {
            throw new input_error('Выберите ответ на приглашение.');
        }
        service::write('bookings', static function() use ($DB, $actor, $id, $revision, $response, $expected) {
            $detail = self::detail($actor, $id);
            if (!$detail['member'] || $detail['meeting']->cancelled || $detail['meeting']->startat <= time()) {
                service::deny();
            }
            service::assert_revision($detail['meeting'], $revision);
            if ($detail['member']->rsvp === $response && !$detail['meeting']->seriesid) {
                return;
            }
            if ($expected !== null && $detail['member']->rsvp !== $expected && $detail['member']->rsvp !== $response) {
                throw new conflict();
            }
            $seriesid = (int)$detail['meeting']->seriesid;
            if ($seriesid) {
                $series = $DB->get_record('local_ustar_meeting_series', ['id'=>$seriesid,
                    'ownerid'=>$detail['meeting']->ownerid], '*', MUST_EXIST);
                $stored = service::decode($series->definitionjson);
                if (($stored['responses'][$actor] ?? '') === $response && $detail['member']->rsvp === $response) {
                    return;
                }
                $members = $DB->get_records_sql("SELECT p.id, m.id AS mid, m.startat, m.endat, m.showsbusy
                    FROM {local_ustar_meeting_members} p JOIN {local_ustar_meetings} m ON m.id=p.meetingid
                    WHERE m.seriesid=? AND m.ownerid=? AND m.cancelled=0 AND m.startat>?
                    AND p.userid=? AND p.rsvp <> 'removed' ORDER BY m.startat, m.id",
                    [$seriesid, $series->ownerid, time(), $actor]);
                foreach ($members as $slot) {
                    if ($response === 'accepted' && $slot->showsbusy) {
                        self::assert_free($actor, $slot->startat, $slot->endat, $slot->mid);
                    }
                    $DB->set_field('local_ustar_meeting_members','rsvp',$response,['id'=>$slot->id]);
                }
                $definition = service::decode($series->definitionjson);
                if (in_array($actor, $definition['participants'])) {
                    $definition['responses'][$actor] = $response;
                    $DB->set_field('local_ustar_meeting_series','definitionjson',service::encode($definition),['id'=>$seriesid]);
                }
            } else if ($response === 'accepted' && !empty($detail['meeting']->showsbusy)) {
                self::assert_free($actor, (int)$detail['meeting']->startat, (int)$detail['meeting']->endat, $id);
            }
            $DB->set_field('local_ustar_meeting_members', 'rsvp', $response, ['id' => $detail['member']->id]);
            if (meeting_options::read($detail['meeting'])['rsvp']) {
                workflow_notifications::enqueue((int)$detail['meeting']->ownerid, 'meeting_rsvp',
                    'Ответ на приглашение', tasks::name($actor) . ' · ' . self::RESPONSES[$response],
                    '/local/ustar/tasks.php?view=meetings&meetingid=' . $id,
                    'meeting-rsvp:' . $id . ':' . $actor . ':' . bin2hex(random_bytes(12)));
            }
        });
    }

    private static function notify(int $participant, int $meeting, int $revision, string $action): void {
        $label = ['invited' => 'Приглашение на встречу', 'updated' => 'Встреча изменена',
            'cancelled' => 'Встреча отменена', 'removed' => 'Приглашение на встречу отозвано'][$action];
        workflow_notifications::enqueue($participant, 'meeting_' . $action, $label, '',
            '/local/ustar/tasks.php?view=meetings' . ($action === 'removed' ? '' : '&meetingid=' . $meeting),
            'meeting:' . $meeting . ':' . $revision . ':' . $participant);
    }

    /** Apply the participant scope before sorting or limiting any listing. */
    public static function upcoming(int $actor, int $now, int $days, int $offset, int $limit,
            bool $includeinactive = true, string $color = '', bool $colorsort = false): array {
        return self::visible($actor, $now, $now + $days * DAYSECS, $includeinactive, $offset, $limit, $now, $color, $colorsort);
    }

    public static function visible(int $actor, int $from, int $to, bool $includeinactive = false,
            int $offset = 0, int $limit = 0, ?int $priorityat = null, string $color = '', bool $colorsort = false): array {
        global $DB;
        if (!self::allowed($actor)) {
            return [];
        }
        $active = $includeinactive ? '' : " AND m.cancelled = 0 AND (p.rsvp IS NULL OR p.rsvp <> 'declined')";
        $params = ['participant' => $actor, 'actor' => $actor, 'starttime' => $from, 'endtime' => $to];
        if (\local_ustar\workplace_color::filter($color) !== '') {
            $active .= ' AND m.labelcolor = :labelcolor';
            $params['labelcolor'] = $color;
        }
        $order = 'm.startat ASC, m.id ASC';
        $agenda = $priorityat === null ? 'm.agenda,' : '';
        if ($priorityat !== null) {
            $order = "CASE WHEN m.cancelled = 0 AND p.rsvp = 'pending' AND m.startat > :priorityat THEN 0
                        WHEN m.cancelled = 0 AND (p.rsvp IS NULL OR p.rsvp <> 'declined') THEN 1 ELSE 2 END, " . $order;
            $params['priorityat'] = $priorityat;
        }
        if ($colorsort) {
            $order = 'm.labelcolor, ' . $order;
        }
        return $DB->get_records_sql("SELECT m.id, m.seriesid, m.ownerid, m.title, m.startat, m.endat, m.cancelled,
                                           m.revision, m.labelcolor, m.optionsjson, $agenda p.rsvp, r.name AS roomname
              FROM {local_ustar_meetings} m
         LEFT JOIN {local_ustar_meeting_members} p ON p.meetingid = m.id AND p.userid = :participant AND p.rsvp <> 'removed'
         LEFT JOIN {local_ustar_meeting_rooms} r ON r.id = m.roomid
             WHERE (m.ownerid = :actor OR p.id IS NOT NULL) AND m.startat < :endtime AND m.endat > :starttime
                   $active
          ORDER BY $order", $params, $offset, $limit);
    }

    public static function busy(int $actor, string $date): array {
        $start = calendar::timestamp($date, '00:00', service::ZONE);
        $out = [];
        foreach (self::room_schedule($actor, $start, $start + DAYSECS) as $row) {
            $out[$row['roomid']][] = [$row['startat'], $row['endat'], $row['organizer']];
        }
        foreach ($out as &$slots) {
            sort($slots);
        }
        return $out;
    }

    /** Only room, organizer and occupied interval are public within the internal calendar. */
    public static function room_schedule(int $actor, int $from, int $to, int $maxdays = 42): array {
        global $DB;
        if (!self::allowed($actor)) {
            service::deny();
        }
        if ($to <= $from || $to - $from > min(367, $maxdays) * DAYSECS) {
            throw new input_error('Выбран слишком длинный период для календаря переговорных.');
        }
        $rows = $DB->get_records_sql('SELECT m.id, m.roomid, m.ownerid, m.startat, m.endat, m.optionsjson, r.name AS room
            FROM {local_ustar_meetings} m JOIN {local_ustar_meeting_rooms} r ON r.id = m.roomid
            WHERE m.cancelled = 0 AND m.startat < :endtime AND m.endat > :starttime
            ORDER BY m.startat, m.id', ['endtime' => $to, 'starttime' => $from]);
        $names = tasks::names(array_column($rows, 'ownerid'));
        $out = [];
        foreach ($rows as $row) {
            $private = meeting_options::read($row)['private'] && (int)$row->ownerid !== $actor;
            $out[] = ['roomid' => (int)$row->roomid, 'room' => $row->room,
                'organizer' => $private ? 'Закрытое бронирование' : ($names[$row->ownerid] ?? 'Организатор недоступен'),
                'startat' => max($from, (int)$row->startat), 'endat' => min($to, (int)$row->endat)];
        }
        $roomid = (int)get_config('local_ustar', 'briefing_room');
        if ($roomid) {
            $room = $DB->get_field('local_ustar_meeting_rooms', 'name', ['id' => $roomid]);
            for ($week = service::current_week($from); ($start = service::week_start($week)) < $to;
                    $week = calendar::date($start + WEEKSECS, service::ZONE)) {
                if ($room && $start + service::MEETING_DURATION > $from) {
                    $out[] = ['roomid' => $roomid, 'room' => $room, 'organizer' => 'Еженедельный брифинг',
                        'startat' => max($from, $start), 'endat' => min($to, $start + service::MEETING_DURATION)];
                }
            }
        }
        return $out;
    }

    public static function calendar_items(int $actor, int $from, int $to, string $timezone = service::ZONE): array {
        $items = [];
        $zone = calendar::timezone($timezone);
        foreach (self::visible($actor, $from, $to) as $meeting) {
            $options = meeting_options::read($meeting);
            $start = max((int)$meeting->startat, $from);
            $end = min((int)$meeting->endat, $to);
            $day = (new \DateTimeImmutable('@' . $start))->setTimezone($zone);
            while ($day->getTimestamp() < $end) {
                $items[] = ['move' => (int)$meeting->ownerid === $actor && !$options['allday']
                    && (int)$meeting->startat === $day->getTimestamp() && $meeting->startat > time()
                    && self::can_book($actor) ? (int)$meeting->revision : 0, 'title' => $meeting->title, 'startat' => $day->getTimestamp(), 'labelcolor' => $meeting->labelcolor,
                    'allday' => $options['allday'], 'important' => $options['important'], 'continued' => $day->getTimestamp() > (int)$meeting->startat,
                    'endat' => min($end, $day->setTime(0, 0)->modify('+1 day')->getTimestamp()), 'room' => $meeting->roomname,
                    'params' => ['view' => 'meetings', 'meetingid' => (int)$meeting->id]];
                $day = $day->setTime(0, 0)->modify('+1 day');
            }
        }
        return $items;
    }
}
