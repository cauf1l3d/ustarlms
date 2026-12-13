<?php
namespace local_ustar;

use local_ustar\task_workspace\{discussion, task_people};
use Minishlink\WebPush\{Subscription, VAPID, WebPush as WebPushClient};

defined('MOODLE_INTERNAL') || die();

/** Per-device Web Push subscriptions and delivery for the existing Moodle chats. */
final class webpush {
    public const PREFIX = 'ustar_webpush_';
    private const CONFIG = 'webpush_settings';
    private const COOKIE = 'USTARPushDevice';
    private const MAXAGE = 300;

    private static function settings(): array {
        $settings = json_decode((string)get_config('local_ustar', self::CONFIG), true);
        return is_array($settings) ? $settings : [];
    }

    private static function runtime_path(): string {
        global $CFG;
        return $CFG->dirroot . '/local/ustar/webpush-runtime.phar';
    }

    private static function secure_site(): bool {
        global $CFG;
        return parse_url($CFG->wwwroot, PHP_URL_SCHEME) === 'https';
    }

    private static function runtime(): void {
        require_once 'phar://' . self::runtime_path() . '/vendor/autoload.php';
    }

    /** Setup runs only through the site operator's CLI. Enabling again keeps the existing key pair. */
    public static function enable(string $contact, int $pilot): void {
        if (!self::secure_site() || !is_readable(self::runtime_path())) {
            throw new \RuntimeException('Для Web Push нужны HTTPS-адрес Академии и библиотека из пакета.');
        }
        $settings = self::settings();
        $subject = (string)($settings['vapid']['subject'] ?? '');
        if ($contact === '' && str_starts_with($subject, 'mailto:')) {
            $contact = substr($subject, strlen('mailto:'));
        }
        if (!filter_var($contact, FILTER_VALIDATE_EMAIL)) {
            throw new \invalid_parameter_exception('Укажите действующий email для связи.');
        }
        self::runtime();
        $settings['vapid'] ??= VAPID::createVapidKeys();
        $settings['vapid']['subject'] = 'mailto:' . $contact;
        $settings['pilot'] = $pilot;
        $settings['enabled'] = true;
        set_config(self::CONFIG, json_encode($settings, JSON_THROW_ON_ERROR), 'local_ustar');
    }

    public static function disable(): void {
        global $DB;
        $settings = self::settings();
        $settings['enabled'] = false;
        set_config(self::CONFIG, json_encode($settings, JSON_THROW_ON_ERROR), 'local_ustar');
        foreach ($DB->get_records('task_adhoc', ['classname' => '\\local_ustar\\task\\send_webpush'], '', 'id') as $job) {
            \core\task\manager::delete_adhoc_task((int)$job->id);
        }
    }

    public static function status(): array {
        global $DB;
        $settings = self::settings();
        $filter = $DB->sql_like('name', ':prefix');
        return [
            'enabled' => !empty($settings['enabled']),
            'https' => self::secure_site(),
            'runtime' => is_readable(self::runtime_path()),
            'cron_enabled' => (bool)get_config('core', 'cron_enabled'),
            'pilot_userid' => (int)($settings['pilot'] ?? 0),
            'subscriptions' => $DB->count_records_select('user_preferences', $filter, self::prefix_param()),
        ];
    }

    public static function public_key(int $userid): string {
        $settings = self::settings();
        return self::allowed($settings, $userid) ? (string)$settings['vapid']['publicKey'] : '';
    }

    private static function allowed(array $settings, int $userid): bool {
        return !empty($settings['enabled']) && !empty($settings['vapid']['publicKey'])
            && self::secure_site() && (empty($settings['pilot']) || (int)$settings['pilot'] === $userid);
    }

    private static function prefix_param(): array {
        global $DB;
        return ['prefix' => $DB->sql_like_escape(self::PREFIX) . '%'];
    }

