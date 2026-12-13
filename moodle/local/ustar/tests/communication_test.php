<?php
namespace local_ustar;
defined('MOODLE_INTERNAL') || die();

#[\PHPUnit\Framework\Attributes\CoversClass(communication::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(chat_groups::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(chat_files::class)]
final class communication_test extends \advanced_testcase {
    private array $users;
    protected function setUp(): void {
        global $PAGE;
        parent::setUp(); $this->resetAfterTest(true); $this->setAdminUser();
        set_config('messaging', 1); set_config('messagingallusers', 1);
        $PAGE->set_context(\context_system::instance());
        $PAGE->set_url(new \moodle_url('/local/ustar/messages.php'));
        $role = $this->getDataGenerator()->create_role();
        foreach (['local/ustar:use', 'moodle/site:sendmessage'] as $cap) {
            assign_capability($cap, CAP_ALLOW, $role, \context_system::instance()->id);
        }
        $this->users = [];
        for ($i = 0; $i < 4; $i++) {
            $user = $this->getDataGenerator()->create_user(['firstname' => 'Chatfixture', 'lastname' => 'Person' . $i]);
            role_assign($role, $user->id, \context_system::instance()->id);
            $this->users[] = $user;
        }
        $this->setUser($this->users[0]);
    }
    public function test_notification_cursor_orders_equal_timestamps_and_late_arrivals(): void {
        global $DB;
        $userid = (int)$this->users[0]->id;
        $time = time() + 60;
        $coreid = $DB->insert_record('notifications', (object)[
            'useridfrom' => $this->users[1]->id, 'useridto' => $userid,
            'component' => 'local_ustar', 'eventtype' => 'test', 'subject' => 'Core',
            'smallmessage' => 'Core', 'fullmessage' => 'Core', 'fullmessageformat' => FORMAT_PLAIN,
            'fullmessagehtml' => '', 'timecreated' => $time,
        ]);
        $notice = ['userid' => $userid, 'eventtype' => 'test', 'subject' => 'Local', 'message' => 'Local'];
        $DB->insert_record('local_ustar_notifications', $notice + ['timecreated' => $time, 'idempotencykey' => 'cursor-a']);
        $DB->insert_record('local_ustar_notifications', $notice + ['timecreated' => $time, 'idempotencykey' => 'cursor-b']);
        $expected = communication::notifications($userid, 3);
        $this->assertCount(3, $expected);
        $this->assertContains('Core', array_column($expected, 'subject'));
        $DB->insert_record('local_ustar_notifications', $notice + ['timecreated' => $time + 1, 'idempotencykey' => 'cursor-c']);
        foreach ([0, 1] as $i) {
            $last = $expected[$i];
            $next = communication::notifications($userid, 1, [
                'time' => $time, 'source' => $last['source'], 'id' => $last['id'],
            ]);
            $this->assertSame([$expected[$i + 1]], $next);
        }
        // A core row sorts just after a local row with the same id and timestamp.
        $cursor = ['time' => $time, 'id' => $coreid];
        $this->assertSame('Core', communication::notifications($userid, 1, $cursor + ['source' => 'local'])[0]['subject']);
        $this->assertNotContains('Core', array_column(communication::notifications($userid, 3,
            $cursor + ['source' => 'moodle']), 'subject'));
    }

    public function test_directory_search_finds_colleague_without_existing_conversation(): void {
        $found = communication::search_users($this->users[0]->id, 'Person3');
        $this->assertContains((int)$this->users[3]->id, array_column($found, 'id'));
        $conversation = communication::start($this->users[0]->id, $this->users[3]->id);
        $this->assertSame($conversation, communication::start($this->users[0]->id, $this->users[3]->id));
    }

