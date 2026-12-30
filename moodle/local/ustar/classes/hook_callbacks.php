<?php

namespace local_ustar;

defined('MOODLE_INTERNAL') || die();

use core\hook\output\before_footer_html_generation;

/**
 * Moodle 5 output hook callbacks.
 *
 * @package local_ustar
 */
final class hook_callbacks {
    public static function before_standard_head_html_generation(
        \core\hook\output\before_standard_head_html_generation $hook
    ): void {
        global $CFG, $PAGE, $SCRIPT;
        $hook->add_html(mobile_app::head_html());
        // Keep the native player DOM, API window and iframe lifecycle intact.
        if (in_array($SCRIPT ?? '', ['/mod/scorm/player.php', '/mod/scorm/view.php'], true)
                && !in_array($PAGE->pagelayout, ['incourse', 'course', 'ustar'], true)) {
            $brand = s($CFG->wwwroot . '/theme/ustar/pix/brand/');
            $hook->add_html('<link rel="stylesheet" href="'.$brand.'harmony-current.css?v=162">'
                .'<script src="'.$brand.'scorm-harmony.js?v=1"></script>');
        }
    }

    public static function before_footer_html_generation(
        before_footer_html_generation $hook
    ): void {
        $hook->add_html(route_continue::footer_button());
    }
}

