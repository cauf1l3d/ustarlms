<?php
namespace local_ustar;

defined('MOODLE_INTERNAL') || die();

/** Observations only. No stage users, HTTP sessions or real notifications. */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class r74_matrix_test extends \advanced_testcase {
    public function test_collect_decisions(): void {
        global $DB, $USER;
        $this->assertTrue(defined('PHPUNIT_TEST') && PHPUNIT_TEST);
        $this->resetAfterTest(true);
        $dir = getenv('R74_OUTPUT');
        $this->assertNotEmpty($dir);
        $context = \context_system::instance();
        $observations = [];
        foreach (['guest', 'employee', 'manager', 'hr', 'admin'] as $actor) {
            if ($actor === 'guest') {
                $this->setGuestUser();
            } else if ($actor === 'admin') {
                $this->setAdminUser();
            } else {
                $user = $this->getDataGenerator()->create_user();
                if ($actor !== 'employee') {
                    $name = $actor === 'hr' ? 'ustar_hr' : 'r74_test_manager';
                    $rid = $DB->get_field('role', 'id', ['shortname' => $name]);
                    if (!$rid) {
                        $rid = create_role('QA ' . $name, $name, 'PHPUnit');
                    }
                    $caps = ['use', 'viewteam'];
                    if ($actor === 'hr') {
                        $caps = array_merge($caps, ['hr', 'hrmanage', 'gradeassessments', 'requeststaff']);
                    }
                    foreach ($caps as $cap) {
                        assign_capability('local/ustar:' . $cap, CAP_ALLOW, $rid, $context->id, true);
                    }
                    role_assign($rid, $user->id, $context->id);
                    accesslib_clear_all_caches(true);
                }
                $this->setUser($user);
            }
            $id = (int)$USER->id;
            $this->assertSame($actor === 'admin', is_siteadmin($id));
            $this->assertSame($actor === 'guest', isguestuser($id));
            foreach ([
                [hr_access::class, 'can_manage_structure'],
                [hr_access::class, 'can_grade'],
                [library_access::class, 'can_grant'],
                [chat_groups::class, 'can_create'],
                [feed_access::class, 'can_create'],
                [feed_access::class, 'can_edit'],
                [reward_shop::class, 'can_shop'],
                [reward_shop::class, 'can_manage'],
            ] as [$class, $method]) {
                $key = substr($class, strlen(__NAMESPACE__) + 1) . '::' . $method;
                $observations[$actor][$key] = is_callable([$class, $method]) ? $class::$method($id) : null;
            }
        }
        $this->assertNotFalse(file_put_contents($dir . '/observations.json',
            json_encode($observations, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX));
    }
}
