<?php
namespace local_ustar;
use local_ustar\task_workspace\{service, policy, calendar, worker, recipients, inline_checklist};
defined('MOODLE_INTERNAL') || die();

#[\PHPUnit\Framework\Attributes\CoversClass(service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(policy::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(calendar::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(worker::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(recipients::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(inline_checklist::class)]
final class task_workspace_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp(); $this->resetAfterTest(true); $this->setAdminUser();
    }
    private function employee(): \stdClass { return $this->getDataGenerator()->create_user(); }
    private function grant(int $id, array $caps): void {
        $ctx = \context_system::instance();
        $role = create_role('Workspace fixture', 'tw_' . random_string(8), 'Synthetic test');
        foreach ($caps as $cap) { assign_capability($cap, CAP_ALLOW, $role, $ctx->id); }
        role_assign($role, $id, $ctx->id); accesslib_clear_all_caches(true);
    }
    private function input(array $extra = []): array {
        return $extra + ['kind' => 'task', 'title' => 'Fixture work', 'date' => gmdate('Y-m-d'),
            'clock' => '17:00', 'policy' => policy::validate(['timezone' => 'UTC', 'mode' => 'calendar', 'weekdays' => [1,2,3,4,5,6,7]])];
    }
    private function task(\stdClass $user, array $extra = []): int {
        return service::create((int)get_admin()->id, (int)$user->id, $this->input($extra));
    }
    private function version(int $id): int { global $DB; return (int)$DB->get_field('local_ustar_learning_tasks', 'version', ['id' => $id]); }

    /** One director, a direct head, two staff in the same position, and an unrelated branch. */
    private function audience_fixture(): array {
        global $DB;
        $users = [];
        foreach (['director', 'head', 'first', 'second', 'outsider'] as $key) {
            $users[$key] = (int)$this->employee()->id;
        }
        $parents = [];
        foreach (['director' => ['corp', 'corp_head', null], 'head' => ['retail', 'retail_head', 'director'],
                'first' => ['retail', 'retail_seller', 'head'], 'second' => ['retail', 'retail_seller', 'head'],
                'outsider' => ['opt', 'opt_manager', null]] as $key => [$dept, $position, $parent]) {
            $parents[$key] = $DB->insert_record('local_ustar_staff_places', (object)[
                'placecode' => 'audience_' . $key, 'departmentid' => $dept, 'positionid' => $position,
                'managerplaceid' => $parent ? $parents[$parent] : null,
            ]);
            $DB->insert_record('local_ustar_assignments', (object)[
                'staffplaceid' => $parents[$key], 'userid' => $users[$key], 'assignmenttype' => 'primary',
            ]);
        }
        $this->grant($users['director'], ['local/ustar:viewteam']);
        $this->grant($users['head'], ['local/ustar:viewteam']);
        return [$users, $parents];
    }

    private function audience_target(string $mode, string $department, string $position, int ...$ids): array {
        return ['mode' => $mode, 'department' => $department, 'position' => $position,
            'user' => $mode === 'person' ? reset($ids) : 0,
            'token' => recipients::token($ids), 'request' => random_string(32)];
    }

    public function test_department_targets_the_head_and_respects_scope(): void {
        global $DB;
        [$users] = $this->audience_fixture();
        $this->setUser($users['director']);
        $catalog = recipients::catalog($users['director']);
        $this->assertSame($users['head'], $catalog['departments']['retail']['head']);
        $target = $this->audience_target('department', 'retail', '', $users['head']);
        $result = service::create_target($users['director'], $target, $this->input());
        $this->assertSame(1, $result['count']);
        $this->assertEquals($users['head'], $DB->get_field('local_ustar_learning_tasks', 'assigneeid', ['id' => $result['first']]));
        $this->setUser($users['head']);
        $this->assertArrayNotHasKey('head', recipients::catalog($users['head'])['departments']['retail']);
        $this->assertArrayNotHasKey('opt_manager', recipients::catalog($users['head'])['positions']);
    }

    public function test_acting_head_and_ambiguous_department(): void {
        global $DB;
        [$users, $places] = $this->audience_fixture();
        $DB->insert_record('local_ustar_assignments', (object)[
            'staffplaceid' => $places['head'], 'userid' => $users['first'], 'assignmenttype' => 'acting',
        ]);
        $this->setUser($users['director']);
        $this->assertSame($users['first'], recipients::catalog($users['director'])['departments']['retail']['head']);
        $DB->insert_record('local_ustar_assignments', (object)[
            'staffplaceid' => $places['head'], 'userid' => $users['second'], 'assignmenttype' => 'acting',
        ]);
        $this->assertArrayNotHasKey('head', recipients::catalog($users['director'])['departments']['retail']);
    }

    public function test_position_creates_individual_tasks_and_replay_is_idempotent(): void {
        global $DB;
        [$users] = $this->audience_fixture();
        $this->setUser($users['head']);
        $target = $this->audience_target('position', '', 'retail_seller', $users['first'], $users['second']);
        $input = $this->input();
        $result = service::create_target($users['head'], $target, $input);
        $this->assertSame(2, $result['count']);
        $this->assertSame($result, service::create_target($users['head'], $target, $input));
        $tasks = $DB->get_fieldset_select('local_ustar_learning_tasks', 'assigneeid', 'assignerid = ?', [$users['head']]);
        $this->assertEqualsCanonicalizing([$users['first'], $users['second']], array_map('intval', $tasks));
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('taskassignmentduplicate', 'local_ustar'));
        service::create_target($users['head'], $target, $this->input(['title' => 'Different request']));
    }

    public function test_position_roster_changed_after_preview_leaves_no_tasks(): void {
        global $DB;
        [$users] = $this->audience_fixture();
        $this->setUser($users['head']);
        $target = $this->audience_target('position', 'retail', 'retail_seller', $users['first'], $users['second']);
        $DB->set_field('user', 'suspended', 1, ['id' => $users['second']]);
        try {
            service::create_target($users['head'], $target, $this->input());
            $this->fail('Expected the stale audience to be rejected');
        } catch (\moodle_exception $error) {
            $this->assertSame('taskassignmentchanged', $error->errorcode);
            $this->assertFalse($DB->record_exists('local_ustar_learning_tasks', ['assignerid' => $users['head']]));
        }
    }

    public function test_manager_can_follow_own_peer_task_across_departments(): void {
        [$users] = $this->audience_fixture();
        $this->setUser($users['head']);
        $this->grant($users['outsider'], ['local/ustar:use']);
        $this->assertFalse(learning_tasks::can_assign($users['head'], $users['outsider']));
        $target = $this->audience_target('person', '', '', $users['outsider']);
        $task = service::create_target($users['head'], $target, $this->input())['first'];
        $this->assertContains($task, array_column(service::rows($users['head'], 'outgoing')['items'], 'id'));
        $this->assertContains($task, array_column(service::rows($users['head'], 'accessible')['items'], 'id'));
        $this->assertNotContains($task, array_column(service::rows($users['head'], 'team')['items'], 'id'));
    }

    public function test_due_days_include_later_pages_and_respect_task_filters_and_access(): void {
        global $DB;
        $employee = $this->employee();
        $outsider = $this->employee();
        $taskid = $this->task($employee, ['title' => 'Calendar fixture']);
        $table = 'local_ustar_learning_tasks';
        $task = $DB->get_record($table, ['id' => $taskid], '*', MUST_EXIST);
        unset($task->id);
        $DB->set_field($table, 'dueat', null, ['id' => $taskid]);
        $first = new \DateTimeImmutable('2026-10-01', new \DateTimeZone('Europe/Moscow'));
        $second = $first->modify('+1 day');
        $third = $second->modify('+1 day');
        $end = $first->modify('+1 month');
        $task->dueat = $first->getTimestamp();
        for ($i = 0; $i < 50; $i++) {
            $DB->insert_record($table, $task);
        }
        $task->dueat = $second->getTimestamp();
        $DB->insert_record($table, $task);
        $task->dueat = $third->getTimestamp();
        $task->assigneeid = $outsider->id;
        $DB->insert_record($table, $task);
        $task->assigneeid = $employee->id;
        $task->archivedat = time();
        $DB->insert_record($table, $task);

        $actor = (int)$employee->id;
        $this->setUser($employee);
        $page = service::rows($actor, 'mine', 'active', 0, $first->getTimestamp(), $end->getTimestamp(), 'Calendar fixture');
        $this->assertTrue($page['hasmore']);
        $this->assertSame([$first->getTimestamp()], array_values(array_unique(array_column($page['items'], 'dueat'))));
        $this->assertSame(['2026-10-01', '2026-10-02'], array_values(
            service::due_days($actor, 'mine', 'active', 'Calendar fixture', $first, $end)));
        $this->assertSame([], service::due_days($actor, 'mine', 'done', 'Calendar fixture', $first, $end));
        $this->assertSame([], service::due_days($actor, 'mine', 'active', 'another title', $first, $end));
    }

    public function test_project_participation_checklist_and_archive(): void {
        [$users] = $this->audience_fixture();
        $head = $users['head'];
        $performer = $users['first'];
        $coworker = $users['second'];
        $observer = (int)$this->employee()->id;
        $actor = (int)get_admin()->id;
        $project = \local_ustar\task_workspace\projects::save($actor, 0, 0, [
            'title' => 'Migration', 'description' => 'Review Academy', 'status' => 'active',
            'startdate' => '', 'enddate' => '',
        ], [$performer, $coworker, $observer], [$head]);
        $id = service::create_target($actor, $this->audience_target('person', '', '', $performer),
            $this->input(['projectid' => $project, 'important' => true, 'checklist' => "First
Second",
                'coworkerids' => [$coworker], 'observerids' => [$observer]]))['first'];
        $this->setUser($observer);
        $this->assertFalse(service::detail($id, $observer)['canexecute']);
        $this->assertSame(1, service::rows($observer, 'mine')['total']);
        $this->setUser($coworker);
        $task = service::detail($id, $coworker);
        $this->assertTrue($task['important']);
        $this->assertTrue($task['canexecute']);
        $this->assertSame(['First', 'Second'], array_column($task['fields'], 'label'));
        service::report($id, $coworker, $task['version'], ['field_1' => '1', 'field_2' => '1'], 'Complete', true);
        $this->setAdminUser();
        service::archive($id, $actor, $this->version($id), true);
        $this->assertSame(0, service::rows($actor, 'outgoing')['total']);
        $this->assertSame(1, service::rows($actor, 'outgoing', archive: true)['total']);
        service::archive($id, $actor, $this->version($id), false);
        $this->assertSame(1, service::rows($actor, 'outgoing')['total']);
        $this->setUser($users['outsider']);
        $this->expectException(\required_capability_exception::class);
        \local_ustar\task_workspace\projects::get($project, $users['outsider']);
    }

    public function test_checklist_item_executor_completes_only_the_assigned_item(): void {
        $main = $this->employee();
        $executor = (int)$this->employee()->id;
        $observer = (int)$this->employee()->id;
        $id = $this->task($main, ['checklistitems' => ['Parent', 'Child'], 'checklistdepths' => [0, 1],
            'checklistdetails' => [[], ['assigneeid' => $executor, 'observerid' => $observer, 'due' => '2027-01-08T11:10']]]);
        $this->setUser($executor);
        $view = service::detail($id, $executor);
        $this->assertFalse($view['canexecute']);
        $this->assertSame('1.1', $view['fields'][1]['number']);
        $this->assertSame($observer, $view['fields'][1]['observerid']);
        $this->assertSame(calendar::timestamp('2027-01-08', '11:10', 'UTC'), $view['fields'][1]['dueat']);
        service::set_checklist_progress($id, $executor, $view['version'], 'field_2', true);

        $this->setUser($observer);
        $view = service::detail($id, $observer);
        $this->assertSame(1, $view['checkanswers']['field_2']);
        $this->assertSame([], $view['reports']);
        try {
            service::set_checklist_progress($id, $observer, $view['version'], 'field_2', false);
            $this->fail('An item observer may not change completion');
        } catch (\required_capability_exception $error) {
            $this->assertSame($view['version'], $this->version($id));
        }

        $this->setUser($main);
        service::report($id, (int)$main->id, $this->version($id), ['field_1' => '1', 'field_2' => '0'], 'Ready', true);
        $final = service::detail($id, (int)$main->id)['reports'][0];
        $this->assertSame('final', $final->status);
        $this->assertSame(['field_1' => 1, 'field_2' => 1], json_decode($final->answersjson, true));
    }

    public function test_removing_item_observer_preserves_only_independent_task_access(): void {
        $main = $this->employee();
        $observer = (int)$this->employee()->id;
        $first = (int)$this->employee()->id;
        $second = (int)$this->employee()->id;
        foreach ([false, true] as $coworker) {
            $id = $this->task($main, ['checklistitems' => ['One', 'Two'], 'checklistdepths' => [0, 0],
                'coworkerids' => $coworker ? [$observer] : [],
                'checklistdetails' => [['assigneeid' => $first, 'observerid' => $observer], ['assigneeid' => $second]]]);
            $this->assertNotNull(task_workspace\discussion::readable($observer, $id));
            service::edit_checklist_item($id, (int)get_admin()->id, $this->version($id), 'field_1',
                ['assigneeid' => $first], [], []);
            $this->assertSame($coworker, (bool)task_workspace\discussion::readable($observer, $id));
            if ($coworker) {
                $this->assertTrue(service::detail($id, $observer)['canexecute']);
            } else {
                try {
                    service::detail($id, $observer);
                    $this->fail('Former observer retained access');
                } catch (\required_capability_exception $error) {
                    $this->assertFalse(task_workspace\task_people::has($id, $observer));
                }
            }
        }
    }

    public function test_task_report_cannot_override_another_employees_checklist_item(): void {
        $main = $this->employee();
        $executor = (int)$this->employee()->id;
        $id = $this->task($main, ['checklistitems' => ['Independent item'], 'checklistdepths' => [0],
            'checklistdetails' => [['assigneeid' => $executor]]]);
        $this->setUser($main);
        $this->expectException(\invalid_parameter_exception::class);
        service::report($id, (int)$main->id, $this->version($id), ['field_1' => '1'], 'Not ready', true);
    }

    public function test_checklist_changes_remove_only_the_replaced_item_reader_and_own_file(): void {
        $owner = (int)get_admin()->id;
        $main = $this->employee();
        $observer = (int)$this->employee()->id;
        $id = $this->task($main);
        service::add_checklist($id, $owner, $this->version($id), ['checklistitems' => ['Documents', 'Photo'],
            'checklistdepths' => [0, 1], 'checklistdetails' => [['observerid' => $observer], []]], []);
        $files = get_file_storage();
        foreach (['field_1', 'field_2'] as $key) {
            $file = $files->create_file_from_string(['contextid' => \context_system::instance()->id, 'component' => 'local_ustar',
                'filearea' => task_files::CHECKLIST, 'itemid' => $id, 'filepath' => '/' . $key . '/', 'filename' => 'same.txt'], $key);
            $ids[$key] = $file->get_id();
        }
        try {
            service::edit_checklist_item($id, $owner, $this->version($id), 'field_1', [], [], [$ids['field_2']]);
            $this->fail('An item cannot delete a sibling file');
        } catch (\invalid_parameter_exception $error) {
            $this->assertCount(2, task_files::checklist_files($id));
        }
        service::edit_checklist_item($id, $owner, $this->version($id), 'field_1', [], [], [$ids['field_1']]);
        $this->assertArrayNotHasKey('field_1', task_files::checklist_files($id));
        $this->assertArrayHasKey('field_2', task_files::checklist_files($id));
        $this->setUser($observer);
        $this->expectException(\required_capability_exception::class);
        service::detail($id, $observer);
    }

    public function test_checklist_series_preserves_people_and_shifts_item_deadlines(): void {
        global $DB;
        $owner = (int)get_admin()->id;
        $main = $this->employee();
        $executor = (int)$this->employee()->id;
        $tomorrow = gmdate('Y-m-d', time() + DAYSECS);
        $origin = $this->task($main, ['repeat' => true, 'enddate' => $tomorrow, 'checklistitems' => ['Daily item'],
            'checklistdepths' => [0], 'checklistdetails' => [['assigneeid' => $executor, 'due' => gmdate('Y-m-d') . 'T14:00']]]);
        $series = $DB->get_record('local_ustar_task_series', ['id' => service::meta($origin)->seriesid], '*', MUST_EXIST);
        $workspace = json_decode($series->workspacejson, true);
        $workspace['checklistfiles'] = true;
        $DB->set_field('local_ustar_task_series', 'workspacejson', service::json($workspace), ['id' => $series->id]);
        get_file_storage()->create_file_from_string(['contextid' => \context_system::instance()->id, 'component' => 'local_ustar',
            'filearea' => task_files::CHECKLIST_SERIES, 'itemid' => $series->id, 'filepath' => '/field_1/',
            'filename' => 'instructions.txt'], 'daily instructions');
        $this->assertSame(1, worker::run()['generated']);
        $this->assertSame(0, worker::run()['generated']);
        $next = (int)$DB->get_field('local_ustar_task_meta', 'taskid', ['seriesid' => $series->id, 'occurdate' => $tomorrow], MUST_EXIST);
        $task = service::detail($next, $executor);
        $this->assertFalse($task['canexecute']);
        $this->assertSame($executor, $task['fields'][0]['assigneeid']);
        $this->assertSame(calendar::timestamp($tomorrow, '14:00', 'UTC'), $task['fields'][0]['dueat']);
        $this->assertSame('instructions.txt', current($task['checkfiles']['field_1'])['name']);
    }

    public function test_business_clock_skips_weekends_exclusions_and_dst(): void {
        $p = policy::validate(['timezone' => 'Europe/Berlin', 'excludedates' => ['2026-03-30']]);
        $from = calendar::timestamp('2026-03-27', '17:00', $p['timezone']);
        $end = calendar::add_minutes($from, 120, $p);
        $this->assertSame(calendar::timestamp('2026-03-31', '10:00', $p['timezone']), $end);
        $p['mode'] = 'calendar'; $this->assertSame($from + 7200, calendar::add_minutes($from,120,$p));
    }
    public function test_invalid_calendar_date_is_rejected(): void {
        $this->expectException(\invalid_parameter_exception::class);
        calendar::timestamp('2026-02-30','09:00','UTC');
    }
    public function test_private_notes_do_not_enter_workspace_counts_or_details(): void {
        $user = $this->employee(); $id = $this->task($user);
        $this->setUser($user); $note = learning_tasks::create_note($user->id, 'Private fixture', 'Secret');
        $this->assertSame(1, service::rows($user->id,'mine')['total']);
        $this->assertSame(1, service::summary($user->id,'mine')['active']);
        $this->setAdminUser();
        $this->expectException(\required_capability_exception::class);
        learning_tasks::view($note['id'],get_admin()->id);
    }
    public function test_report_draft_submit_review_and_rewards_are_distinct(): void {
        global $DB; $user = $this->employee();
        $id = $this->task($user, ['date'=>gmdate('Y-m-d',time()-DAYSECS)]);
        $this->setUser($user);
        service::report($id,$user->id,1,[],'Draft result',false);
        $this->assertSame('assigned',$DB->get_field('local_ustar_learning_tasks','status',['id'=>$id]));
        service::report($id,$user->id,2,[],'Confirmed result',true);
        $this->assertSame('in_review',$DB->get_field('local_ustar_learning_tasks','status',['id'=>$id]));
        $this->assertSame(0,service::summary($user->id,'mine')['late']);
        $rows = service::analytics($user->id,'mine',time()-3*DAYSECS,time()+DAYSECS);
        $this->assertSame(0,(int)$rows[0]['accepted']);
        $this->assertSame(0,(int)$rows[0]['coins']);
        $this->setAdminUser(); learning_tasks::transition($id,get_admin()->id,'approve',3);
        $rows = service::analytics(get_admin()->id,'team',time()-3*DAYSECS,time()+DAYSECS);
        $this->assertSame(1,(int)$rows[0]['accepted']);
        $this->assertSame(10,(int)$rows[0]['coins']);
        $this->assertSame(2,$DB->count_records('local_ustar_task_reports',['taskid'=>$id]));
    }
    public function test_required_photo_cannot_be_bypassed_by_legacy_transition(): void {
        $user = $this->employee(); $id = $this->task($user,['requirephoto'=>true]); $this->setUser($user);
        $this->expectException(\invalid_parameter_exception::class);
        learning_tasks::transition($id,$user->id,'submit',1,'Claim without photo');
    }
    public function test_final_report_requires_photo_when_configured(): void {
        $user = $this->employee(); $id = $this->task($user,['requirephoto'=>true]); $this->setUser($user);
        $this->expectException(\invalid_parameter_exception::class);
        service::report($id,$user->id,1,[],'No photo',true);
    }
    public function test_stale_report_version_is_rejected(): void {
        $user = $this->employee(); $id = $this->task($user); $this->setUser($user);
        service::report($id,$user->id,1,[],'Draft',false);
        $this->expectException(\moodle_exception::class);
        service::report($id,$user->id,1,[],'Stale send',true);
    }
    public function test_actor_cannot_impersonate_creator(): void {
        $user = $this->employee(); $this->setUser($user);
        $this->expectException(\required_capability_exception::class);
        service::create(get_admin()->id,$user->id,$this->input());
    }
    public function test_template_versions_are_pinned_to_existing_tasks(): void {
        $user = $this->employee(); $admin = (int)get_admin()->id;
        $tpl = service::save_template($admin,0,0,'Original',[['key'=>'ready','label'=>'Ready','type'=>'check','required'=>true]],10,false);
        $id = $this->task($user,['kind'=>'checklist','templateid'=>$tpl]);
        service::save_template($admin,$tpl,1,'Changed',[['key'=>'new','label'=>'New','type'=>'number','required'=>true]],20,true);
        $detail = service::detail($id,$admin);
        $this->assertSame('ready',$detail['fields'][0]['key']); $this->assertSame(10,$detail['kpiweight']);
        $this->setUser($user); service::report($id,$user->id,1,['ready'=>1],'',true);
    }
    public function test_manager_change_revokes_old_read_and_approval(): void {
        global $DB;
        $old=$this->employee(); $new=$this->employee(); $employee=$this->employee();
        foreach([$old,$new] as $m){$this->grant($m->id,['local/ustar:viewteam']);}
        $managerplace=$DB->insert_record('local_ustar_staff_places',(object)[
            'placecode'=>'tw_manager','positionid'=>'retail_head','departmentid'=>'retail']);
        $employeeplace=$DB->insert_record('local_ustar_staff_places',(object)[
            'placecode'=>'tw_employee','positionid'=>'retail_seller','departmentid'=>'retail','managerplaceid'=>$managerplace]);
        $assignment=$DB->insert_record('local_ustar_assignments',(object)[
            'userid'=>$old->id,'staffplaceid'=>$managerplace,'assignmenttype'=>'primary']);
        $DB->insert_record('local_ustar_assignments',(object)[
            'userid'=>$employee->id,'staffplaceid'=>$employeeplace,'assignmenttype'=>'primary']);
        $this->setUser($old); $id=service::create($old->id,$employee->id,$this->input());
        $this->setUser($employee); service::report($id,$employee->id,1,[],'Ready',true);
        $DB->set_field('local_ustar_assignments','userid',$new->id,['id'=>$assignment]);
        $task=$DB->get_record('local_ustar_learning_tasks',['id'=>$id]);
        $this->assertFalse(service::can_view_record($task,$old->id));
        $this->assertTrue(service::can_review_record($task,$new->id));
        $this->setUser($new); learning_tasks::transition($id,$new->id,'approve',2);
    }
    public function test_series_generation_is_idempotent(): void {
        global $DB; $user=$this->employee();
        $id=$this->task($user,['repeat'=>true,'enddate'=>gmdate('Y-m-d',time()+3*DAYSECS)]);
        $sid=(int)service::meta($id)->seriesid;
        $first=worker::run(); $this->assertSame(0,$first['errors']); $this->assertSame(3,$first['generated']);
        $this->assertSame(4,$DB->count_records('local_ustar_task_meta',['seriesid'=>$sid]));
        $this->assertSame(0,worker::run()['generated']);
        $this->assertSame(4,$DB->count_records('local_ustar_task_meta',['seriesid'=>$sid]));
    }
    public function test_escalation_outbox_is_idempotent_and_review_is_separate(): void {
        global $DB; $user=$this->employee();
        $hrd=$this->employee(); $this->grant($hrd->id,['local/ustar:hr','local/ustar:taskescalation']);
        $p=policy::validate(['timezone'=>'UTC','mode'=>'calendar','levels'=>[['recipient'=>'hrd','minutes'=>1]]]);
        $id=$this->task($user,['date'=>gmdate('Y-m-d',time()-DAYSECS),'policy'=>$p]);
        $first=worker::check($id); $this->assertGreaterThan(0,$first['notified']);
        $this->assertSame(0,worker::check($id)['notified']);
        $execution=$DB->count_records('local_ustar_task_escalations',['taskid'=>$id,'lane'=>'execution']);
        $this->setUser($user); service::report($id,$user->id,1,[],'Submitted late',true);
        $DB->set_field('local_ustar_task_meta','reviewdueat',time()-120,['taskid'=>$id]);
        $this->assertGreaterThan(0,worker::check($id)['notified']);
        $this->assertSame($execution,$DB->count_records('local_ustar_task_escalations',['taskid'=>$id,'lane'=>'execution']));
        $this->assertGreaterThan(0,$DB->count_records('local_ustar_task_escalations',['taskid'=>$id,'lane'=>'review']));
    }
    public function test_draft_text_and_photos_are_not_visible_to_reviewer(): void {
        $user = $this->employee(); $id = $this->task($user); $this->setUser($user);
        service::report($id,$user->id,1,[],'Private draft',false);
        $this->assertCount(1,service::detail($id,$user->id)['reports']);
        $this->assertTrue(service::can_read_result($id,$user->id,2));
        $this->setAdminUser();
        $this->assertCount(0,service::detail($id,get_admin()->id)['reports']);
        $this->assertFalse(service::can_read_result($id,get_admin()->id,2));
        $this->setUser($user); service::report($id,$user->id,2,[],'Public result',true);
        $this->setAdminUser();
        $this->assertCount(1,service::detail($id,get_admin()->id)['reports']);
        $this->assertTrue(service::can_read_result($id,get_admin()->id,3));
        $this->assertFalse(service::can_read_result($id,get_admin()->id,2));
    }
    public function test_parent_cannot_submit_with_active_child(): void {
        $manager=$this->employee(); $employee=$this->employee();
        $this->grant($manager->id,['local/ustar:hr']);
        $parent=$this->task($manager); $this->setUser($manager);
        service::create($manager->id,$employee->id,$this->input(['parentid'=>$parent]));
        $this->expectException(\invalid_parameter_exception::class);
        service::report($parent,$manager->id,1,[],'Premature result',true);
    }
    public function test_pause_and_resume_do_not_generate_paused_dates(): void {
        global $DB; $user=$this->employee(); $id=$this->task($user,[
            'repeat'=>true,'enddate'=>gmdate('Y-m-d',time()+3*DAYSECS)]);
        $sid=(int)service::meta($id)->seriesid;
        service::set_series($sid,get_admin()->id,1,'paused');
        $this->assertSame(0,worker::run()['generated']);
        $DB->set_field('local_ustar_task_series','nextdate',gmdate('Y-m-d',time()-3*DAYSECS),['id'=>$sid]);
        service::set_series($sid,get_admin()->id,2,'active'); worker::run();
        $this->assertSame(4,$DB->count_records('local_ustar_task_meta',['seriesid'=>$sid]));
        $this->assertFalse($DB->record_exists('local_ustar_task_meta',['seriesid'=>$sid,'occurdate'=>gmdate('Y-m-d',time()-DAYSECS)]));
    }
    public function test_reminder_is_once_per_deadline(): void {
        global $DB; $user=$this->employee(); $id=$this->task($user);
        $DB->set_field('local_ustar_learning_tasks','dueat',time()+1800,['id'=>$id]);
        $this->assertSame(1,worker::check($id)['notified']);
        $this->assertSame(0,worker::check($id)['notified']);
        $this->assertSame(1,$DB->count_records('local_ustar_task_escalations',['taskid'=>$id,'lane'=>'reminder']));
    }
    public function test_native_views_escape_content_and_do_not_generate_occurrences(): void {
        global $DB;
        $user=$this->employee(); $id=$this->task($user,['title'=>'<script>fixture()</script>']);
        $state=['view'=>'overview','scope'=>'team','page'=>0,'filter'=>'all','q'=>'',
            'month'=>gmdate('Y-m'),'taskid'=>$id,'form'=>'','lookup'=>'','assigneeid'=>0,'templateid'=>0,'parentid'=>0];
        $before=$DB->count_records('local_ustar_learning_tasks');
        foreach(['overview','calendar','checklists','control','analytics','rules'] as $view){
            $state['view']=$view; $html=\local_ustar\task_workspace\page::render(get_admin()->id,$state);
            $this->assertStringContainsString('u-workspace',$html);
            $this->assertStringNotContainsString('<script>fixture()',$html);
        }
        $this->assertSame($before,$DB->count_records('local_ustar_learning_tasks'));
    }

    public function test_saved_photo_is_copied_to_submitted_version_and_draft_is_hidden(): void {
        $user=$this->employee(); $id=$this->task($user,['requirephoto'=>true]); $this->setUser($user);
        service::report($id,$user->id,1,[],'Photo draft',false);
        $fs=get_file_storage(); $ctx=\context_system::instance()->id;
        $fs->create_file_from_string(['contextid'=>$ctx,'component'=>'local_ustar','filearea'=>task_files::RESULT,
            'itemid'=>$id,'filepath'=>'/v2/','filename'=>'fixture.png'],
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aO9kAAAAASUVORK5CYII='));
        service::report($id,$user->id,2,[],'Photo result',true);
        $this->assertNotFalse($fs->get_file($ctx,'local_ustar',task_files::RESULT,$id,'/v3/','fixture.png'));
        $this->setAdminUser(); $files=task_files::list_for($id,get_admin()->id);
        $this->assertCount(1,$files); $this->assertSame(3,$files[0]['version']); $this->assertTrue($files[0]['image']);
    }
    public function test_image_extension_does_not_accept_svg_as_photo(): void {
        $file=make_request_directory().'/fake.png'; file_put_contents($file,'<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $this->expectException(\invalid_parameter_exception::class);
        service::validate_photos([['tmp'=>$file,'filename'=>'fake.png','size'=>filesize($file)]]);
    }

    public function test_returned_report_keeps_latest_saved_photos(): void {
        $user=$this->employee(); $id=$this->task($user,['requirephoto'=>true]); $this->setUser($user);
        service::report($id,$user->id,1,[],'Draft',false);
        $fs=get_file_storage(); $ctx=\context_system::instance()->id;
        $fs->create_file_from_string(['contextid'=>$ctx,'component'=>'local_ustar','filearea'=>task_files::RESULT,
            'itemid'=>$id,'filepath'=>'/v2/','filename'=>'fixture.png'],base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aO9kAAAAASUVORK5CYII='));
        service::report($id,$user->id,2,[],'First result',true);
        // Final-only photo represents an upload added at submission, after the draft.
        $fs->create_file_from_string(['contextid'=>$ctx,'component'=>'local_ustar','filearea'=>task_files::RESULT,
            'itemid'=>$id,'filepath'=>'/v3/','filename'=>'final.png'],base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aO9kAAAAASUVORK5CYII='));
        $this->setAdminUser(); learning_tasks::transition($id,get_admin()->id,'return',3,'Clarify result');
        $this->setUser($user); service::report($id,$user->id,4,[],'Revised result',true);
        $this->assertNotFalse($fs->get_file($ctx,'local_ustar',task_files::RESULT,$id,'/v5/','final.png'));
    }
    public function test_rejected_template_form_preserves_escaped_input(): void {
        $state=['view'=>'checklists','scope'=>'team','page'=>0,'filter'=>'all','q'=>'','month'=>gmdate('Y-m'),
            'taskid'=>0,'form'=>'template','lookup'=>'','assigneeid'=>0,'templateid'=>0,'parentid'=>0,
            'input'=>['title'=>'Retry "title"','fieldkey'=>['retained'],'fieldlabel'=>['<b>Retained text</b>'],
                'fieldtype'=>['number'],'fieldrequired'=>[1],'kpiweight'=>'25']];
        $html=\local_ustar\task_workspace\page::render(get_admin()->id,$state);
        $this->assertStringContainsString('Retry &quot;title&quot;',$html);
        $this->assertStringContainsString('&lt;b&gt;Retained text&lt;/b&gt;',$html);
        $this->assertStringContainsString('value="retained"',$html);
        $this->assertStringContainsString('selected="selected" value="number"',$html);
        $this->assertStringNotContainsString('name="kpiweight"', $html);
    }

}
