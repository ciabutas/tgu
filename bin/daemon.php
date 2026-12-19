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

$runtime = rtrim((string) (getenv('TGAPP_RUNTIME') ?: Config::homeDir() . '/.tgapp'), '/');
$logDir = rtrim((string) (getenv('LOG_DIR') ?: $runtime . '/logs'), '/');

try {
    $config = Config::instance();
    $config->requireTelegram();
    ini_set('error_log', $config->logDir . '/daemon.log');
    // PrimeModule copies its Python helpers into the current directory while
    // building an auth key. The app directory is read-only in Docker, so use
    // the writable log directory instead.
    chdir($config->logDir);

    $sessionDir = dirname($config->sessionPath);
    if (!is_dir($sessionDir) && !@mkdir($sessionDir, 0700, true) && !is_dir($sessionDir)) {
        throw new RuntimeException("Cannot create session directory: {$sessionDir}");
    }
    @chmod($sessionDir, 0700);

    if ($config->adminIds === []) {
        fwrite(STDERR, "WARNING: ADMIN_IDS is empty; the bot will reject all users.\n");
    }

    // MadelineProto builds a default logger in some cleanup paths and writes it to
    // Magic::$script_cwd. That path is the read-only app directory in Docker, so
    // point the fallback at the writable log directory instead.
    \danog\MadelineProto\Magic::start(light: true);
    \danog\MadelineProto\Magic::$script_cwd = $config->logDir;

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

    // Returns when the update loop is stopped. That happens on a restart request from
    // the web UI, and on SIGTERM/SIGINT (systemd stop, Ctrl-C), which Bot handles in
    // onStart so MadelineProto can save the session before the process ends.
    // The supervisor (systemd or Docker) starts a fresh process.
    Bot::startAndLoopBot($config->sessionPath, $config->botToken, $settings);

    $line = '[' . date('c') . "] daemon loop stopped (pid " . getmypid() . ")\n";
    @file_put_contents($config->logDir . '/daemon.log', $line, FILE_APPEND | LOCK_EX);
} catch (\Throwable $e) {
    // SIGTERM/SIGINT can surface wrapped in a Revolt UncaughtThrowable (or an
    // Amp UnhandledFutureError) when it arrives before or during the update
    // loop. Unwrap those layers and treat a signal as a clean stop, not a crash.
    $inner = $e;
    while (true) {
        if ($inner instanceof \Revolt\EventLoop\UncaughtThrowable && $inner->getPrevious() !== null) {
            $inner = $inner->getPrevious();
            continue;
        }
        if ($inner instanceof \Amp\Future\UnhandledFutureError && $inner->getPrevious() !== null) {
            $inner = $inner->getPrevious();
            continue;
        }
        break;
    }
    if ($inner instanceof \Amp\SignalException) {
        $line = '[' . date('c') . '] daemon stopped (' . $inner->getMessage() . ")\n";
        @file_put_contents($logDir . '/daemon.log', $line, FILE_APPEND | LOCK_EX);
        fwrite(STDERR, $line);
        exit(0);
    }
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0700, true);
    }
    $message = '[' . date('c') . '] daemon fatal: ' . $e::class . ': ' . $e->getMessage()
        . "\n" . $e->getTraceAsString() . "\n";
    @file_put_contents($logDir . '/daemon.log', $message, FILE_APPEND | LOCK_EX);
    fwrite(STDERR, $message);
    exit(1);
}
