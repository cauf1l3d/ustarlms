<?php
define('CLI_SCRIPT', true);
require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_ustar\{employment, webpush};

[$options, $unknown] = cli_get_params(
    ['status' => false, 'enable' => false, 'disable' => false, 'probe' => false, 'contact' => '', 'pilot' => '', 'help' => false],
    ['h' => 'help'],
);
if ($options['help']) {
    echo "Настройка Web Push в USTAR.\n"
        . "  --enable [--contact=EMAIL] [--pilot=LOGIN]  Включить для сотрудников с доступом к Мессенджеру.\n"
        . "  При первом включении укажите email. Без --pilot действует общий режим.\n"
        . "  --status                                 Проверить настройку.\n"
        . "  --probe                                  Проверить HTTPS-доступ до Apple.\n"
        . "  --disable                                Приостановить доставку.\n";
    exit;
}
if ($unknown || count(array_filter([$options['status'], $options['enable'], $options['disable'], $options['probe']])) !== 1) {
    cli_error('Выберите один режим. Справка доступна с --help.');
}
if ($options['probe']) {
    try {
        $client = new \core\http_client(['connect_timeout' => 4, 'timeout' => 10, 'allow_redirects' => false, 'http_errors' => false]);
        $response = $client->head('https://web.push.apple.com/');
        echo json_encode(['apple_https' => 'reachable', 'http_status' => $response->getStatusCode()]) . PHP_EOL;
        exit;
    } catch (Throwable $error) {
        cli_error('Из Moodle не удалось подключиться по HTTPS к web.push.apple.com:443.');
    }
}

if ($options['enable']) {
    $pilot = 0;
    if ($options['pilot'] !== '') {
        $user = $DB->get_record('user', ['username' => $options['pilot'], 'mnethostid' => $CFG->mnet_localhost_id,
            'deleted' => 0, 'suspended' => 0], 'id');
        if (!$user || isguestuser($user->id) || !employment::is_active((int)$user->id)
                || !has_capability('local/ustar:use', context_system::instance(), $user->id)) {
            cli_error('Укажите логин активного сотрудника, которому доступны «Сообщения».');
        }
        $pilot = (int)$user->id;
    }
    webpush::enable((string)$options['contact'], $pilot);
}
if ($options['disable']) {
    webpush::disable();
}
echo json_encode(webpush::status(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
