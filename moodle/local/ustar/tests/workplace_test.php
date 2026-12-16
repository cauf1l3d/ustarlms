<?php
namespace local_ustar;

use core_message\api as messaging;
use local_ustar\privacy\workplace;
use local_ustar\task_workspace\{agenda, discussion, personal_plan, service};

defined('MOODLE_INTERNAL') || die();

#[\PHPUnit\Framework\Attributes\CoversClass(agenda::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(discussion::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(personal_plan::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(workplace::class)]
final class workplace_test extends \advanced_testcase {
    private \stdClass $assignee;
    private \stdClass $colleague;
    private int $task;

    protected function setUp(): void {
        global $PAGE;
        parent::setUp();
        $this->resetAfterTest(true);
        $this->setAdminUser();
        set_config('messaging', 1);
        set_config('messagingallusers', 1);
        $ctx = \context_system::instance();
        $PAGE->set_context($ctx);
        $PAGE->set_url(new \moodle_url('/local/ustar/tasks.php'));
        $role = $this->getDataGenerator()->create_role();
        foreach (['local/ustar:use', 'moodle/site:sendmessage'] as $capability) {
            assign_capability($capability, CAP_ALLOW, $role, $ctx->id);
        }
        $this->assignee = $this->getDataGenerator()->create_user();
        $this->colleague = $this->getDataGenerator()->create_user();
        foreach ([$this->assignee, $this->colleague] as $user) {
            role_assign($role, $user->id, $ctx->id);
        }
        $this->task = service::create((int)get_admin()->id, (int)$this->assignee->id,
            ['kind' => 'task', 'title' => 'Scoped discussion', 'date' => gmdate('Y-m-d', time() + DAYSECS), 'clock' => '14:00']);
    }

    public function test_convert_respond_move_and_deny_non_owner(): void {
        global $DB;
        $m = \local_ustar\briefing\meetings::class;
        $owner = (int)get_admin()->id;
        $person = (int)$this->assignee->id;
        $at = strtotime('tomorrow 12:00 UTC');
        $id = $m::save($owner,0,0,random_string(32),'Meeting','',0,$at,$at+3600,[$person]);
        $slots = $m::save_series($owner,random_string(32),'Meeting','',0,$at,$at+3600,[$person],[],
            ['frequency'=>'week','ends'=>'count','count'=>3],$id,1);
        $this->assertSame($id,$slots[0]);
        $this->assertCount(3,$slots);
        $this->setUser($this->assignee);
        $m::respond($person,$id,2,'accepted','pending');
        $m::respond($person,$id,2,'accepted','pending');
        foreach ($slots as $slot) {
            $this->assertSame('accepted',$m::detail($person,$slot)['member']->rsvp);
        }
        $this->setAdminUser();
        $m::move($owner,$id,2,$at+900);
        $this->assertEquals($at+4500,$m::detail($owner,$id)['meeting']->endat);
        $this->setUser($this->assignee);
        $this->expectException(\required_capability_exception::class);
        $m::move($person,$id,3,$at+1800);
    }

    public function test_independent_meeting_slots_retry_and_room_privacy(): void {
        global $DB;
        $actor = (int)get_admin()->id;
        $meetings = \local_ustar\briefing\meetings::class;
        $meetings::save_room($actor, 0, 0, 'Migration room', 12, true);
        $room = (int)array_key_first($meetings::rooms($actor));
        $first = time() + DAYSECS;
        $second = $first + 2 * DAYSECS + HOURSECS;
        $slots = [[$first, $first + HOURSECS], [$second, $second + 2 * HOURSECS]];
        $request = random_string(32);
        $ids = $meetings::save_slots($actor, $request, 'Private name', 'Private context', $room, $slots, [$this->assignee->id]);
        $this->assertCount(2, $ids);
        $this->assertSame($ids, $meetings::save_slots($actor, $request, 'Private name', 'Private context',
            $room, $slots, [$this->assignee->id]));
        $this->assertSame(2, $DB->count_records('local_ustar_meetings', ['roomid' => $room]));
        $this->setUser($this->colleague);
        $schedule = $meetings::room_schedule((int)$this->colleague->id, $first - 1, $second + DAYSECS);
        $this->assertSame('Migration room', $schedule[0]['room']);
        $this->assertSame(fullname(get_admin()), $schedule[0]['organizer']);
        $this->assertSame(2 * HOURSECS, $schedule[1]['endat'] - $schedule[1]['startat']);
        $this->assertStringNotContainsString('Private context', json_encode($schedule, JSON_THROW_ON_ERROR));
    }

