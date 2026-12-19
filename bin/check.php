<?php declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo "Not found\n";
    exit;
}

use TgApp\Config;
use TgApp\Database;
use TgApp\Queue;

require dirname(__DIR__) . '/vendor/autoload.php';

$fail = 0;
$warn = 0;
$ok = static function (string $message): void {
    echo "[ OK ] {$message}\n";
};
$warning = static function (string $message) use (&$warn): void {
    $warn++;
    echo "[WARN] {$message}\n";
};
$error = static function (string $message) use (&$fail): void {
    $fail++;
    echo "[FAIL] {$message}\n";
};

echo "TG Uploader check\n=================\n";
echo 'PHP: ' . PHP_VERSION . ' (' . PHP_SAPI . ")\n";
echo 'Project: ' . dirname(__DIR__) . "\n\n";

if (version_compare(PHP_VERSION, '8.3.0', '>=')) {
    $ok('PHP >= 8.3');
} else {
    $error('PHP 8.3+ is required');
}

$extensions = ['curl', 'pdo_sqlite', 'sqlite3', 'fileinfo', 'mbstring'];
foreach ($extensions as $ext) {
    if (extension_loaded($ext)) {
        $ok("ext-{$ext}");
    } else {
        $error("missing PHP extension: {$ext}");
    }
}
if (extension_loaded('gmp')) {
    $ok('ext-gmp');
} else {
    $warning('ext-gmp is missing (MadelineProto can run without it, but it is recommended)');
}

try {
    $config = Config::load();
} catch (\Throwable $e) {
    $error('Config load failed: ' . $e->getMessage());
    echo "\nResult: {$fail} failure(s), {$warn} warning(s)\n";
    exit(1);
}

echo "\nRuntime: {$config->runtimeDir}\n";
$mode = is_dir($config->runtimeDir) ? (fileperms($config->runtimeDir) & 0777) : 0;
if ($mode === 0700) {
    $ok('runtime directory mode is 0700');
} else {
    $warning('runtime directory mode is ' . decoct($mode) . ' (expected 0700)');
}

$envFile = $config->runtimeDir . '/.env';
if (is_file($envFile)) {
    $envMode = fileperms($envFile) & 0777;
    $ok('.env exists' . ($envMode === 0600 ? ' (0600)' : ' but mode is ' . decoct($envMode)));
    if ($envMode !== 0600) {
        $warning('.env should be chmod 0600');
    }
} else {
    $error('.env is missing; run php bin/setup.php');
}

if ($config->apiId > 0) {
    $ok('API_ID is set');
} else {
    $error('API_ID is empty');
}
if ($config->apiHash !== '') {
    $ok('API_HASH is set');
} else {
    $error('API_HASH is empty');
}
if ($config->botToken !== '') {
    $ok('BOT_TOKEN is set');
} else {
    $error('BOT_TOKEN is empty');
}
if ($config->adminIds !== []) {
    $ok('ADMIN_IDS: ' . implode(', ', $config->adminIds));
} else {
    $error('ADMIN_IDS is empty; the bot will reject everyone');
}
if ($config->defaultTarget !== '') {
    $ok('DEFAULT_TARGET: ' . $config->defaultTarget);
} else {
    $warning('DEFAULT_TARGET is empty (set it, or use /target in the bot)');
}
if ($config->googleConfigured()) {
    $ok('GOOGLE_CLIENT_ID/GOOGLE_CLIENT_SECRET are set (Google sign-in enabled)');
} elseif ($config->googleClientId !== '' || $config->googleClientSecret !== '') {
    $warning('Only one of GOOGLE_CLIENT_ID/GOOGLE_CLIENT_SECRET is set; Google sign-in stays disabled until both are set');
} else {
    $ok('Google sign-in is not configured (optional)');
}
if ($config->webPassword !== '') {
    $ok('WEB_PASSWORD is set (overrides WEB_PASSWORD_HASH)');
} elseif ($config->webPasswordHash !== '') {
    $ok('WEB_PASSWORD_HASH is set');
} else {
    $error('Neither WEB_PASSWORD nor WEB_PASSWORD_HASH is set; web login is disabled');
}
if (strlen($config->apiToken) >= 32) {
    $ok('API_TOKEN is set');
} else {
    $error('API_TOKEN is empty or too short');
}

