<?php
namespace local_ustar\task;

defined('MOODLE_INTERNAL') || die();

/** Scheduled in the same DB transaction as termination. Never serialize credentials. */
final class revoke_departure extends \core\task\adhoc_task {
    public function execute(): void {
        global $CFG, $DB;
        $data = $this->get_custom_data();
        $id = (int)($data->target ?? 0);
        $actor = (int)($data->actor ?? 0);
        if ($id < 2 || $actor < 2 || $actor === $id || is_siteadmin($id)) {
            throw new \RuntimeException('departure_invalid_target');
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('device3:' . $id, 5);
        if (!$lock) {
            throw new \RuntimeException('departure_device_busy');
        }
        try {
            if (!$DB->record_exists('user', ['id' => $id, 'suspended' => 1, 'deleted' => 0])
                    || \local_ustar\employment::resolve($id)['status'] !== \local_ustar\employment::TERMINATED) {
                \local_ustar\people::log_action($actor, $id, 'departure_revoke_skipped', []);
                return;
            }
            $errors = [];
            try {
                \core\session\manager::destroy_user_sessions($id);
                if ($DB->record_exists('sessions', ['userid' => $id])) {
                    $errors[] = 'sessions_remaining';
                }
            } catch (\Throwable $e) {
                $errors[] = 'sessions_failed';
            }
            try {
                $dir = rtrim($CFG->dataroot, '/') . '/local_ustar_trust3';
                clearstatcache();
                if (is_link($dir) || !is_dir($dir) || !is_readable($dir)
                        || !is_writable($dir) || !is_executable($dir)) {
                    throw new \RuntimeException();
                }
                $file = $dir . '/' . $id . '.json';
                if (is_link($file) || (file_exists($file) && (!is_file($file) || !@unlink($file)))) {
                    throw new \RuntimeException();
                }
                clearstatcache(true, $file);
                if (is_link($file) || file_exists($file)) {
                    throw new \RuntimeException();
                }
            } catch (\Throwable $e) {
                $errors[] = 'device_failed';
            }
            \local_ustar\people::log_action($actor, $id, $errors ? 'departure_revoke_failed' : 'departure_revoked',
                ['errors' => $errors, 'channels' => ['moodle', 'h8']]);
            if ($errors) {
                throw new \RuntimeException(implode(',', $errors));
            }
        } finally {
            $lock->release();
        }
    }
}
