<?php declare(strict_types=1);

use TgApp\Config;
use TgApp\Database;
use TgApp\Web\App;

ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('UTC');

require __DIR__ . '/vendor/autoload.php';

try {
    $config = Config::instance();
    ini_set('error_log', $config->logDir . '/web.log');
    $db = new Database($config->dbPath);
    (new App($config, $db))->run();
} catch (\Throwable $e) {
    @file_put_contents(
        '/home/c4-yt/.tgapp/logs/web.log',
        '[' . date('c') . '] bootstrap: ' . $e::class . ': ' . $e->getMessage() . "\n",
        FILE_APPEND | LOCK_EX
    );
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'bootstrap_failed']);
}