if ($config->ytdlpCookies !== '') {
    if (is_file($config->ytdlpCookies) && is_readable($config->ytdlpCookies)) {
        $ok('YTDLP_COOKIES: ' . $config->ytdlpCookies . ' (readable)');
    } else {
        $warning('YTDLP_COOKIES is set to ' . $config->ytdlpCookies . ' but the file is missing/unreadable; yt-dlp jobs will fail');
    }
} else {
    $ok('YTDLP_COOKIES is not set (yt-dlp runs without cookies; upload one in Setup section 6 if a site needs them)');
}

foreach ([
    'ffmpeg' => $config->ffmpegBin,
    'ffprobe' => $config->ffprobeBin,
    'yt-dlp' => $config->ytdlpBin,
] as $label => $bin) {
    if (is_executable($bin)) {
        $ok("{$label}: {$bin}");
    } else {
        $warning("{$label} not found/executable at {$bin}");
    }
}

try {
    $db = new Database($config->dbPath);
    $queue = new Queue($db);
    $stats = $queue->stats();
    $ok('SQLite database: ' . $config->dbPath . ' (' . $stats['total'] . ' job(s))');
    $heartbeat = $queue->getMeta('daemon_heartbeat');
    if ($heartbeat !== null && time() - (int) $heartbeat < 15) {
        $ok('daemon heartbeat is fresh');
    } else {
        $warning('daemon is not running or heartbeat is stale');
    }
} catch (\Throwable $e) {
    $error('Database error: ' . $e->getMessage());
}

if (file_exists($config->sessionPath)) {
    $ok('Telegram session exists: ' . $config->sessionPath);
} else {
    $warning('Telegram session does not exist yet; the daemon will create it on first start');
}

if ($config->watchDirs !== []) {
    $watchTarget = $config->watchTarget !== '' ? $config->watchTarget : $config->defaultTarget;
    if ($watchTarget === '') {
        $warning('WATCH_DIRS is set but WATCH_TARGET and DEFAULT_TARGET are empty');
    }
    foreach ($config->watchDirs as $dir) {
        if (!is_dir($dir)) {
            $warning("WATCH_DIRS entry does not exist: {$dir}");
        } elseif (!$config->isAllowedLocalPath($dir)) {
            $error("WATCH_DIRS entry is outside ALLOWED_LOCAL_ROOTS: {$dir}");
        } else {
            $ok("watch directory: {$dir}");
        }
    }
}

if (\function_exists('pcntl_signal')) {
    $ok('pcntl is available: SIGTERM and Ctrl-C stop the daemon cleanly');
} else {
    $warning('pcntl is missing: SIGTERM and Ctrl-C kill the daemon at once, so the session may not be saved');
}

// MadelineProto can fall back to <app dir>/MadelineProto.log, which is read-only in
// Docker unless the entrypoint linked it to the log directory.
if (is_link($config->appPath() . '/MadelineProto.log') || is_writable($config->appPath())) {
    $ok('MadelineProto fallback log can be written');
} else {
    $warning('the app directory is read-only and MadelineProto.log is not linked; the daemon may fail with "Permission denied"');
}

if ($config->maxFileBytes > 2 * 1024 * 1024 * 1024) {
    $warning('MAX_FILE_BYTES is above the 2 GB MTProto bot ceiling; SPLIT_LARGE cuts videos to this size, so keep the ceiling at or below 2147483648');
}
if ($config->chunkSize > 1024 * 1024) {
    $warning('WEB_CHUNK_SIZE is above 1 MiB; ensure nginx client_max_body_size is large enough');
}

echo "\nResult: {$fail} failure(s), {$warn} warning(s)\n";
exit($fail > 0 ? 1 : 0);
