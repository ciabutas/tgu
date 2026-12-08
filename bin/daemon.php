<?php declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo "Not found\n";
    exit;
}

use danog\MadelineProto\Logger;
use danog\MadelineProto\Settings;
use TgApp\Bot\Bot;
use TgApp\Config;

ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('UTC');
set_time_limit(0);
ini_set('memory_limit', '1G');
umask(0077);

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $config = Config::instance();
    $config->requireTelegram();
    ini_set('error_log', $config->logDir . '/daemon.log');
    chdir($config->appPath());

    $sessionDir = dirname($config->sessionPath);
    if (!is_dir($sessionDir) && !@mkdir($sessionDir, 0700, true) && !is_dir($sessionDir)) {
        throw new RuntimeException("Cannot create session directory: {$sessionDir}");
    }
    @chmod($sessionDir, 0700);

    if ($config->adminIds === []) {
        fwrite(STDERR, "WARNING: ADMIN_IDS is empty; the bot will reject all users.\n");
    }

    $settings = new Settings();
    $settings->getAppInfo()
        ->setApiId($config->apiId)
        ->setApiHash($config->apiHash);

    $files = $settings->getFiles();
    $files->setUploadParallelChunks($config->uploadParallelChunks);
    $files->setDownloadParallelChunks($config->downloadParallelChunks);
    $files->setAllowAutomaticUpload(false);
    $files->setResumeInterruptedCalls(true);

    $logFile = $config->logDir . '/MadelineProto.log';
    $settings->getLogger()
        ->setType(Logger::FILE_LOGGER)
        ->setExtra($logFile)
        ->setLevel($config->debug ? Logger::VERBOSE : Logger::NOTICE)
        ->setMaxSize(50 * 1024 * 1024);

    $line = '[' . date('c') . "] daemon starting (pid " . getmypid() . ")\n";
    @file_put_contents($config->logDir . '/daemon.log', $line, FILE_APPEND | LOCK_EX);
    @chmod($config->logDir . '/daemon.log', 0600);

    Bot::startAndLoopBot($config->sessionPath, $config->botToken, $settings);
} catch (\Throwable $e) {
    $runtime = rtrim((string) (getenv('TGAPP_RUNTIME') ?: \TgApp\Config::homeDir() . '/.tgapp'), '/');
    $logDir = rtrim((string) (getenv('LOG_DIR') ?: $runtime . '/logs'), '/');
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0700, true);
    }
    $message = '[' . date('c') . '] daemon fatal: ' . $e::class . ': ' . $e->getMessage() . "\n";
    @file_put_contents($logDir . '/daemon.log', $message, FILE_APPEND | LOCK_EX);
    fwrite(STDERR, $message);
    exit(1);
}