    /** The browser supplies an opaque URL. Only the supported HTTPS push providers are reachable. */
    public static function valid_endpoint(string $endpoint): bool {
        if (strlen($endpoint) > 1024 || preg_match('~[\x00-\x20\x7f\\\\]~', $endpoint)) {
            return false;
        }
        $url = parse_url($endpoint);
        $host = strtolower($url['host'] ?? '');
        return ($url['scheme'] ?? '') === 'https' && !empty($url['path'])
            && !isset($url['user']) && !isset($url['pass']) && !isset($url['fragment'])
            && ($url['port'] ?? 443) === 443
            && (preg_match('/\A(?:[a-z0-9-]+\.)+push\.apple\.com\z/', $host)
                || in_array($host, ['fcm.googleapis.com', 'updates.push.services.mozilla.com'], true));
    }

    private static function key_bytes(string $key): string {
        return preg_match('/\A[A-Za-z0-9_-]+\z/', $key) ? (base64_decode(strtr($key, '-_', '+/'), true) ?: '') : '';
    }

    private static function device(): string {
        $hash = $_COOKIE[self::COOKIE] ?? '';
        return is_string($hash) && preg_match('/\A[a-f0-9]{64}\z/', $hash) ? $hash : '';
    }

    public static function current(int $userid, string $endpoint = ''): bool {
        global $DB;
        $hash = self::device();
        return $hash !== '' && ($endpoint === '' || hash_equals($hash, hash('sha256', $endpoint)))
            && $DB->record_exists('user_preferences', [
            'userid' => $userid, 'name' => self::PREFIX . $hash,
        ]);
    }

