<?php
namespace local_ustar\task_workspace;

defined('MOODLE_INTERNAL') || die();

/** Fixed, user-facing task validation text; not arbitrary exception diagnostics. */
final class input_error extends \invalid_parameter_exception {
    public function user_message(): string {
        return (string)$this->debuginfo;
    }
}