    private function group(): int {
        return chat_groups::create($this->users[0]->id, 'Рабочая группа', [$this->users[1]->id, $this->users[2]->id]);
    }
    public function test_multiple_native_groups_and_member_management(): void {
        global $DB;
        $id = $this->group(); $second = $this->group();
        $this->assertNotSame($id, $second);
        $record = $DB->get_record('message_conversations', ['id' => $id], '*', MUST_EXIST);
        $this->assertNull($record->component);
        $this->assertSame(chat_groups::ITEMTYPE, $record->itemtype);
        $this->assertSame((int)$this->users[0]->id, (int)$record->itemid);
        $this->assertSame('Рабочая группа', communication::conversation($this->users[0]->id, $id)['title']);
        $this->assertContains($id, array_column(communication::conversations($this->users[0]->id), 'id'));
        $this->assertSame(3, \core_message\api::count_conversation_members($id));
        chat_groups::change($this->users[0]->id, $id, 'rename', 'Новый заголовок');
        chat_groups::change($this->users[0]->id, $id, 'add', '', [$this->users[3]->id, $this->users[3]->id]);
        $this->assertSame(4, \core_message\api::count_conversation_members($id));
        $this->assertSame('Новый заголовок', $DB->get_field('message_conversations', 'name', ['id' => $id]));
        $message = communication::send($this->users[0]->id, $id, 'Файл', [], str_repeat('a', 32));
        get_file_storage()->create_file_from_string(['contextid' => \context_system::instance()->id,
            'component' => 'local_ustar', 'filearea' => chat_files::AREA, 'itemid' => $message,
            'filepath' => '/', 'filename' => 'fixture.txt'], 'Private fixture');
        $this->assertTrue(chat_files::can_read($this->users[3]->id, $message));
        chat_groups::change($this->users[0]->id, $id, 'remove', '', [$this->users[3]->id]);
        $this->assertFalse(chat_files::can_read($this->users[3]->id, $message));
        $this->assertFalse(chat_files::can_read($this->users[3]->id, $message + 100000));
    }
    public function test_member_cannot_manage_group(): void {
        $id = $this->group(); $this->setUser($this->users[1]);
        $this->expectException(\invalid_parameter_exception::class);
        chat_groups::change($this->users[1]->id, $id, 'rename', 'Intrusion');
    }
    public function test_creator_cannot_remove_self(): void {
        $id = $this->group();
        $this->expectException(\invalid_parameter_exception::class);
        chat_groups::change($this->users[0]->id, $id, 'remove', '', [$this->users[0]->id]);
    }
    public function test_native_course_group_is_not_managed_by_workchat_controller(): void {
        $course = $this->getDataGenerator()->create_course();
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $conversation = \core_message\api::create_conversation(\core_message\api::MESSAGE_CONVERSATION_TYPE_GROUP,
            [$this->users[0]->id, $this->users[1]->id], 'Course group',
            \core_message\api::MESSAGE_CONVERSATION_ENABLED, 'core_group', 'groups', $group->id,
            \context_course::instance($course->id)->id);
        $this->assertFalse(chat_groups::can_manage($this->users[0]->id, $conversation->id));
    }
    public function test_retry_receipt_deduplicates_and_detects_changed_payload(): void {
        global $DB;
        $id = $this->group(); $token = str_repeat('b', 32);
        $first = communication::send($this->users[0]->id, $id, 'Once', [], $token);
        $this->assertSame($first, communication::send($this->users[0]->id, $id, 'Once', [], $token));
        $this->assertSame(1, $DB->count_records('messages', ['conversationid' => $id]));
        $this->expectException(\invalid_parameter_exception::class);
        communication::send($this->users[0]->id, $id, 'Changed', [], $token);
    }
    public function test_history_opens_latest_page_and_native_deletion_hides_files(): void {
        global $DB;
        $id = $this->group(); $ids = [];
        for ($i = 0; $i < 75; $i++) {
            $ids[] = $DB->insert_record('messages', (object)['useridfrom' => $this->users[0]->id,
                'conversationid' => $id, 'fullmessage' => 'Message ' . $i, 'fullmessageformat' => FORMAT_PLAIN,
                'smallmessage' => 'Message ' . $i, 'timecreated' => 10000 + $i]);
        }
        $page = communication::conversation($this->users[0]->id, $id);
        $this->assertCount(50, $page['messages']);
        $this->assertSame((int)$ids[74], end($page['messages'])['id']);
        $this->assertTrue($page['hasolder']);
        $older = communication::conversation($this->users[0]->id, $id, 50);
        $this->assertCount(25, $older['messages']); $this->assertFalse($older['hasolder']);
        $this->assertTrue(chat_files::can_read($this->users[1]->id, $ids[74]));
        \core_message\api::delete_message($this->users[1]->id, $ids[74]);
        $this->assertFalse(chat_files::can_read($this->users[1]->id, $ids[74]));
    }