    /** A browser subscription is owned by the account that enabled it most recently. */
    public static function subscribe(int $userid, array $data): void {
        global $DB;
        $endpoint = $data['endpoint'] ?? null;
        $p256dh = $data['keys']['p256dh'] ?? null;
        $auth = $data['keys']['auth'] ?? null;
        if (!is_string($endpoint) || !self::valid_endpoint($endpoint)
                || !is_string($p256dh) || strlen($p256dh) !== 87
                || !is_string($auth) || strlen($auth) !== 22
                || strlen(self::key_bytes($p256dh)) !== 65 || !str_starts_with(self::key_bytes($p256dh), "\x04")
                || strlen(self::key_bytes($auth)) !== 16) {
            throw new \invalid_parameter_exception('Подписка браузера недействительна или её служба доставки недоступна.');
        }
        $hash = hash('sha256', $endpoint);
        $name = self::PREFIX . $hash;
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock($name, 5);
        if (!$lock) {
            throw new \RuntimeException('Повторите включение уведомлений через несколько секунд.');
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                foreach ($DB->get_records('user_preferences', ['name' => $name], '', 'id,userid') as $row) {
                    if ((int)$row->userid !== $userid) {
                        unset_user_preference($name, (int)$row->userid);
                    }
                }
                set_user_preference($name, json_encode([
                    'endpoint' => $endpoint, 'keys' => ['p256dh' => $p256dh, 'auth' => $auth],
                ], JSON_THROW_ON_ERROR), $userid);
                $transaction->allow_commit();
            } catch (\Throwable $error) {
                $transaction->rollback($error);
            }
        } finally {
            $lock->release();
        }
        if (self::device() !== $hash) {
            self::unsubscribe($userid);
        }
        if (!CLI_SCRIPT) {
            setcookie(self::COOKIE, $hash, [
                'expires' => time() + YEARSECS, 'path' => mobile_app::base_path(),
                'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
            ]);
        }
    }

    public static function unsubscribe(int $userid): void {
        $hash = self::device();
        if ($hash !== '' && $userid > 0) {
            self::remove($userid, self::PREFIX . $hash);
        }
    }

    public static function logged_out(\core\event\user_loggedout $event): void {
        try {
            self::unsubscribe((int)$event->userid);
        } catch (\Throwable $error) {
            error_log('USTAR Web Push: не удалось отключить подписку при выходе.');
        }
    }

    private static function remove(int $userid, string $name, ?string $expected = null): void {
        global $DB;
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock($name, 5);
        if (!$lock) {
            throw new \RuntimeException('Подписка занята, повторите действие.');
        }
        try {
            $current = $DB->get_field('user_preferences', 'value', ['name' => $name, 'userid' => $userid]);
            if ($current !== false && ($expected === null || $current === $expected)) {
                unset_user_preference($name, $userid);
            }
        } finally {
            $lock->release();
        }
    }

    public static function device_count(int $userid): int {
        global $DB;
        return $DB->count_records_select('user_preferences', 'userid = :userid AND ' . $DB->sql_like('name', ':prefix'),
            ['userid' => $userid] + self::prefix_param());
    }

    public static function erase(?array $userids): void {
        global $DB;
        $where = $DB->sql_like('name', ':prefix');
        $params = self::prefix_param();
        if ($userids !== null) {
            if (!$userids) {
                return;
            }
            [$in, $users] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'pushuser');
            $where .= ' AND userid ' . $in;
            $params += $users;
        }
        foreach ($DB->get_records_select('user_preferences', $where, $params, '', 'id,userid,name') as $row) {
            unset_user_preference($row->name, (int)$row->userid);
        }
    }

    private static function task_recipients(int $taskid): array {
        global $DB;
        $task = $DB->get_record('local_ustar_learning_tasks', ['id' => $taskid], 'id,assigneeid,assignerid');
        if (!$task) {
            return [];
        }
        $participants = $DB->get_fieldset_select(task_people::TABLE, 'userid', 'taskid = :taskid', ['taskid' => $taskid]);
        return array_unique(array_map('intval', array_merge([$task->assigneeid, $task->assignerid], $participants)));
    }

    /** Enqueue inside the message transaction so that a worker only sees committed messages. */
    public static function enqueue(int $messageid, int $sender, int $conversationid, int $taskid): void {
        global $DB;
        $settings = self::settings();
        if (empty($settings['enabled']) || !self::secure_site()) {
            return;
        }
        $recipients = match (true) {
            (bool)$taskid => self::task_recipients($taskid),
            chat_channels::identify($conversationid) => chat_channels::member_ids($conversationid),
            default => $DB->get_fieldset_select('message_conversation_members', 'userid',
                'conversationid = :chat', ['chat' => $conversationid]),
        };
        $recipients = array_diff($recipients, [$sender]);
        if (!empty($settings['pilot'])) {
            $recipients = array_intersect($recipients, [(int)$settings['pilot']]);
        }
        if (!$recipients) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($recipients, SQL_PARAMS_NAMED, 'pushuser');
        $where = "userid $in AND " . $DB->sql_like('name', ':prefix');
        foreach ($DB->get_records_select('user_preferences', $where, $params + self::prefix_param(), '', 'id,userid') as $row) {
            $job = new \local_ustar\task\send_webpush();
            $job->set_custom_data(['messageid' => $messageid, 'subscriptionid' => (int)$row->id]);
            $job->set_attempts_available(3);
            \core\task\manager::queue_adhoc_task($job, true);
        }
    }

    private static function notification_text(string $text, int $limit): string {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if (\core_text::strlen($text) > $limit) {
            return \core_text::substr($text, 0, $limit - 1) . '…';
        }
        return $text;
    }

    /** Build the payload only after rechecking the current subscription and chat rights. */
    public static function pending(int $messageid, int $subscriptionid): ?array {
        global $DB;
        $settings = self::settings();
        if (empty($settings['enabled']) || !self::secure_site()) {
            return null;
        }
        $record = $DB->get_record('user_preferences', ['id' => $subscriptionid]);
        if (!$record || !str_starts_with($record->name, self::PREFIX)) {
            return null;
        }
        $userid = (int)$record->userid;
        if (!self::allowed($settings, $userid)) {
            return null;
        }
        $message = $DB->get_record_sql('SELECT m.id, m.useridfrom, m.timecreated, m.conversationid,
                   m.smallmessage, m.fullmessageformat, c.itemid, c.itemtype
              FROM {messages} m JOIN {message_conversations} c ON c.id = m.conversationid
             WHERE m.id = :messageid', ['messageid' => $messageid]);
        if (!$message || (int)$message->useridfrom === $userid || (int)$message->timecreated < time() - self::MAXAGE
                || !chat_files::can_read($userid, $messageid)) {
            return null;
        }
        $taskid = $message->itemtype === discussion::ITEMTYPE ? (int)$message->itemid : 0;
        if ($taskid && !in_array($userid, self::task_recipients($taskid), true)) {
            return null;
        }
        if (chat_preferences::muted($userid, (int)$message->conversationid, $taskid)) {
            return null;
        }
        $subscription = json_decode($record->value, true);
        if (!is_array($subscription) || !self::valid_endpoint((string)($subscription['endpoint'] ?? ''))) {
            return null;
        }
        $author = $DB->get_record('user', ['id' => $message->useridfrom],
            'id,deleted,' . implode(',', \core_user\fields::get_name_fields()));
        $sender = $author && !$author->deleted ? fullname($author) : 'Бывший участник';
        $text = $DB->record_exists(chat_feed_links::TABLE, ['messageid' => $messageid])
            ? chat_feed_links::PLACEHOLDER : (string)$message->smallmessage;
        if ((int)$message->fullmessageformat !== (int)FORMAT_PLAIN) {
            $text = html_to_text($text, 0, false);
        }
        return [
            'subscription' => $subscription, 'vapid' => $settings['vapid'], 'record' => $record,
            'payload' => ['messageid' => $messageid, 'conversationid' => $taskid ? 0 : (int)$message->conversationid,
                'taskid' => $taskid, 'sender' => self::notification_text($sender, 80), 'body' => self::notification_text($text, 240)],
        ];
    }

    public static function deliver(int $messageid, int $subscriptionid, array $httpoptions = []): void {
        $delivery = self::pending($messageid, $subscriptionid);
        if (!$delivery) {
            return;
        }
        try {
            self::runtime();
            $client = new \core\http_client(['allow_redirects' => false, 'connect_timeout' => 3, 'timeout' => 8] + $httpoptions);
            $sender = new WebPushClient(['VAPID' => $delivery['vapid']], ['TTL' => 120, 'urgency' => 'high'],
                8, $client->getConfig(), new \Psr\Log\NullLogger());
            $subscription = Subscription::create($delivery['subscription'] + ['contentEncoding' => 'aes128gcm']);
            // Apple decodes Topic as base64url. Exactly 32 hexadecimal characters need no padding.
            $topic = substr(hash('sha256', 'ustar-chat-' . $messageid), 0, 32);
            $payload = json_encode($delivery['payload'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $report = $sender->sendOneNotification($subscription, $payload, ['topic' => $topic]);
        } catch (\Throwable $error) {
            // Provider exceptions can contain the device URL or request credentials.
            throw new \RuntimeException('Web Push: не удалось подготовить или отправить уведомление.');
        }
        $status = $report->getResponse()?->getStatusCode() ?? 0;
        if ($report->isSuccess() && $status >= 200 && $status < 300) {
            mtrace('USTAR Web Push: уведомление принято службой доставки.');
            return;
        }
        if ($report->isSubscriptionExpired()) {
            $record = $delivery['record'];
            self::remove((int)$record->userid, $record->name, $record->value);
            mtrace('USTAR Web Push: устаревшая подписка удалена.');
            return;
        }
        throw new \RuntimeException('USTAR Web Push: служба доставки не приняла уведомление (HTTP ' . $status . ').');
    }
}
