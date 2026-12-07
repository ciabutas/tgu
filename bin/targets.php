<?php declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo "Not found\n";
    exit;
}

/**
 * Refresh the channel picker cache used by the web panel.
 *
 * Reads TARGET_CHANNELS, DEFAULT_TARGET and known job targets, resolves their
 * titles through the Telegram Bot API and stores them in SQLite.
 *
 * Usage: php bin/targets.php
 */

use TgApp\Config;
use TgApp\Database;
use TgApp\Queue;
use TgApp\TargetRegistry;

require dirname(__DIR__) . '/vendor/autoload.php';

$config = Config::instance();
$db = new Database($config->dbPath);
$queue = new Queue($db);

try {
    $targets = (new TargetRegistry($config, $queue))->refresh();
} catch (\Throwable $e) {
    fwrite(STDERR, 'Target refresh failed: ' . $e->getMessage() . "\n");
    exit(1);
}

if ($targets === []) {
    echo "No channels found. Set TARGET_CHANNELS in .env to channel IDs or @usernames.\n";
    exit(0);
}

foreach ($targets as $target) {
    $suffix = $target['username'] !== null ? ' ' . $target['username'] : '';
    echo $target['title'] . $suffix . ' — ' . $target['peer_id'] . "\n";
}