    public function test_delta_changes_only_the_necessary_bodies_and_group_search_respects_membership(): void {
        global $DB;
        $id = $this->group();
        $sender = (int)$this->users[0]->id;
        $recipient = (int)$this->users[1]->id;
        $first = communication::send($sender, $id, 'First body');
        $second = communication::send($sender, $id, 'Search needle');
        $this->setUser($this->users[1]);
        $this->assertSame([$id], array_column(communication::groups_by_title($recipient, 'Рабочая', 0), 'id'));
        $update = communication::update($recipient, $id, [$first], true);
        $this->assertSame([$first, $second], $update['ids']);
        $this->assertSame([$second], array_column($update['messages'], 'id'));
        $this->assertSame([], communication::update($recipient, $id, $update['ids'], true)['messages']);
        $this->assertSame([$second], communication::conversation($recipient, $id, 0, 0, 'needle')['ids']);
        $DB->set_field('messages', 'timecreated', time() - MINSECS, ['id' => $second]);
        $this->assertSame('First body', communication::groups_by_title($recipient, 'Рабочая', 0)[0]['preview']);
        \core_message\api::delete_message($recipient, $second);
        $this->assertSame([$first], communication::update($recipient, $id, $update['ids'], true)['ids']);
        $this->setUser($this->users[3]);
        $this->assertSame([], communication::groups_by_title((int)$this->users[3]->id, 'Рабочая', 0));
    }
    public function test_search_pages_share_one_visible_history_limit(): void {
        global $DB;
        $chat = $this->group();
        $author = (int)$this->users[0]->id;
        $batch = [];
        for ($i = 0; $i < 2002; $i++) {
            $text = $i < 2 || $i >= 1951 ? 'findme' : 'other';
            $batch[] = ['useridfrom' => $author, 'conversationid' => $chat, 'fullmessage' => $text,
                'fullmessageformat' => FORMAT_PLAIN, 'smallmessage' => $text, 'timecreated' => 100];
        }
        $DB->insert_records('messages', $batch);
        $first = chat_history::window($author, $chat, query: 'findme');
        $this->assertCount(50, $first['ids']);
        $this->assertTrue($first['hasolder']);
        $second = chat_history::window($author, $chat, before: $first['oldest'], query: 'findme');
        $this->assertCount(1, $second['ids']);
        $this->assertFalse($second['hasolder']);
    }

    public function test_reply_edit_and_pin_respect_native_visibility(): void {
        $chat = $this->group();
        $sender = (int)$this->users[0]->id;
        $reader = (int)$this->users[1]->id;
        $original = communication::send($sender, $chat, 'Original');
        $reply = communication::send($sender, $chat, 'Reply', [], '', 0, $original);
        chat_actions::mutate($sender, $chat, 0, 'pin', $original, '', 0);
        chat_actions::mutate($sender, $chat, 0, 'edit', $original, 'Revised', 0);
        $this->setUser($this->users[1]);
        $update = communication::update($reader, $chat, [$original, $reply], false);
        $this->assertSame([$original, $reply], array_column($update['messages'], 'id'));
        $this->assertSame('Revised', $update['pin']['text']);
        $thread = communication::conversation($reader, $chat);
        $this->assertSame($original, $thread['messages'][1]['reply']['id']);
        $this->assertSame([], communication::update($reader, $chat, [$original, $reply], false, [$original => 1], [$reply => 2])['messages']);
        \core_message\api::delete_message($reader, $original);
        $thread = communication::conversation($reader, $chat);
        $this->assertNull($thread['pin']);
        $this->assertTrue($thread['messages'][0]['missingreply']);
        $this->expectException(\invalid_parameter_exception::class);
        communication::send($reader, $chat, 'Invalid quote', [], '', 0, $original);
    }

