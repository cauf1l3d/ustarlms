<?php
// Standalone PHP 8.3 regression test. No Moodle bootstrap or external I/O.
namespace core\session {
    class manager {
        public static function is_loggedinas(): bool { return false; }
    }
}
namespace local_ustar {
    class accounts {
        public static function participates($id) { return $id === 42; }
    }
    class capabilities {
        const LEARNING_USE = 'use';
        public static function has($id, $key) { return true; }
    }
    class view_as {
        public static bool $active = false;
        public static function active() { return self::$active; }
    }
    class content { const SOURCE_FILE = 'file'; }
}
namespace {
    use local_ustar\{employee_roles, material_access, view_as};
    define('MOODLE_INTERNAL', true);
    class context_system {
        public static function instance() { return new self; }
    }
    function has_capability($name, $context, $userid, $admin = true) {
        global $ops;
        return in_array(substr($name, strlen('local/ustar:')), $ops, true);
    }
    function get_user_roles($context, $id, $parents) {
        global $ops;
        return array_map(fn($op) => (object)['shortname' => 'ustar_op_' . $op], $ops);
    }
    $DB = new class {
        function record_exists_sql($sql, $args) { return $args === [8, 'file']; }
    };
    function check($result) {
        global $count;
        if (!$result) { throw new Exception('Failed check ' . ($count+1)); }
        $count++;
    }
    $count = 0;
    $USER = (object)['id' => 42];
    foreach (['employee_roles', 'material_access'] as $class) {
        require __DIR__ . '/../../moodle/local/ustar/classes/' . $class . '.php';
    }
    foreach ([[], ['viewmaterialfiles'], ['editmaterialfiles'], ['managematerialfiles']] as $n => $ops) {
        check(material_access::level(42) === $n);
        check(material_access::level(43) === 0);
        check(employee_roles::shortcuts(42) === ($n ? ['/local/ustar/materials.php' => 'Материалы'] : []));
        check(material_access::can_download(8, 42) === ($n > 0));
        check(!material_access::can_download(9, 42));
        foreach (['createfolder','create_file_material','finalize_file_material','create_draft_file_version'] as $op) {
            check(material_access::allows(42, $op) === ($n >= 2));
        }
        foreach (['publish','publish_file_version','save','discard_draft_file_version','delete','archive',
                'unpublish','move','restore_archived'] as $op) {
            check(material_access::allows(42, $op) === ($n === 3));
        }
        check(!material_access::allows(42, 'migrate_moodle_resource'));
        check(!material_access::allows(42, 'unknown'));
        foreach (['editmaterials','librarygrant','manageroutes','authorcourses'] as $op) {
            check(!employee_roles::delegated(42, $op));
        }
    }
    $ops = ['managematerialfiles', 'viewmaterialfiles'];
    check(count(employee_roles::shortcuts(42)) === 1 && material_access::level(42) === 3);
    view_as::$active = true;
    check(!material_access::level(42));
    view_as::$active = false;
    $ops = ['viewmaterialfiles'];
    check(material_access::level(42) === 1);
    $ops = [];
    check(!material_access::can_download(8, 42) && !employee_roles::shortcuts(42));
    echo "$count checks passed\n";
}
