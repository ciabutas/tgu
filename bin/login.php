<?php declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo "Not found\n";
    exit;
}

/**
 * Optional first-login / credential check.
 * Stop the tgapp daemon first if it is running (only one process may use the session file).
 */

use danog\MadelineProto\API;
use danog\MadelineProto\Logger;
use danog\MadelineProto\Settings;
use TgApp\Config;

ini_set('display_errors', '1');
error_reporting(E_ALL);
date_default_timezone_set('UTC');
set_time_limit(120);

require dirname(__DIR__) . '/vendor/autoload.php';

$config = Config::instance();
$config->requireTelegram();

$settings = new Settings();
$settings->getAppInfo()
    ->setApiId($config->apiId)
    ->setApiHash($config->apiHash);
$settings->getLogger()
    ->setLevel($config->debug ? Logger::VERBOSE : Logger::NOTICE)
    ->setExtra($config->logDir . '/MadelineProto.log');
$settings->getFiles()
    ->setUploadParallelChunks($config->uploadParallelChunks)
    ->setDownloadParallelChunks($config->downloadParallelChunks);

$sessionDir = dirname($config->sessionPath);
if (!is_dir($sessionDir) && !@mkdir($sessionDir, 0700, true) && !is_dir($sessionDir)) {
    fwrite(STDERR, "Cannot create {$sessionDir}\n");
    exit(1);
}

try {
    $api = new API($config->sessionPath, $settings);
    $api->botLogin($config->botToken);
    $self = $api->getSelf();
    echo "Logged in as bot:\n";
    print_r($self);
    echo "\nSession: {$config->sessionPath}\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'Login failed: ' . $e->getMessage() . "\n");
    exit(1);
}
