<?php declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo "Not found\n";
    exit;
}

/**
 * Import users exported with bin/export-users.php (or the web Users page).
 * Accounts are matched by telegram_id; imported statuses are preserved, so
 * previously approved users can sign in with Telegram on this server
 * without being approved again. Sessions are not part of the export; each
 * user signs in with phone/code once on the new server.
 *
 * Usage: php bin/import-users.php <file.json|-> [--mode=upsert|skip]
 * Use "-" (or omit the file argument) to read from stdin.
 * mode "upsert" (default) updates existing accounts from the file;
 * mode "skip" leaves existing accounts untouched.
 */

use TgApp\Config;
use TgApp\Database;
use TgApp\Users;

require dirname(__DIR__) . '/vendor/autoload.php';

// Manual argv scan: PHP getopt() stops at the first positional argument,
// so "--mode=skip" after the file name would otherwise be missed.
$mode = 'upsert';
$file = '';
$args = array_slice($GLOBALS['argv'] ?? [], 1);
for ($i = 0; $i < count($args); $i++) {
    $arg = (string) $args[$i];
    if (str_starts_with($arg, '--mode=')) {
        $mode = strtolower(trim(substr($arg, strlen('--mode='))));
    } elseif ($arg === '--mode' && isset($args[$i + 1])) {
        $mode = strtolower(trim((string) $args[++$i]));
    } elseif (!str_starts_with($arg, '--') && $file === '') {
        $file = $arg;
    }
}
if (!in_array($mode, ['upsert', 'skip'], true)) {
    fwrite(STDERR, "Usage: php bin/import-users.php <file.json|-> [--mode=upsert|skip]\n");
    exit(2);
}

if ($file === '' || $file === '-') {
    $raw = stream_get_contents(STDIN);
} else {
    if (!is_file($file)) {
        fwrite(STDERR, "Import file not found: {$file}\n");
        exit(1);
    }
    $raw = file_get_contents($file);
}
if ($raw === false || trim($raw) === '') {
    fwrite(STDERR, "Import file is empty\n");
    exit(1);
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    fwrite(STDERR, 'Import file is not valid JSON: ' . json_last_error_msg() . "\n");
    exit(1);
}

$config = Config::instance();
$users = new Users((new Database($config->dbPath))->pdo());

try {
    $result = $users->importAll($data, $mode);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Import failed: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "Imported users: {$result['created']} created, {$result['updated']} updated, "
    . "{$result['skipped']} skipped ({$result['channels']} channel(s)).\n";
echo "Imported accounts keep their exported status; users sign in with Telegram (phone/code) on this server.\n";
