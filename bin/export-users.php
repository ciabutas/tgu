<?php declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo "Not found\n";
    exit;
}

/**
 * Export all Telegram web users (status + channel lists, no sessions) as
 * JSON, for moving an install to a new server. Import on the new server
 * with bin/import-users.php or the Users page in the web panel; approved
 * users then sign in with Telegram without needing approval again.
 *
 * Usage: php bin/export-users.php [--output=users.json]
 * Without --output the JSON is written to stdout.
 */

use TgApp\Config;
use TgApp\Database;
use TgApp\Users;

require dirname(__DIR__) . '/vendor/autoload.php';

$opts = getopt('', ['output:']);
$output = isset($opts['output']) ? trim((string) $opts['output']) : '';

$config = Config::instance();
$users = new Users((new Database($config->dbPath))->pdo());

$json = json_encode($users->exportAll(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if ($json === false) {
    fwrite(STDERR, "Failed to encode users export as JSON\n");
    exit(1);
}

if ($output === '') {
    echo $json . "\n";
    exit(0);
}

if (file_put_contents($output, $json . "\n") === false) {
    fwrite(STDERR, "Cannot write {$output}\n");
    exit(1);
}
@chmod($output, 0600);
echo "Exported users to {$output} (0600). Keep it private: it contains phone numbers and channel lists.\n";
