<?php
namespace local_ustar;

defined('MOODLE_INTERNAL') || die();

/** Feed validation message suitable for an employee-facing form. */
final class feed_input_error extends \invalid_parameter_exception {
    public function __construct(public readonly string $notice) {
        parent::__construct($notice);
    }
}
