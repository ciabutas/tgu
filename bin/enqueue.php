<?php declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo "Not found\n";
    exit;
}

/**
 * Queue a job from the command line.
 *
 * Examples:
 *   php bin/enqueue.php --source /home/tgapp/video.mp4 --target @mychannel --caption "Hello"
 *   php bin/enqueue.php --source https://youtu.be/XXXX --target @mychannel --wait
 *   php bin/enqueue.php --source https://vimeo.com/123456 --type ytdlp
 *   php bin/enqueue.php --source https://example.com/video.mp4 --type url
 */

use TgApp\Config;
use TgApp\Database;
use TgApp\Queue;
use TgApp\Util;

require dirname(__DIR__) . '/vendor/autoload.php';

$opts = getopt('', ['source:', 'target:', 'caption:', 'kind:', 'type:', 'name:', 'wait', 'timeout:', 'idempotency:']);
if (!is_array($opts) || !isset($opts['source'])) {
    fwrite(STDERR, "Usage: php bin/enqueue.php --source <path|url> [--target @channel] [--caption text] [--kind auto|video|audio|document|gif] [--type auto|url|ytdlp|local] [--wait]\n");
    exit(2);
}

$config = Config::instance();
$db = new Database($config->dbPath);
$queue = new Queue($db);

$source = trim((string) $opts['source']);
$target = trim((string) ($opts['target'] ?? '')) ?: $config->defaultTarget;
$caption = (string) ($opts['caption'] ?? '');
$kind = strtolower((string) ($opts['kind'] ?? 'auto'));
$type = strtolower((string) ($opts['type'] ?? 'auto'));
$name = trim((string) ($opts['name'] ?? ''));
$idempotency = trim((string) ($opts['idempotency'] ?? ''));

if ($target === '') {
    fwrite(STDERR, "No target. Use --target or set DEFAULT_TARGET in .env\n");
    exit(2);
}
if (!in_array($kind, ['auto', 'video', 'audio', 'document', 'gif'], true)) {
    fwrite(STDERR, "Invalid --kind\n");
    exit(2);
}
if (!in_array($type, ['auto', 'url', 'ytdlp', 'youtube', 'local'], true)) {
    fwrite(STDERR, "Invalid --type\n");
    exit(2);
}
$auto = $type === 'auto';
if ($type === 'youtube') {
    $type = 'ytdlp';
}

$fileSize = null;
$mime = null;
$fileName = $name !== '' ? Util::safeFilename($name) : null;

if ($type === 'auto') {
    $type = Util::isYoutubeUrl($source) ? 'ytdlp' : (preg_match('#^https?://#i', $source) ? 'url' : 'local');
}

if ($type === 'local') {
    $real = realpath($source);
    if ($real === false || !is_file($real)) {
        fwrite(STDERR, "Local file not found: {$source}\n");
        exit(2);
    }
    if (!$config->isAllowedLocalPath($real)) {
        fwrite(STDERR, "Local file is outside ALLOWED_LOCAL_ROOTS\n");
        exit(2);
    }
    $source = $real;
    $fileSize = (int) filesize($real);
    $mime = Util::mimeForName($real);
    $fileName ??= basename($real);
} else {
    if (!preg_match('#^https?://#i', $source)) {
        fwrite(STDERR, "Expected an http(s) URL\n");
        exit(2);
    }
    if ($type === 'ytdlp' && !$config->allowYtdlp) {
        fwrite(STDERR, "yt-dlp downloads are disabled (ALLOW_YTDLP=false)\n");
        exit(2);
    }
    $fileName ??= Util::safeFilename(basename((string) parse_url($source, PHP_URL_PATH)), 'download');
}

if ($fileSize !== null && $fileSize > $config->maxSourceBytes()) {
    fwrite(STDERR, 'File exceeds the maximum of ' . Util::formatBytes($config->maxFileBytes) . "\n");
    exit(2);
}

$jobId = $queue->enqueue([
    'source_type' => $type,
    'source_ref' => $source,
    'source_meta' => $auto ? ['auto' => true] : [],
    'target_peer' => $target,
    'caption' => $caption,
    'kind' => $kind,
    'requested_by' => 'cli',
    'file_name' => $fileName,
    'file_size' => $fileSize,
    'total_bytes' => $fileSize ?? 0,
    'mime' => $mime,
    'idempotency_key' => $idempotency,
]);

echo "Queued job #{$jobId}\n";

if (isset($opts['wait'])) {
    $timeout = max(0, (int) ($opts['timeout'] ?? 0));
    $deadline = $timeout > 0 ? microtime(true) + $timeout : null;
    while (true) {
        $job = $queue->get($jobId);
        if ($job === null) {
            fwrite(STDERR, "Job disappeared\n");
            exit(1);
        }
        if (in_array($job['status'], Queue::TERMINAL_STATUSES, true)) {
            $public = $queue->publicJob($job);
            echo json_encode($public, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            exit($job['status'] === 'done' ? 0 : 1);
        }
        if ($deadline !== null && microtime(true) > $deadline) {
            echo "Timed out; job is still {$job['status']}\n";
            exit(2);
        }
        usleep(1_000_000);
    }
}