    public function test_booked_series_cannot_be_replayed_as_a_single_meeting(): void {
        global $DB;
        $actor = (int)get_admin()->id;
        $meetings = \local_ustar\briefing\meetings::class;
        $meetings::save_room($actor, 0, 0, 'Replay room', 12, true);
        $room = (int)array_key_first($meetings::rooms($actor));
        $start = time() + DAYSECS;
        $request = random_string(32);
        $meetings::save_slots($actor, $request, 'Series', '', $room,
            [[$start, $start + HOURSECS], [$start + DAYSECS, $start + DAYSECS + HOURSECS]], []);
        try {
            $meetings::save($actor, 0, 0, $request, 'Single', '', $room, $start + 2 * DAYSECS, $start + 3 * DAYSECS, []);
            $this->fail('A changed slot count should conflict');
        } catch (\local_ustar\briefing\conflict $error) {
            $this->assertSame(2, $DB->count_records('local_ustar_meetings', ['roomid' => $room]));
        }
    }

    public function test_agenda_splits_owned_events_at_local_midnight(): void {
        global $CFG;
        require_once($CFG->dirroot . '/calendar/lib.php');
        $zone = new \DateTimeZone('Europe/Moscow');
        $start = new \DateTimeImmutable('2026-10-01', $zone);
        $uid = (int)$this->assignee->id;
        $this->setUser($this->assignee);
        foreach ([
            ['Ends at midnight', $start->modify('-1 hour'), HOURSECS, $uid],
            ['Overnight', $start->modify('-1 hour'), 3 * HOURSECS, $uid],
            ['Spans two dates', $start->modify('+23 hours'), 2 * HOURSECS, $uid],
            ['Another employee', $start, HOURSECS, (int)$this->colleague->id],
            ['Instant', $start->modify('+30 hours'), 0, $uid],
            ['Next period', $start->modify('+2 days'), HOURSECS, $uid],
        ] as [$name, $time, $duration, $owner]) {
            \calendar_event::create((object)['name' => $name, 'eventtype' => 'user',
                'userid' => $owner, 'timestart' => $time->getTimestamp(), 'timeduration' => $duration], false);
        }
        $events = array_values(array_filter(agenda::events($uid, $start, $start->modify('+2 days')),
            static fn(array $event): bool => isset($event['url'])));
        $this->assertSame(['Overnight', 'Spans two dates', 'Spans two dates', 'Instant'], array_column($events, 'title'));
        $this->assertSame([true, false, true, false], array_column($events, 'continued'));
        $this->assertSame($start->getTimestamp(), $events[0]['startat']);
        $this->assertSame($start->modify('+1 day')->getTimestamp(), $events[1]['endat']);
    }

    public function test_meeting_directory_matches_workforce_policy_at_constant_query_count(): void {
        global $DB;
        $admin = (int)get_admin()->id;
        $first = \local_ustar\briefing\meetings::eligible_participants($admin);
        $start = $DB->perf_get_reads();
        \local_ustar\briefing\meetings::eligible_participants($admin);
        $single = $DB->perf_get_reads() - $start;
        $users = [];
        foreach (range(1, 12) as $i) {
            $users[] = $this->getDataGenerator()->create_user();
        }
        accounts::set_type($users[0]->id, accounts::TYPE_TEST);
        accounts::set_type($users[1]->id, accounts::TYPE_SERVICE);
        employment::register_pending($users[2]->id);
        $DB->set_field('user', 'suspended', 1, ['id' => $users[3]->id]);
        $start = $DB->perf_get_reads();
        $many = \local_ustar\briefing\meetings::eligible_participants($admin);
        $this->assertLessThanOrEqual($single + 1, $DB->perf_get_reads() - $start);
        $this->assertCount(count($first) + 8, $many);
        foreach ($users as $user) {
            $this->assertSame(accounts::participates($user->id), isset($many[$user->id]));
        }
        $this->assertArrayNotHasKey($admin, $many);
    }

