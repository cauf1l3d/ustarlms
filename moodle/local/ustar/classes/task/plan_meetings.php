<?php
namespace local_ustar\task;

defined('MOODLE_INTERNAL') || die();

final class plan_meetings extends \core\task\scheduled_task {
    public function get_name(): string {
        return get_string('taskplanmeetings', 'local_ustar');
    }

    public function execute(): void {
        \local_ustar\briefing\meetings::maintain(time());
    }
}
