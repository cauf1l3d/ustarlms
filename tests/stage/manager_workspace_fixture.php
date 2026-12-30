<?php
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/user/lib.php');
use local_ustar\briefing\service as briefing;
\core\session\manager::set_user(get_admin());
if (getenv('USTAR_DISPOSABLE_FIXTURE') !== 'manager-workspace' || $CFG->dbname !== 'ustar_workplace') {
    throw new RuntimeException('fixture guard');
}
$context = context_system::instance();
$staffrole = create_role('Fixture staff', 'manager_workspace_fixture', 'Temporary fixture');
assign_capability('local/ustar:use', CAP_ALLOW, $staffrole, $context->id);
$managerrole = \local_ustar\position_access::ensure_roles()['ustar_manager'];
$users = [];
foreach (['manager_ready', 'manager_promoted', 'retail_worker', 'opt_worker'] as $name) {
    $id = (int)user_create_user((object)['username'=>$name, 'firstname'=>'Test', 'lastname'=>$name,
        'email'=>$name.'@example.invalid', 'confirmed'=>1, 'auth'=>'manual',
        'mnethostid'=>$CFG->mnet_localhost_id, 'password'=>'Fixture-Only-Password1!'], true, false);
    unset_user_preference('auth_forcepasswordchange', $id);
    role_assign($staffrole, $id, $context->id);
    $users[$name] = $id;
}
foreach ([['retail', 'retail_head', 'retail_seller', 'manager_ready', 'retail_worker'],
          ['opt', 'opt_head', 'opt_manager', 'manager_promoted', 'opt_worker']] as [$dept, $head, $staff, $boss, $member]) {
    $parent = $DB->insert_record('local_ustar_staff_places', (object)['placecode'=>$head,'departmentid'=>$dept,'positionid'=>$head]);
    $child = $DB->insert_record('local_ustar_staff_places', (object)['placecode'=>$staff,'departmentid'=>$dept,
        'positionid'=>$staff,'managerplaceid'=>$parent]);
    foreach ([$boss=>$parent,$member=>$child] as $user => $seat) {
        $DB->insert_record('local_ustar_assignments', (object)['userid'=>$users[$user],'staffplaceid'=>$seat,'assignmenttype'=>'primary']);
    }
    briefing::save_template((int)$USER->id, $dept, 0, 'Fixture report ' . $dept, 10, true,
        ['summary'=>['type'=>'long','label'=>'Итоги','required'=>true]]);
}
role_assign($managerrole, $users['manager_ready'], $context->id);
set_config('theme', 'ustar');