    public function test_discussion_is_native_and_revoked_on_reassignment(): void {
        global $DB;
        $admin = (int)get_admin()->id;
        $assignee = (int)$this->assignee->id;
        $colleague = (int)$this->colleague->id;
        $token = str_repeat('a', 32);
        $id = communication::send($admin, 0, 'Private task context', [], $token, $this->task);
        $this->assertSame($id, communication::send($admin, 0, 'Private task context', [], $token, $this->task));
        $conversation = (int)$DB->get_field('messages', 'conversationid', ['id' => $id], MUST_EXIST);
        $this->assertSame(1, $DB->count_records('messages', ['conversationid' => $conversation]));
        $this->assertSame(0, messaging::count_conversation_members($conversation));

        $this->setUser($this->assignee);
        $this->assertFalse(messaging::is_user_in_conversation($assignee, $conversation));
        $this->assertTrue(discussion::inbox($assignee, 0, '')[0]['hasunread']);
        $own = communication::send($assignee, 0, 'My reply', [], str_repeat('r', 32), $this->task);
        $this->assertTrue(discussion::inbox($assignee, 0, '')[0]['hasunread']);
        $this->assertSame([$id, $own], discussion::thread($assignee, $this->task)['ids']);
        $this->assertFalse(discussion::inbox($assignee, 0, '')[0]['hasunread']);
        $this->assertTrue(chat_files::can_read($assignee, $id));
        $this->assertFalse(chat_files::can_read($colleague, $id));

        $this->setAdminUser();
        $due = (int)$DB->get_field('local_ustar_learning_tasks', 'dueat', ['id' => $this->task]);
        learning_tasks::revise($this->task, $admin, 1, $colleague, $due);
        $this->setUser($this->assignee);
        $this->assertSame([], discussion::inbox($assignee, 0, ''));
        $this->assertFalse(chat_files::can_read($assignee, $id));
        $this->assertTrue(chat_files::can_read($colleague, $id));
        $this->expectException(\invalid_parameter_exception::class);
        discussion::thread($assignee, $this->task);
    }

    public function test_personal_layout_cannot_change_canonical_work_or_another_users_plan(): void {
        global $DB;
        $this->setUser($this->assignee);
        $actor = (int)$this->assignee->id;
        $before = $DB->get_record('local_ustar_learning_tasks', ['id' => $this->task], '*', MUST_EXIST);
        $note = learning_tasks::create_note($actor, 'Private note', 'Fixture');
        personal_plan::update($actor, 0, 'plan_add', '', 0, 'Сегодня', 'gold');
        $layout = personal_plan::layout($actor);
        $lane = array_key_last($layout['columns']);
        personal_plan::update($actor, 1, 'plan_move', $lane, $this->task);
        $layout = personal_plan::layout($actor);
        $this->assertArrayHasKey($this->task, personal_plan::cards($actor, $layout, $lane, 0, '')['items']);
        $this->assertSame(0, personal_plan::cards($actor, $layout, personal_plan::DEFAULT_COLUMN, 0, '')['total']);
        $this->assertEquals($before, $DB->get_record('local_ustar_learning_tasks', ['id' => $this->task]));
        $this->expectException(\required_capability_exception::class);
        personal_plan::update($actor, 2, 'plan_move', $lane, $note['id']);
    }

    public function test_plan_rejects_a_stale_tab_and_preserves_cards_when_lane_is_deleted(): void {
        $this->setUser($this->assignee);
        $actor = (int)$this->assignee->id;
        personal_plan::update($actor, 0, 'plan_move', 'nextweek', $this->task);
        personal_plan::update($actor, 1, 'plan_remove', 'nextweek');
        $layout = personal_plan::layout($actor);
        $this->assertArrayHasKey($this->task, personal_plan::cards($actor, $layout, personal_plan::DEFAULT_COLUMN, 0, '')['items']);
        $this->setUser($this->colleague);
        $this->assertArrayHasKey('nextweek', personal_plan::layout((int)$this->colleague->id)['columns']);
        $this->setUser($this->assignee);
        $this->expectException(\moodle_exception::class);
        personal_plan::update($actor, 1, 'plan_edit', personal_plan::DEFAULT_COLUMN, 0, 'Старая вкладка');
    }

    public function test_privacy_erasure_only_removes_the_selected_authors_task_message_and_plan(): void {
        global $DB;
        $admin = (int)get_admin()->id;
        $actor = (int)$this->assignee->id;
        $other = communication::send($admin, 0, 'Keep this', [], '', $this->task);
        $this->setUser($this->assignee);
        $message = communication::send($actor, 0, 'Erase this', [], '', $this->task);
        personal_plan::update($actor, 0, 'plan_move', 'nextweek', $this->task);
        get_file_storage()->create_file_from_string(['contextid' => \context_system::instance()->id,
            'component' => 'local_ustar', 'filearea' => chat_files::AREA, 'itemid' => $message, 'userid' => $actor,
            'filepath' => '/', 'filename' => 'owned.txt'], 'Synthetic attachment');
        workplace::erase([$actor]);
        $this->assertFalse($DB->record_exists('messages', ['id' => $message]));
        $this->assertTrue($DB->record_exists('messages', ['id' => $other]));
        $this->assertFalse($DB->record_exists('files', ['filearea' => chat_files::AREA, 'itemid' => $message, 'filename' => 'owned.txt']));
        $this->assertSame(0, personal_plan::layout($actor)['revision']);
    }
}