    public function test_edits_reject_stale_revisions_and_non_authors(): void {
        $chat = $this->group();
        $sender = (int)$this->users[0]->id;
        $message = communication::send($sender, $chat, 'First');
        chat_actions::mutate($sender, $chat, 0, 'edit', $message, 'Second', 0);
        try {
            chat_actions::mutate($sender, $chat, 0, 'edit', $message, 'Stale', 0);
            $this->fail('A stale edit succeeded');
        } catch (chat_input_error $e) {
            $this->assertStringContainsString('изменилось', $e->notice);
        }
        $this->setUser($this->users[1]);
        $this->expectException(chat_input_error::class);
        chat_actions::mutate((int)$this->users[1]->id, $chat, 0, 'edit', $message, 'Not mine', 1);
    }

    public function test_folders_are_private_and_drop_chats_after_removal(): void {
        $chat = $this->group();
        $owner = (int)$this->users[0]->id;
        $member = (int)$this->users[1]->id;
        chat_groups::change($owner, $chat, 'transfer', '', [$member]);
        $this->assertFalse(chat_groups::can_manage($owner, $chat));
        $this->assertTrue(chat_groups::can_manage($member, $chat));
        $folder = chat_folders::change($owner, 'foldercreate', '', 0, 'Work');
        chat_folders::change($owner, 'foldermove', $folder, $chat, '');
        $this->assertSame([], chat_folders::read($member));
        $ids = chat_folders::read($owner)[$folder]['ids'];
        $this->assertSame([$chat], array_column(communication::folder_conversations($owner, $ids, 0, ''), 'id'));
        $this->setUser($this->users[1]);
        chat_groups::change($member, $chat, 'remove', '', [$owner]);
        $this->setUser($this->users[0]);
        $this->assertSame([], communication::folder_conversations($owner, $ids, 0, ''));
    }

    public function test_outsider_cannot_read_even_with_admin_authority(): void {
        $id = $this->group(); $this->setAdminUser();
        $this->expectException(\invalid_parameter_exception::class);
        communication::conversation(get_admin()->id, $id);
    }
    public function test_actor_id_cannot_impersonate_another_user(): void {
        $id = $this->group();
        $this->expectException(\invalid_parameter_exception::class);
        communication::send($this->users[1]->id, $id, 'Impersonation');
    }
    public function test_disabled_conversation_rejects_send(): void {
        global $DB;
        $id = $this->group(); $DB->set_field('message_conversations', 'enabled', 0, ['id' => $id]);
        $this->expectException(\invalid_parameter_exception::class);
        communication::send($this->users[0]->id, $id, 'Disabled');
    }
    public function test_pending_employee_cannot_create_group(): void {
        employment::register_pending($this->users[0]->id);
        $this->expectException(\invalid_parameter_exception::class); $this->group();
    }
    public function test_private_recipient_is_not_invited(): void {
        set_user_preference('message_blocknoncontacts', \core_message\api::MESSAGE_PRIVACY_ONLYCONTACTS, $this->users[2]->id);
        $this->expectException(\invalid_parameter_exception::class); $this->group();
    }
    public function test_position_search_respects_messaging_privacy_and_employment(): void {
        global $DB;
        $context = \context_system::instance();
        $viewerrole = $this->getDataGenerator()->create_role();
        assign_capability('moodle/user:viewdetails', CAP_ALLOW, $viewerrole, $context->id);
        role_assign($viewerrole, $this->users[0]->id, $context->id);
        if (!$DB->record_exists('user_info_field', ['shortname' => 'ustar_position'])) {
            $this->getDataGenerator()->create_custom_profile_field([
                'shortname' => 'ustar_position', 'name' => 'Position', 'datatype' => 'text',
            ]);
        }
        foreach (array_slice($this->users, 1) as $person) {
            people::set_position_id($person->id, 'retail_seller');
        }
        set_user_preference('message_blocknoncontacts', \core_message\api::MESSAGE_PRIVACY_ONLYCONTACTS, $this->users[2]->id);
        employment::register_pending($this->users[3]->id);

        $found = communication::search_users($this->users[0]->id, 'продавец консультант');
        $this->assertSame([(int)$this->users[1]->id], array_column($found, 'id'));
        $this->assertSame(['Продавец-консультант'], array_column($found, 'position'));
    }
    public function test_local_path_cannot_be_supplied_as_an_upload(): void {
        $this->expectException(\invalid_parameter_exception::class);
        chat_files::validate([['filename' => 'fixture.txt', 'size' => 1, 'tmp' => __FILE__]]);
    }
}
