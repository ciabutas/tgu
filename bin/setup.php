<?php declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo "Not found\n";
    exit;
}

/**
 * One-time runtime setup. Creates $TGAPP_RUNTIME (default ~/.tgapp),
 * .env and a generated web password. Safe to run again: an existing .env is
 * never overwritten.
 */

ini_set('display_errors', '1');
error_reporting(E_ALL);
date_default_timezone_set('UTC');

require dirname(__DIR__) . '/vendor/autoload.php';

$runtime = rtrim((string) (getenv('TGAPP_RUNTIME') ?: \TgApp\Config::homeDir() . '/.tgapp'), '/');
$appUrl = rtrim((string) (getenv('APP_URL') ?: 'http://localhost:8080/tg'), '/');
$ytdlpBin = (string) (getenv('YTDLP_BIN') ?: '/usr/bin/yt-dlp');
$ffmpegBin = (string) (getenv('FFMPEG_BIN') ?: '/usr/bin/ffmpeg');
$ffprobeBin = (string) (getenv('FFPROBE_BIN') ?: '/usr/bin/ffprobe');
$allowedLocalRoots = (string) (getenv('ALLOWED_LOCAL_ROOTS') ?: \TgApp\Config::homeDir());
foreach (['', '/sessions', '/db', '/logs', '/tmp', '/chunks', '/downloads', '/web-sessions'] as $sub) {
    $dir = $runtime . $sub;
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        fwrite(STDERR, "Cannot create {$dir}\n");
        exit(1);
    }
    @chmod($dir, 0700);
}
@chmod($runtime, 0700);

$envFile = $runtime . '/.env';
if (is_file($envFile)) {
    echo "Existing .env found: {$envFile}\n";
    echo "Not overwriting it. Fill in API_ID, API_HASH, BOT_TOKEN, ADMIN_IDS and DEFAULT_TARGET.\n";
    echo "Secrets file (if created earlier): {$runtime}/SECRETS.txt\n";
    exit(0);
}

$providedPassword = (string) (getenv('WEB_PASSWORD') ?: '');
if ($providedPassword !== '') {
    $password = $providedPassword;
} else {
    $password = rtrim(strtr(base64_encode(random_bytes(15)), '+/', 'Ab'), '=');
    $password = substr($password, 0, 20);
}
$apiToken = bin2hex(random_bytes(32));
$hash = password_hash($password, PASSWORD_DEFAULT);

$template = <<<ENV
# Telegram credentials (required). Get them at https://my.telegram.org/apps
API_ID=
API_HASH=
BOT_TOKEN=

# Comma-separated Telegram numeric user IDs allowed to control the bot and web panel.
# Send /id to the bot after starting it to find yours.
ADMIN_IDS=

# Default destination for jobs started by the web panel/API and CLI.
# Example: @my_channel or -1001234567890
DEFAULT_TARGET=
# Channels shown in the web target picker (IDs or @usernames, comma separated).
TARGET_CHANNELS=

# Web login password. WEB_PASSWORD is convenient for Docker/Compose and takes
# precedence over WEB_PASSWORD_HASH when both are set. Leave it empty to use the
# generated hash below, or replace the hash with: php bin/hash-password.php 'new-password' --write
WEB_PASSWORD=
WEB_PASSWORD_HASH={$hash}
API_TOKEN={$apiToken}

# App URL and runtime paths
APP_URL={$appUrl}
TGAPP_RUNTIME={$runtime}
SESSION_PATH={$runtime}/sessions/bot.madeline
DB_PATH={$runtime}/db/queue.sqlite
LOG_DIR={$runtime}/logs
TMP_DIR={$runtime}/tmp
CHUNK_DIR={$runtime}/chunks
DOWNLOAD_DIR={$runtime}/downloads
WEB_SESSION_DIR={$runtime}/web-sessions

# Upload limits: 2 GB is the MTProto bot ceiling.
MAX_FILE_BYTES=2147483648
WEB_CHUNK_SIZE=1048576
UPLOAD_PARALLEL_CHUNKS=8
DOWNLOAD_PARALLEL_CHUNKS=4
MAX_CONCURRENT_JOBS=1
MAX_QUEUE=500

# Codec handling. Remux is cheap; transcode can be very slow but keeps
# incompatible videos playable in Telegram instead of sending documents.
AUTO_REMUX=true
AUTO_TRANSCODE=true
SPLIT_LARGE=false
KEEP_SOURCES=false

# Sources
# YouTube and other sites supported by yt-dlp.
ALLOW_YTDLP=true
ALLOW_PRIVATE_URLS=false
YTDLP_BIN={$ytdlpBin}
YTDLP_COOKIES=
FFMPEG_BIN={$ffmpegBin}
FFPROBE_BIN={$ffprobeBin}
ALLOWED_LOCAL_ROOTS={$allowedLocalRoots}

# Housekeeping
JOB_RETENTION_DAYS=30
UPLOAD_RETENTION_HOURS=24
DEBUG=false
ENV;

file_put_contents($envFile, $template);
@chmod($envFile, 0600);

$passwordLine = $providedPassword !== ''
    ? 'Password:  (set via the WEB_PASSWORD environment variable)'
    : "Password:  {$password}";
$secrets = <<<TXT
TG Uploader generated secrets
=============================
Web panel: {$appUrl}/
{$passwordLine}
API token: {$apiToken}

Keep this file private. Delete it after saving the password in your password manager.
Change the password with:
  php bin/hash-password.php 'new-password' --write
TXT;
file_put_contents($runtime . '/SECRETS.txt', $secrets);
@chmod($runtime . '/SECRETS.txt', 0600);

echo "Created {$envFile} (0600)\n";
if ($providedPassword !== '') {
    echo "WEB_PASSWORD was set; its hash was stored as a fallback in .env\n";
} else {
    echo "Generated web password and API token in {$runtime}/SECRETS.txt (0600)\n";
}
echo "\nNext steps:\n";
echo "  1. Edit {$envFile}: API_ID, API_HASH, BOT_TOKEN, ADMIN_IDS, DEFAULT_TARGET\n";
echo "  2. php bin/check.php\n";
echo "  3. Start the bot: php bin/daemon.php\n";
if ($providedPassword === '') {
    echo "  4. Read the web password: cat {$runtime}/SECRETS.txt\n";
}
