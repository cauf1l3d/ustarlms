<?php
namespace local_ustar;

defined('MOODLE_INTERNAL') || die();

#[\PHPUnit\Framework\Attributes\CoversClass(employee_roles::class)]
final class employee_roles_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        $this->setAdminUser();
    }

    private function apply(int $id, string $key, string $action): void {
        $item = employee_roles::inspect($id)['items'][$key];
        $this->assertSame('', $item['reason']);
        employee_roles::change($id, $key, $action, $item['revision']);
        accesslib_clear_all_caches(true);
    }

    public function test_combined_roles_and_independent_revocation(): void {
        $id = (int)$this->getDataGenerator()->create_user()->id;
        $this->apply($id, 'ustar_manager', 'grant');
        $this->assertFalse(access_context::for_user($id)['teamread']);
        $this->assertNotEmpty(employee_roles::inspect($id)['items']['ustar_feed_department']['reason']);
        $this->apply($id, 'ustar_hr', 'grant');
        $this->assertTrue(hr_access::can_grade($id));
        $this->assertFalse(hr_access::can_manage_structure($id));
        $this->apply($id, 'ustar_hrd', 'grant');
        $this->assertTrue(hr_access::can_manage_structure($id));
        $this->assertTrue(hr_access::can_view_hrd_escalations($id));
        $this->apply($id, 'ustar_hrd', 'revoke');
        $this->assertFalse(hr_access::can_manage_structure($id));
        $this->assertTrue(hr_access::can_grade($id));
        $this->apply($id, 'ustar_hr', 'revoke');
        $this->assertFalse(team_access::company($id));
        $this->apply($id, 'ustar_executive', 'grant');
        $this->assertTrue(briefing\service::overview_allowed($id));
        $this->assertFalse(hr_access::can_manage_structure($id));
    }

    public function test_manager_scope_follows_acting_assignment_and_expiry(): void {
        global $DB;
        $head = (int)$this->getDataGenerator()->create_user()->id;
        $staff = (int)$this->getDataGenerator()->create_user()->id;
        $other = (int)$this->getDataGenerator()->create_user()->id;
        $places = [];
        foreach ([[$head, 'retail', 'retail_head', null], [$staff, 'retail', 'retail_seller', $head],
                [$other, 'opt', 'opt_manager', null]] as [$id, $department, $position, $parent]) {
            $places[$id] = $DB->insert_record('local_ustar_staff_places', (object)[
                'placecode' => 'roles_' . $id, 'departmentid' => $department, 'positionid' => $position,
                'managerplaceid' => $places[$parent] ?? null,
            ]);
            $DB->insert_record('local_ustar_assignments', (object)[
                'staffplaceid' => $places[$id], 'userid' => $id, 'assignmenttype' => 'primary',
            ]);
        }
        $this->apply($head, 'ustar_manager', 'grant');
        $scope = access_context::scope($head);
        $this->assertContains($staff, $scope['userids']);
        $this->assertNotContains($other, $scope['userids']);
        $this->assertArrayHasKey('retail', briefing\service::manager_departments($head));
        $this->apply($head, 'ustar_feed_department', 'grant');
        $acting = $DB->insert_record('local_ustar_assignments', (object)[
            'staffplaceid' => $places[$head], 'userid' => $other, 'assignmenttype' => 'acting',
        ]);
        $this->assertFalse(access_context::scope($head)['allowed']);
        $this->assertFalse(access_context::scope($other)['allowed']);
        $this->apply($other, 'ustar_manager', 'grant');
        $this->assertContains($staff, access_context::scope($other)['userids']);
        $DB->set_field('local_ustar_assignments', 'effectiveto', time() - 10, ['id' => $acting]);
        $this->assertFalse(access_context::scope($other)['allowed']);
        $this->assertTrue(access_context::scope($head)['allowed']);
    }

    public function test_preserves_automation_and_allows_suspended_revoke(): void {
        global $DB;
        $id = (int)$this->getDataGenerator()->create_user()->id;
        $key = 'ustar_feed_moderator';
        $this->apply($id, $key, 'grant');
        $this->assertFalse(feed_access::can_publish($id));
        $this->assertTrue(feed_access::can_moderate($id));
        $role = employee_roles::inspect($id)['items'][$key]['role'];
        role_assign($role->id, $id, \context_system::instance()->id, 'local_ustar', 42);
        $DB->set_field('user', 'suspended', 1, ['id' => $id]);
        $this->apply($id, $key, 'revoke');
        $item = employee_roles::inspect($id)['items'][$key];
        $this->assertFalse($item['manual']);
        $this->assertTrue($item['external']);
        $this->assertNotEmpty($item['reason']);
        $this->assertNotEmpty(employee_roles::inspect($id)['items']['ustar_manager']['reason']);
    }

    public function test_cannot_replay_or_grant_modified_role(): void {
        $id = (int)$this->getDataGenerator()->create_user()->id;
        $key = 'ustar_feed_moderator';
        $items = employee_roles::inspect($id)['items'];
        $this->assertArrayNotHasKey('ustar_superadmin', $items);
        $this->apply($id, $key, 'grant');
        try {
            employee_roles::change($id, $key, 'grant', $items[$key]['revision']);
            $this->fail('Stale action accepted');
        } catch (\invalid_parameter_exception $e) {
            $this->assertTrue(employee_roles::inspect($id)['items'][$key]['manual']);
        }
        $this->apply($id, $key, 'revoke');
        assign_capability('local/ustar:executive', CAP_ALLOW, $items[$key]['role']->id, \context_system::instance()->id);
        $this->assertNotEmpty(employee_roles::inspect($id)['items'][$key]['reason']);
        $this->expectException(\invalid_parameter_exception::class);
        employee_roles::change($id, $key, 'grant', $items[$key]['revision']);
    }

    public function test_read_only_and_non_admin(): void {
        global $SESSION;
        $id = (int)$this->getDataGenerator()->create_user()->id;
        $key = 'ustar_manager';
        $item = employee_roles::inspect($id)['items'][$key];
        $SESSION->ustar_view_position = 'retail_head';
        try {
            employee_roles::change($id, $key, 'grant', $item['revision']);
            $this->fail('View-as write accepted');
        } catch (\moodle_exception $e) {
            $this->assertFalse(employee_roles::inspect($id)['items'][$key]['manual']);
        } finally {
            view_as::clear();
        }
        $this->setUser($id);
        $this->expectException(\required_capability_exception::class);
        employee_roles::inspect($id);
    }

    public function test_operations_are_independent_and_revocable(): void {
        $id = (int)$this->getDataGenerator()->create_user()->id;
        $context = \context_system::instance();
        foreach (employee_roles::PERMISSIONS as $operation => [$label, $scope, $page]) {
            $key = 'ustar_op_' . $operation;
            $item = employee_roles::inspect($id)['items'][$key];
            $this->assertSame(['local/ustar:' . $operation => CAP_ALLOW], $item['caps']);
            $this->assertFalse($item['manual']);
            if ($operation === 'librarygrant') {
                $this->assertNotEmpty($item['reason']);
                continue;
            }
            $this->apply($id, $key, 'grant');
            $this->setUser($id);
            $this->assertTrue(employee_roles::delegated($id, $operation));
            $this->assertFalse(hr_access::can_manage_structure($id));
            $this->assertFalse(team_access::company($id));
            $this->assertFalse(has_capability('local/ustar:admin', $context, $id));
            $this->assertSame($operation === 'authorcourses', course_studio::can_author($id));
            $this->assertSame($operation === 'editmaterials', material_studio::can_manage($id));
            $this->assertSame($operation === 'managerewardshop', reward_shop::can_manage($id));
            if ($page) {
                $this->assertArrayHasKey('/local/ustar/' . $page . '.php', employee_roles::shortcuts($id));
            }
            $this->setAdminUser();
            $this->apply($id, $key, 'revoke');
            $this->assertFalse(has_capability('local/ustar:' . $operation, $context, $id, false));
        }
    }

    public function test_edited_role_and_duplicate_permissions_are_blocked(): void {
        $id = (int)$this->getDataGenerator()->create_user()->id;
        $this->apply($id, 'ustar_hr', 'grant');
        $items = employee_roles::inspect($id)['items'];
        $this->assertNotEmpty($items['ustar_op_gradeassessments']['reason']);
        $role = $items['ustar_op_authorcourses']['role'];
        assign_capability('local/ustar:hrmanage', CAP_ALLOW, $role->id, \context_system::instance()->id);
        $this->assertNotEmpty(employee_roles::inspect($id)['items']['ustar_op_authorcourses']['reason']);
    }

    public function test_delegated_material_draft_cannot_publish(): void {
        $id = (int)$this->getDataGenerator()->create_user()->id;
        $this->apply($id, 'ustar_op_editmaterials', 'grant');
        $this->setUser($id);
        $draft = material_studio::save(0, ['kind' => 'scorm', 'title' => 'Draft',
            'scormpages' => [['title' => 'Start', 'body' => '<p>Content</p>']]], $id);
        $this->assertGreaterThan(0, $draft['id']);
        $this->expectException(\required_capability_exception::class);
        content_admin::publish($draft['id'], $id);
    }

    public function test_curator_revision_and_membership(): void {
        $member = (int)$this->getDataGenerator()->create_user()->id;
        $other = (int)$this->getDataGenerator()->create_user()->id;
        $id = task_workspace\projects::save((int)get_admin()->id, 0, 0, [
            'title' => 'Project', 'status' => 'active', 'description' => '', 'startdate' => '', 'enddate' => '',
        ], [$member, $other], []);
        employee_roles::set_curator($member, $id, 1, 'grant');
        $this->assertSame('member', employee_roles::owned_projects($other)[$id]->role);
        try {
            employee_roles::set_curator($member, $id, 1, 'revoke');
            $this->fail('Stale curator change accepted');
        } catch (\required_capability_exception $e) {
            $this->assertSame('moderator', employee_roles::owned_projects($member)[$id]->role);
        }
        employee_roles::set_curator($member, $id, 2, 'revoke');
        $this->assertSame('member', employee_roles::owned_projects($member)[$id]->role);
    }
}
