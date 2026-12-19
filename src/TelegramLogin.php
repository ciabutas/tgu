<?php declare(strict_types=1);

namespace TgApp;

use danog\MadelineProto\API;
use danog\MadelineProto\Logger;
use danog\MadelineProto\Settings;

/**
 * Per-user Telegram (MTProto) login and channel discovery.
 *
 * Each user gets their own MadelineProto session on disk. Login happens in
 * short web-request steps (phone -> code -> optional 2FA); MadelineProto keeps
 * the intermediate authorization state in the session so it survives between
 * requests.
 */
final class TelegramLogin
{
    public function __construct(private readonly Config $config)
    {
    }

    public static function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/[^0-9+]/', '', trim($phone)) ?? '';
        if ($phone === '') {
            return '';
        }
        if ($phone[0] !== '+') {
            $phone = '+' . $phone;
        }
        return preg_match('/^\+\d{6,15}$/', $phone) === 1 ? $phone : '';
    }

    public function newSessionName(): string
    {
        return 'pending-' . bin2hex(random_bytes(16));
    }

    public function sessionPath(string $name): string
    {
        if (preg_match('/^[A-Za-z0-9._-]+$/', $name) !== 1) {
            throw new \RuntimeException('Invalid Telegram session name');
        }
        return rtrim($this->config->userSessionDir, '/') . '/' . $name . '.madeline';
    }

    private function settings(): Settings
    {
        $settings = new Settings();
        $settings->getAppInfo()
            ->setApiId($this->config->apiId)
            ->setApiHash($this->config->apiHash);
        $settings->getLogger()
            ->setType(Logger::FILE_LOGGER)
            ->setExtra($this->config->logDir . '/telegram-login.log')
            ->setLevel($this->config->debug ? Logger::VERBOSE : Logger::WARNING)
            ->setMaxSize(20 * 1024 * 1024);
        return $settings;
    }

    /**
     * Run a callback against a user session while holding an exclusive lock.
     *
     * @template T
     * @param callable(API):T $callback
     * @return T
     */
    private function withSession(string $name, callable $callback): mixed
    {
        $path = $this->sessionPath($name);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create the Telegram session directory');
        }
        $lock = @fopen($path . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open the Telegram session lock');
        }
        @chmod($path . '.lock', 0600);
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new \RuntimeException('Another Telegram login step is still running. Wait a moment and try again.');
        }

        $api = null;
        try {
            try {
                $api = new API($path, $this->settings());
            } catch (\Throwable $e) {
                // MadelineProto refuses to read a session last written by a
                // newer PHP than the one running this request (e.g. session
                // touched by a PHP 8.4 CLI probe while the web server runs
                // PHP 8.3 FPM) and surfaces only "Could not read the
                // lightstate file". Translate that into an actionable error.
                $message = $e->getMessage();
                if (str_contains($message, 'lightstate file')
                    || str_contains($message, 'created on newer PHP')
                    || str_contains($message, 'Cannot deserialize session')
                ) {
                    throw new \RuntimeException(
                        'Your saved Telegram session could not be read by this web server. '
                        . 'It was most likely last saved by a different PHP version than the web server runs '
                        . '(web PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '). '
                        . 'Ask the administrator to align the PHP versions (or re-stamp the session files), '
                        . 'or sign in with Telegram again.',
                        0,
                        $e,
                    );
                }
                throw $e;
            }
            $result = $callback($api);
            // MadelineProto v8 persists session state automatically; no explicit serialize() method.
            return $result;
        } finally {
            unset($api);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function state(string $name): int
    {
        return $this->withSession($name, static fn (API $api): int => $api->getAuthorization());
    }

    /** @return array<string,mixed> */
    public function sendCode(string $name, string $phone): array
    {
        return $this->withSession($name, static function (API $api) use ($phone): array {
            if ($api->getAuthorization() === API::LOGGED_IN) {
                return ['state' => API::LOGGED_IN];
            }
            $api->phoneLogin($phone);
            return ['state' => $api->getAuthorization()];
        });
    }

    /** @return array<string,mixed> */
    public function submitCode(string $name, string $code): array
    {
        return $this->withSession($name, static function (API $api) use ($code): array {
            $result = $api->completePhoneLogin($code);
            return ['state' => $api->getAuthorization(), 'result' => $result];
        });
    }

    /** @return array<string,mixed> */
    public function submitPassword(string $name, string $password): array
    {
        return $this->withSession($name, static function (API $api) use ($password): array {
            $result = $api->complete2faLogin($password);
            return ['state' => $api->getAuthorization(), 'result' => $result];
        });
    }

    /** @return array<string,mixed> */
    public function submitSignup(string $name, string $firstName, string $lastName = ''): array
    {
        return $this->withSession($name, static function (API $api) use ($firstName, $lastName): array {
            $result = $api->completeSignup($firstName, $lastName);
            return ['state' => $api->getAuthorization(), 'result' => $result];
        });
    }

    /** @return array<string,mixed> */
    public function self(string $name): array
    {
        return $this->withSession($name, static function (API $api): array {
            if ($api->getAuthorization() !== API::LOGGED_IN) {
                throw new \RuntimeException('Telegram login is not complete');
            }
            $self = $api->getSelf();
            if (!is_array($self) || !isset($self['id'])) {
                throw new \RuntimeException('Could not read the Telegram account profile');
            }
            return $self;
        });
    }

    public function isLoggedIn(string $name): bool
    {
        try {
            return $this->state($name) === API::LOGGED_IN;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * List channels/groups where this Telegram account is an administrator.
     *
     * @return list<array{peer_id:string,title:string,username:?string}>
     */
    public function listAdminChannels(string $name): array
    {
        return $this->withSession($name, static function (API $api): array {
            if ($api->getAuthorization() !== API::LOGGED_IN) {
                throw new \RuntimeException('Telegram session expired. Sign in with Telegram again.');
            }
            // Scan the *whole* dialog list via MadelineProto's own
            // getFullDialogs(), which paginates messages.getDialogs
            // correctly (pinned + recent first, then older slices via
            // top-message offsets, all folders). Hand-rolled pagination
            // over getDialogs kept stopping after the first slice, so
            // only recent/pinned chats were ever found — e.g. an old
            // creator-owned channel among 800+ dialogs was missed.
            // Per-peer info then comes from the peer cache getInfo(),
            // which also upgrades "min" peers where possible.
            try {
                $dialogs = $api->getFullDialogs();
            } catch (\Throwable $e) {
                throw new \RuntimeException('Could not list Telegram dialogs: ' . $e->getMessage(), 0, $e);
            }
            $out = [];
            foreach ($dialogs as $peerKey => $dialog) {
                try {
                    $info = $api->getInfo($peerKey);
                } catch (\Throwable) {
                    continue;
                }
                if (!is_array($info)) {
                    continue;
                }
                $infoType = (string) ($info['type'] ?? '');
                if (!in_array($infoType, ['channel', 'supergroup', 'community', 'chat'], true)) {
                    continue;
                }
                $chat = $info['Chat'] ?? null;
                if (!is_array($chat)) {
                    continue;
                }
                if (!empty($chat['min']) || !empty($chat['left'])) {
                    continue;
                }
                $isAdmin = ($chat['creator'] ?? false)
                    || ($chat['admin'] ?? false)
                    || (isset($chat['admin_rights']) && is_array($chat['admin_rights']) && $chat['admin_rights'] !== []);
                if (!$isAdmin) {
                    continue;
                }
                // Bot API form: getFullDialogs keys and getInfo bot_api_id
                // are already Bot API ids (-100… channels, -… basic groups);
                // normalize a bare positive basic-group id just in case.
                $botApiId = $info['bot_api_id'] ?? $peerKey;
                $peerId = (string) $botApiId;
                if ($infoType === 'chat' && !str_starts_with($peerId, '-')) {
                    $peerId = '-' . $peerId;
                }
                if ($peerId === '' || $peerId === '0') {
                    continue;
                }
                $title = (string) ($chat['title'] ?? $peerId);
                $username = null;
                if (isset($chat['username']) && (string) $chat['username'] !== '') {
                    $username = '@' . $chat['username'];
                } elseif (isset($chat['usernames'][0]['username']) && (string) $chat['usernames'][0]['username'] !== '') {
                    $username = '@' . $chat['usernames'][0]['username'];
                }
                $out[$peerId] = [
                    'peer_id' => $peerId,
                    'title' => $title,
                    'username' => $username,
                ];
            }
            $out = array_values($out);
            usort($out, static fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']));
            return $out;
        });
    }

    public function logout(string $name): void
    {
        try {
            $this->withSession($name, static function (API $api): void {
                $api->logout();
            });
        } catch (\Throwable) {
            // The session may already be invalid or files already removed.
        }
    }
}
