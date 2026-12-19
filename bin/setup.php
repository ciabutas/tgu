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
$appUrl = rtrim((string) (getenv('APP_URL') ?: 'http://localhost:8080'), '/');
$ytdlpBin = (string) (getenv('YTDLP_BIN') ?: '/usr/bin/yt-dlp');
$ffmpegBin = (string) (getenv('FFMPEG_BIN') ?: '/usr/bin/ffmpeg');
$ffprobeBin = (string) (getenv('FFPROBE_BIN') ?: '/usr/bin/ffprobe');
$allowedLocalRoots = (string) (getenv('ALLOWED_LOCAL_ROOTS') ?: \TgApp\Config::homeDir());
// Telegram credentials may be provided as environment variables (Docker /
// Compose / CasaOS). When set, they are written into the generated .env and
// the web Setup wizard can be skipped; when empty/unset they are ignored so
// values saved later by the wizard are never shadowed.
$envCredentials = [];
foreach (['API_ID', 'API_HASH', 'BOT_TOKEN', 'GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET'] as $credKey) {
    $credValue = trim((string) (getenv($credKey) ?: ($_SERVER[$credKey] ?? '')));
    // Telegram/Google secrets never contain whitespace.
    $credValue = preg_replace('/\s+/', '', $credValue) ?? '';
    if ($credValue !== '') {
        $envCredentials[$credKey] = $credValue;
    }
}
$hasAllCredentials = isset($envCredentials['API_ID'], $envCredentials['API_HASH'], $envCredentials['BOT_TOKEN']);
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
    // Sync any non-empty credential environment variables into the existing
    // file (other settings are left untouched). This covers installing
    // first and adding API_ID/API_HASH/BOT_TOKEN to the container
    // environment later; the values are never printed.
    if ($envCredentials !== []) {
        $lines = file($envFile, FILE_IGNORE_NEW_LINES) ?: [];
        $seen = [];
        foreach ($lines as $index => $line) {
            if (preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=/', $line, $m) && isset($envCredentials[$m[1]])) {
                $lines[$index] = $m[1] . '=' . $envCredentials[$m[1]];
                $seen[$m[1]] = true;
            }
        }
        foreach ($envCredentials as $credKey => $credValue) {
            if (!isset($seen[$credKey])) {
                $lines[] = $credKey . '=' . $credValue;
            }
        }
        file_put_contents($envFile, implode("\n", $lines) . "\n", LOCK_EX);
        @chmod($envFile, 0600);
        echo 'Synced credential environment variable(s) into .env: ' . implode(', ', array_keys($envCredentials)) . "\n";
    }
    echo "Existing .env found: {$envFile}\n";
    echo "Other settings were not overwritten. Fill in any missing API_ID, API_HASH, BOT_TOKEN, ADMIN_IDS and DEFAULT_TARGET.\n";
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

$inlineApiId = $envCredentials['API_ID'] ?? '';
$inlineApiHash = $envCredentials['API_HASH'] ?? '';
$inlineBotToken = $envCredentials['BOT_TOKEN'] ?? '';
$inlineGoogleClientId = $envCredentials['GOOGLE_CLIENT_ID'] ?? '';
$inlineGoogleClientSecret = $envCredentials['GOOGLE_CLIENT_SECRET'] ?? '';

$template = <<<ENV
# Telegram credentials (required). Get them at https://my.telegram.org/apps
# They may also be supplied as Docker/Compose/CasaOS environment variables;
# non-empty environment values take precedence over the values below, and
# when all three are provided the Setup wizard can be skipped.
API_ID={$inlineApiId}
API_HASH={$inlineApiHash}
BOT_TOKEN={$inlineBotToken}

# Optional Google sign-in: Telegram users can link a Google account and sign
# in with it. Both values are required; leave both empty to disable Google
# login entirely (no Google button is shown). Redirect URI to register in
# Google Cloud Console: APP_URL/google/callback
GOOGLE_CLIENT_ID={$inlineGoogleClientId}
GOOGLE_CLIENT_SECRET={$inlineGoogleClientSecret}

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
# Oversized videos are cut into parts that each fit MAX_FILE_BYTES.
SPLIT_LARGE=true
KEEP_SOURCES=false

# Sources
# YouTube and other sites supported by yt-dlp.
ALLOW_YTDLP=true
ALLOW_PRIVATE_URLS=false
YTDLP_BIN={$ytdlpBin}
# Optional Netscape cookies.txt for yt-dlp (age/login/bot-check gated sites).
# Owners can also upload one in the Setup wizard (section 6); it is stored at
# {$runtime}/yt-dlp-cookies.txt (0600) and this is pointed at it.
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
if ($hasAllCredentials) {
    echo "  1. API_ID, API_HASH and BOT_TOKEN were taken from the environment; the Setup wizard's Telegram section can be skipped. ADMIN_IDS (and optional targets) can still be set in the wizard or in {$envFile}.\n";
} else {
    echo "  1. Edit {$envFile} or open the web Setup wizard: API_ID, API_HASH, BOT_TOKEN, ADMIN_IDS, DEFAULT_TARGET\n";
}
echo "  2. php bin/check.php\n";
echo "  3. Start the bot: php bin/daemon.php\n";
if ($providedPassword === '') {
    echo "  4. Read the web password: cat {$runtime}/SECRETS.txt\n";
}
