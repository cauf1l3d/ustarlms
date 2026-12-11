<?php
namespace local_ustar;

use core_message\api as messaging;
use local_ustar\briefing\meetings;
use local_ustar\task_workspace\{discussion, recipients, service};

defined('MOODLE_INTERNAL') || die();

#[\PHPUnit\Framework\Attributes\CoversClass(chat_channels::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(workplace_attention::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(chat_feed_links::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(chat_reactions::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(chat_preferences::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(meetings::class)]
final class workplace_communications_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        set_config('messaging', 1);
        set_config('messagingallusers', 1);
    }

    private function employee(): int {
        $id = (int)$this->getDataGenerator()->create_user(['email' => random_string(10) . '@example.invalid'])->id;
        $context = \context_system::instance();
        $role = create_role('Workplace communications test', 'wc_' . random_string(8), '');
        assign_capability('local/ustar:use', CAP_ALLOW, $role, $context->id);
        assign_capability('moodle/site:sendmessage', CAP_ALLOW, $role, $context->id);
        role_assign($role, $id, $context->id);
        set_user_preference('message_blocknoncontacts', messaging::MESSAGE_PRIVACY_SITE, $id);
        return $id;
    }

    public function test_peer_assignment_does_not_grant_team_access(): void {
        global $DB;
        $author = $this->employee();
        $peer = $this->employee();
        $other = $this->employee();
        $this->setUser($author);
        $this->assertFalse(service::can_manage($author));
        $this->assertFalse(learning_tasks::can_assign($author, $peer));
        $this->assertTrue(meetings::can_book($author));
        foreach ([$author, $peer] as $receiver) {
            $target = ['mode' => 'person', 'department' => '', 'position' => '', 'user' => $receiver,
                'token' => recipients::token([$receiver]), 'request' => random_string(32)];
            $input = ['title' => 'Peer work', 'date' => gmdate('Y-m-d'), 'clock' => '15:00'];
            $created = service::create_target($author, $target, $input);
            $id = $created['first'];
            $this->assertSame($created, service::create_target($author, $target, $input));
            $task = $DB->get_record('local_ustar_learning_tasks', ['id' => $id], '*', MUST_EXIST);
            $this->assertSame($receiver !== $author, (bool)$task->requirereview);
            $this->assertSame($author, service::reviewer($task));
            $this->assertTrue(service::can_view_record($task, $author));
            $this->assertFalse(service::can_view_record($task, $other));
            $this->assertNotNull(discussion::readable($author, $id));
            $this->assertNull(discussion::readable($other, $id));
        }
        $this->assertSame(2, service::rows($author, 'outgoing')['total']);
        $this->expectException(\required_capability_exception::class);
        service::rows($author, 'team');
    }

    public function test_channel_reader_can_react_and_mute_but_cannot_publish_using_moodle_or_ustar(): void {
        global $DB;
        $author = $this->employee();
        $reader = $this->employee();
        $this->setUser($author);
        $key = bin2hex(random_bytes(16));
        $channel = chat_channels::create($author, 'Announcements', [$reader], $key);
        $this->assertSame($channel, chat_channels::create($author, 'Announcements', [$reader], $key));
        $message = communication::send($author, $channel, 'New opening times');
        $this->assertFalse($DB->record_exists('message_conversation_members', ['conversationid' => $channel]));
        $this->setUser($reader);
        $this->assertFalse(messaging::can_send_message_to_conversation($reader, $channel));
        $this->assertFalse(communication::conversation($reader, $channel)['cansend']);
        chat_reactions::set($reader, $channel, 0, $message, '👍');
        chat_reactions::set($reader, $channel, 0, $message, '👍');
        $this->assertSame(1, chat_reactions::states($reader, [$message])[$message][0]['count']);
        chat_reactions::set($reader, $channel, 0, $message, '🔥');
        $this->assertSame('🔥', chat_reactions::states($reader, [$message])[$message][0]['emoji']);
        chat_preferences::set_muted($reader, $channel, 0, true);
        $this->assertTrue(chat_preferences::muted($reader, $channel));
        $this->expectException(chat_input_error::class);
        communication::send($reader, $channel, 'Readers cannot publish');
    }

    public function test_channel_roster_has_exact_department_scope_and_admin_can_enroll_all(): void {
        global $DB;
        $lead = $this->employee();
        $member = $this->employee();
        $outside = $this->employee();
        $suspended = $this->employee();
        $DB->set_field('user', 'suspended', 1, ['id' => $suspended]);
        $head = $DB->insert_record('local_ustar_staff_places', (object)[
            'placecode' => 'channel-test-head', 'departmentid' => 'retail', 'positionid' => 'retail_head',
        ]);
        $place = $DB->insert_record('local_ustar_staff_places', (object)[
            'placecode' => 'channel-test-member', 'departmentid' => 'retail', 'positionid' => 'retail_seller',
            'managerplaceid' => $head,
        ]);
        foreach ([$lead => $head, $member => $place] as $userid => $staffplace) {
            $DB->insert_record('local_ustar_assignments', (object)[
                'userid' => $userid, 'staffplaceid' => $staffplace, 'assignmenttype' => 'primary',
            ]);
        }
        $DB->set_field('user', 'firstname', 'Scoped Candidate', ['id' => $member]);
        $DB->set_field('user', 'firstname', 'Scoped Candidate', ['id' => $outside]);
        $this->setUser($lead);
        $this->assertSame([$member], array_column(chat_channels::invite_candidates($lead, 0, 'Scoped Candidate'), 'id'));
        try {
            chat_channels::create($lead, 'Unavailable audience', [$outside], bin2hex(random_bytes(16)));
            $this->fail('Channel creation must apply the same department scope as enrollment');
        } catch (chat_input_error $error) {
            $this->assertStringContainsString('недоступен', $error->notice);
        }
        $channel = chat_channels::create($lead, 'Department channel', [], bin2hex(random_bytes(16)));
        $this->assertSame('Добавлено участников: 1', chat_channels::change($lead, $channel, 'channelbulk', []));
        $this->assertSame('Новых участников для добавления нет.', chat_channels::change($lead, $channel, 'channelbulk', []));
        $this->assertEqualsCanonicalizing([$lead, $member], chat_channels::member_ids($channel));
        $this->setUser($member);
        try {
            chat_channels::editor($member, $channel);
            $this->fail('A reader cannot access the settings');
        } catch (chat_access_exception $error) {
            $this->assertSame('reader', chat_channels::role($member, $channel));
        }
        $this->setAdminUser();
        $admin = (int)get_admin()->id;
        $all = chat_channels::create($admin, 'Company channel', [], bin2hex(random_bytes(16)));
        $this->assertSame('Добавлено участников: 3', chat_channels::change($admin, $all, 'channelbulk', []));
        $this->assertEqualsCanonicalizing([$admin, $lead, $member, $outside], chat_channels::member_ids($all));
        chat_channels::change($admin, $all, 'channeledit', [$outside]);
        $this->assertSame('editor', chat_channels::role($outside, $all));
        chat_channels::change($admin, $all, 'channelrename', [], 'Renamed company channel');
        $this->assertSame('Renamed company channel', chat_channels::editor($admin, $all)['channelname']);
        chat_channels::change($admin, $all, 'channelremove', [$outside]);
        $this->assertNotContains($outside, chat_channels::member_ids($all));
    }

    public function test_attention_uses_the_viewers_unread_records_and_current_access(): void {
        global $DB;
        $sender = $this->employee();
        $receiver = $this->employee();
        $outside = $this->employee();
        $this->setUser($sender);
        $channel = chat_channels::create($sender, 'private channel', [$receiver], bin2hex(random_bytes(16)));
        $id = communication::send($sender, $channel, 'Preview from the sender');
        $this->assertIsInt($id);
        $this->setAdminUser();
        $admin = (int)get_admin()->id;
        $date = gmdate('Y-m-d', time() + 2 * DAYSECS);
        $task = service::create($admin, $receiver, ['title' => 'Current task title', 'date' => $date, 'clock' => '12:30']);
        $notify = $DB->get_record('local_ustar_notifications',
            ['userid' => $receiver, 'idempotencykey' => 'task-assigned:' . $task], '*', MUST_EXIST);
        $this->setUser($receiver);
        $counts = workplace_attention::counts($receiver);
        $this->assertSame(1, $counts['messages']);
        $this->assertSame(1, $counts['tasks']);
        $events = array_column(workplace_attention::recent($receiver, time() - 10), null, 'kind');
        $this->assertSame('Preview from the sender', $events['message']['text']);
        $this->assertSame('Current task title', $events['task']['text']);
        communication::mark_notification($receiver, (int)$notify->id);
        $this->assertSame(0, workplace_attention::counts($receiver)['tasks']);
        chat_preferences::set_muted($receiver, $channel, 0, true);
        $this->assertSame([], workplace_attention::recent($receiver, time() - 10));
        $this->setUser($outside);
        $this->assertSame([], workplace_attention::recent($outside, time() - 10));
        $this->setUser($sender);
        chat_channels::change($sender, $channel, 'channelremove', [$receiver]);
        $this->setUser($receiver);
        $this->assertSame(0, workplace_attention::counts($receiver)['messages']);
    }

    public function test_shared_feed_card_enforces_recipient_scope_and_rechecks_visibility(): void {
        global $DB;
        $author = $this->employee();
        $reader = $this->employee();
        $outsider = $this->employee();
        $this->setUser($author);
        $post = $DB->insert_record('local_ustar_feed_posts', (object)[
            'actoruserid' => $author, 'publishertype' => 'person', 'publisherid' => (string)$author,
            'status' => 'published', 'body' => 'Specific audience',
            'publishedat' => time(), 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $DB->insert_record('local_ustar_feed_audience', (object)[
            'postid' => $post, 'scopekind' => 'user', 'scopeid' => (string)$reader,
        ]);
        $channel = chat_channels::create($author, 'Targeted', [$reader], bin2hex(random_bytes(16)));
        $share = communication::send($author, $channel, '', feedpostid: $post, autochannel: true);
        $this->assertSame($share, communication::send($author, $channel, '', feedpostid: $post, autochannel: true));
        $this->assertNotNull(chat_feed_links::card($post, $reader));
        $this->assertNull(chat_feed_links::card($post, $outsider));
        $DB->set_field('local_ustar_feed_posts', 'status', 'hidden', ['id' => $post]);
        $this->assertSame('', chat_feed_links::cards($reader, [$share])[$share]['url']);
    }
}
