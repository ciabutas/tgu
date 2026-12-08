<?php declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo "Not found\n";
    exit;
}

/**
 * Generate a password hash for WEB_PASSWORD_HASH.
 *
 * Usage:
 *   php bin/hash-password.php 'new-password'
 *   php bin/hash-password.php --write 'new-password'
 *   php bin/hash-password.php --generate --write
 */

require dirname(__DIR__) . '/vendor/autoload.php';

$args = array_slice($argv, 1);
$write = false;
$generate = false;
$password = null;

foreach ($args as $arg) {
    if ($arg === '--write') {
        $write = true;
    } elseif ($arg === '--generate') {
        $generate = true;
    } elseif ($password === null && !str_starts_with($arg, '--')) {
        $password = $arg;
    }
}

if ($generate) {
    $password = rtrim(strtr(base64_encode(random_bytes(15)), '+/', 'Ab'), '=');
    $password = substr($password, 0, 20);
    echo "Generated password: {$password}\n";
} elseif ($password === null) {
    echo 'Password: ';
    $password = trim((string) fgets(STDIN));
}

if ($password === null || $password === '') {
    fwrite(STDERR, "No password supplied\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);
echo "WEB_PASSWORD_HASH={$hash}\n";

if ($write) {
    $runtime = rtrim((string) (getenv('TGAPP_RUNTIME') ?: \TgApp\Config::homeDir() . '/.tgapp'), '/');
    $envFile = $runtime . '/.env';
    if (!is_file($envFile)) {
        fwrite(STDERR, "Cannot find {$envFile}\n");
        exit(1);
    }
    $contents = (string) file_get_contents($envFile);
    if (preg_match('/^WEB_PASSWORD_HASH=.*$/m', $contents)) {
        // The hash contains "$" characters; use a callback so preg_replace does not
        // interpret them as backreferences and corrupt the hash.
        $contents = preg_replace_callback(
            '/^WEB_PASSWORD_HASH=.*$/m',
            static fn (): string => 'WEB_PASSWORD_HASH=' . $hash,
            $contents,
            1,
        );
    } else {
        $contents .= "\nWEB_PASSWORD_HASH={$hash}\n";
    }
    file_put_contents($envFile, $contents);
    @chmod($envFile, 0600);
    echo "Updated {$envFile}\n";
}
