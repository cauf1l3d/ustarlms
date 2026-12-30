<?php
namespace local_ustar\task;

defined('MOODLE_INTERNAL') || die();

/** Deliver one committed chat message to one active device subscription. */
final class send_webpush extends \core\task\adhoc_task {
    public function execute(): void {
        $data = $this->get_custom_data();
        \local_ustar\webpush::deliver((int)$data->messageid, (int)$data->subscriptionid);
    }
}
