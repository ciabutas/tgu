<?php declare(strict_types=1);

namespace TgApp;

use PDO;

/**
 * Web panel accounts backed by Telegram phone login.
 *
 * The password-protected owner account is represented by user id 0 and is
 * never stored in this table.
 */
final class Users
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';

    public const CHANNEL_READY = 'ready';
    public const CHANNEL_NEEDS_BOT = 'needs_bot';

    public const EXPORT_FORMAT = 'tg-uploader-users';
    public const EXPORT_VERSION = 1;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string,mixed>|null */
    public function get(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    public function findByTelegramId(int $telegramId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE telegram_id = ?');
        $stmt->execute([$telegramId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    public function findByGoogleSub(string $googleSub): ?array
    {
        if ($googleSub === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE google_sub = ?');
        $stmt->execute([$googleSub]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * Link (or refresh the email of) a Google identity for a user.
     *
     * @throws \DomainException when the Google account belongs to another user.
     */
    public function linkGoogle(int $id, string $googleSub, string $googleEmail): void
    {
        $googleSub = trim($googleSub);
        if ($googleSub === '') {
            throw new \InvalidArgumentException('Invalid Google account subject');
        }
        $owner = $this->findByGoogleSub($googleSub);
        if ($owner !== null && (int) $owner['id'] !== $id) {
            throw new \DomainException('This Google account is already linked to another user.');
        }
        $stmt = $this->pdo->prepare('UPDATE users SET google_sub = ?, google_email = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$googleSub, substr(trim($googleEmail), 0, 254), time(), $id]);
    }

    public function unlinkGoogle(int $id): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET google_sub = NULL, google_email = NULL, updated_at = ? WHERE id = ?');
        $stmt->execute([time(), $id]);
    }

    /** @return array<string,mixed>|null */
    public function findByMetamaskAddress(string $address): ?array
    {
        $address = EthereumSignature::normalizeAddress($address);
        if ($address === null) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE metamask_address = ?');
        $stmt->execute([$address]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * Link a MetaMask wallet address to a user.
     *
     * @throws \DomainException when the wallet is already linked to another user.
     */
    public function linkMetamask(int $id, string $address): void
    {
        $address = EthereumSignature::normalizeAddress($address);
        if ($address === null) {
            throw new \InvalidArgumentException('Invalid MetaMask address');
        }
        $owner = $this->findByMetamaskAddress($address);
        if ($owner !== null && (int) $owner['id'] !== $id) {
            throw new \DomainException('This MetaMask wallet is already linked to another user.');
        }
        $stmt = $this->pdo->prepare('UPDATE users SET metamask_address = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$address, time(), $id]);
    }

    public function unlinkMetamask(int $id): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET metamask_address = NULL, updated_at = ? WHERE id = ?');
        $stmt->execute([time(), $id]);
    }

    /**
     * @param array<string,mixed> $self Telegram user object from MadelineProto.
     */
    public function create(int $telegramId, array $self, string $sessionPath): int
    {
        $now = time();
        $username = isset($self['username']) && $self['username'] !== '' ? '@' . ltrim((string) $self['username'], '@') : null;
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (telegram_id, phone, first_name, last_name, username, status, is_admin, session_path, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?)'
        );
        $stmt->execute([
            $telegramId,
            (string) ($self['phone'] ?? ''),
            (string) ($self['first_name'] ?? ''),
            (string) ($self['last_name'] ?? ''),
            $username,
            self::STATUS_PENDING,
            $sessionPath,
            $now,
            $now,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string,mixed> $self */
    public function updateProfile(int $id, array $self, ?string $sessionPath = null): void
    {
        $username = isset($self['username']) && $self['username'] !== '' ? '@' . ltrim((string) $self['username'], '@') : null;
        $fields = [
            'phone' => (string) ($self['phone'] ?? ''),
            'first_name' => (string) ($self['first_name'] ?? ''),
            'last_name' => (string) ($self['last_name'] ?? ''),
            'username' => $username,
            'updated_at' => time(),
        ];
        if ($sessionPath !== null && $sessionPath !== '') {
            $fields['session_path'] = $sessionPath;
        }
        $sets = [];
        $args = [];
        foreach ($fields as $key => $value) {
            $sets[] = "{$key} = ?";
            $args[] = $value;
        }
        $args[] = $id;
        $stmt = $this->pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?');
        $stmt->execute($args);
    }

    public function touchLogin(int $id): void
    {
        $now = time();
        $stmt = $this->pdo->prepare('UPDATE users SET last_login_at = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$now, $now, $id]);
    }

    public function setStatus(int $id, string $status): void
    {
        if (!in_array($status, [self::STATUS_PENDING, self::STATUS_ACTIVE, self::STATUS_SUSPENDED], true)) {
            throw new \InvalidArgumentException('Invalid user status');
        }
        $stmt = $this->pdo->prepare('UPDATE users SET status = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$status, time(), $id]);
    }

    /**
     * Permanently remove a user and everything tied to the account: the
     * channel list, all jobs and in-flight uploads, and the account row
     * itself (which also removes the Google link, phone and profile).
     *
     * Returns what the caller needs to clean up files on disk: the
     * Telegram session path plus the removed job/upload ids (whose
     * temp/chunk files are named after them). Local source files that
     * jobs pointed at are never touched — they belong to the user.
     *
     * @return array{session_path:?string,job_ids:list<int>,upload_ids:list<string>}
     */
    public function delete(int $id): array
    {
        $user = $this->get($id);
        $sessionPath = $user !== null && (string) ($user['session_path'] ?? '') !== ''
            ? (string) $user['session_path']
            : null;

        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $this->pdo->prepare('SELECT id FROM jobs WHERE user_id = ?');
            $stmt->execute([$id]);
            $jobIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

            $stmt = $this->pdo->prepare('SELECT id FROM uploads WHERE user_id = ?');
            $stmt->execute([$id]);
            $uploadIds = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

            $delDownload = $this->pdo->prepare('DELETE FROM download_requests WHERE job_id = ?');
            foreach ($jobIds as $jobId) {
                $delDownload->execute([(int) $jobId]);
            }

            foreach ([
                'DELETE FROM user_channels WHERE user_id = ?',
                'DELETE FROM download_requests WHERE user_id = ?',
                'DELETE FROM jobs WHERE user_id = ?',
                'DELETE FROM uploads WHERE user_id = ?',
                'DELETE FROM users WHERE id = ?',
            ] as $sql) {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([$id]);
            }
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (\Throwable) {
            }
            throw $e;
        }

        return [
            'session_path' => $sessionPath,
            'job_ids' => $jobIds,
            'upload_ids' => $uploadIds,
        ];
    }

    /** @return list<array<string,mixed>> */
    public function list(): array
    {
        return $this->pdo->query(
            'SELECT * FROM users ORDER BY
             CASE status WHEN \'pending\' THEN 0 WHEN \'active\' THEN 1 ELSE 2 END,
             created_at DESC'
        )->fetchAll();
    }

    public function countByStatus(string $status): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE status = ?');
        $stmt->execute([$status]);
        return (int) $stmt->fetchColumn();
    }

    /** @return array<string,mixed>|null */
    public function findChannel(int $userId, string $peerId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM user_channels WHERE user_id = ? AND peer_id = ?');
        $stmt->execute([$userId, $peerId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @param list<array{peer_id:string,title:string,username:?string,status:string}> $channels
     */
    public function replaceChannels(int $userId, array $channels): void
    {
        $now = time();
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $this->pdo->prepare('DELETE FROM user_channels WHERE user_id = ?');
            $stmt->execute([$userId]);
            $insert = $this->pdo->prepare(
                'INSERT INTO user_channels (user_id, peer_id, title, username, status, checked_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($channels as $channel) {
                $insert->execute([
                    $userId,
                    (string) $channel['peer_id'],
                    (string) $channel['title'],
                    $channel['username'] !== null && $channel['username'] !== '' ? (string) $channel['username'] : null,
                    (string) $channel['status'],
                    $now,
                    $now,
                    $now,
                ]);
            }
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /** @return list<array<string,mixed>> */
    public function listChannels(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM user_channels WHERE user_id = ?
             ORDER BY CASE status WHEN 'ready' THEN 0 ELSE 1 END, title COLLATE NOCASE"
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    /**
     * Portable backup of every user account plus their channel list, for
     * moving an install to a new server. Imported accounts keep their
     * status (active users stay approved and can sign in with Telegram
     * immediately; pending/suspended stay as they were).
     *
     * Deliberately excluded: the internal row id (identities are keyed by
     * telegram_id here) and session_path (machine-specific; a fresh
     * Telegram phone login on the new server creates a new session and
     * login updates the path, without touching the imported status).
     *
     * @return array<string,mixed>
     */
    public function exportAll(): array
    {
        $users = [];
        $rows = $this->pdo->query('SELECT * FROM users ORDER BY id ASC')->fetchAll();
        foreach ($rows as $row) {
            $channels = [];
            foreach ($this->listChannels((int) $row['id']) as $channel) {
                $channels[] = [
                    'peer_id' => (string) $channel['peer_id'],
                    'title' => (string) $channel['title'],
                    'username' => ($channel['username'] ?? null) !== null && (string) $channel['username'] !== '' ? (string) $channel['username'] : null,
                    'status' => (string) $channel['status'] === self::CHANNEL_READY ? self::CHANNEL_READY : self::CHANNEL_NEEDS_BOT,
                    'checked_at' => isset($channel['checked_at']) && (int) $channel['checked_at'] > 0 ? (int) $channel['checked_at'] : null,
                ];
            }
            $users[] = [
                'telegram_id' => (int) $row['telegram_id'],
                'phone' => (string) ($row['phone'] ?? ''),
                'first_name' => (string) ($row['first_name'] ?? ''),
                'last_name' => (string) ($row['last_name'] ?? ''),
                'username' => ($row['username'] ?? null) !== null && (string) $row['username'] !== '' ? (string) $row['username'] : null,
                'status' => (string) $row['status'],
                'is_admin' => (int) ($row['is_admin'] ?? 0),
                'created_at' => (int) ($row['created_at'] ?? 0),
                'updated_at' => (int) ($row['updated_at'] ?? 0),
                'last_login_at' => isset($row['last_login_at']) && (int) $row['last_login_at'] > 0 ? (int) $row['last_login_at'] : null,
                'google_sub' => isset($row['google_sub']) && (string) $row['google_sub'] !== '' ? (string) $row['google_sub'] : null,
                'google_email' => isset($row['google_email']) && (string) $row['google_email'] !== '' ? (string) $row['google_email'] : null,
                'metamask_address' => isset($row['metamask_address']) && (string) $row['metamask_address'] !== '' ? (string) $row['metamask_address'] : null,
                'channels' => $channels,
            ];
        }

        return [
            'app' => self::EXPORT_FORMAT,
            'version' => self::EXPORT_VERSION,
            'exported_at' => time(),
            'users' => $users,
        ];
    }

    /**
     * Restore users (and their channels) from exportAll() data.
     *
     * Accounts are matched by telegram_id. Mode "upsert" updates existing
     * accounts (profile, status, channels) from the file; mode "skip"
     * leaves existing accounts untouched. Entries without a valid
     * telegram_id are skipped; an invalid status falls back to "pending"
     * (needs owner approval) rather than granting access.
     *
     * @param array<string,mixed>|list<mixed> $data Decoded export JSON.
     * @return array{created:int,updated:int,skipped:int,channels:int}
     */
    public function importAll(array $data, string $mode = 'upsert'): array
    {
        if (isset($data['app']) && (string) $data['app'] !== self::EXPORT_FORMAT) {
            throw new \InvalidArgumentException('Not a TG Uploader users export file.');
        }
        if (isset($data['version']) && (int) $data['version'] > self::EXPORT_VERSION) {
            throw new \InvalidArgumentException('Unsupported users export version: ' . (int) $data['version']);
        }
        $entries = $data['users'] ?? $data;
        if (!is_array($entries)) {
            throw new \InvalidArgumentException('Users export does not contain a user list.');
        }

        $now = time();
        $result = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'channels' => 0];

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                $result['skipped']++;
                continue;
            }
            $telegramId = (int) ($entry['telegram_id'] ?? 0);
            if ($telegramId <= 0) {
                $result['skipped']++;
                continue;
            }

            $existing = $this->findByTelegramId($telegramId);
            if ($existing !== null && $mode === 'skip') {
                $result['skipped']++;
                continue;
            }

            $status = (string) ($entry['status'] ?? self::STATUS_PENDING);
            if (!in_array($status, [self::STATUS_PENDING, self::STATUS_ACTIVE, self::STATUS_SUSPENDED], true)) {
                $status = self::STATUS_PENDING;
            }
            $phone = substr(trim((string) ($entry['phone'] ?? '')), 0, 32);
            $firstName = substr(trim((string) ($entry['first_name'] ?? '')), 0, 128);
            $lastName = substr(trim((string) ($entry['last_name'] ?? '')), 0, 128);
            $username = self::normalizeExportUsername($entry['username'] ?? null);
            $isAdmin = !empty($entry['is_admin']) ? 1 : 0;
            $createdAt = isset($entry['created_at']) && (int) $entry['created_at'] > 0 ? (int) $entry['created_at'] : $now;
            $lastLoginAt = isset($entry['last_login_at']) && (int) $entry['last_login_at'] > 0 ? (int) $entry['last_login_at'] : null;
            // Google link rides along with the account; a subject already
            // linked to a different local user is dropped, not stolen.
            $googleSub = trim((string) ($entry['google_sub'] ?? ''));
            $googleSub = ($googleSub === '' || strlen($googleSub) > 255) ? null : $googleSub;
            $googleEmail = substr(trim((string) ($entry['google_email'] ?? '')), 0, 254);
            $googleEmail = $googleEmail === '' ? null : $googleEmail;
            if ($googleSub !== null) {
                $googleOwner = $this->findByGoogleSub($googleSub);
                if ($googleOwner !== null && (int) $googleOwner['telegram_id'] !== $telegramId) {
                    $googleSub = null;
                    $googleEmail = null;
                }
            }
            // MetaMask link also rides along; a wallet owned by a different
            // local user is dropped, not stolen.
            $metamaskAddress = EthereumSignature::normalizeAddress((string) ($entry['metamask_address'] ?? ''));
            if ($metamaskAddress !== null) {
                $walletOwner = $this->findByMetamaskAddress($metamaskAddress);
                if ($walletOwner !== null && (int) $walletOwner['telegram_id'] !== $telegramId) {
                    $metamaskAddress = null;
                }
            }

            if ($existing === null) {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO users (telegram_id, phone, first_name, last_name, username, status, is_admin, session_path, created_at, updated_at, last_login_at, google_sub, google_email, metamask_address)
                     VALUES (?, ?, ?, ?, ?, ?, ?, \'\', ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$telegramId, $phone, $firstName, $lastName, $username, $status, $isAdmin, $createdAt, $now, $lastLoginAt, $googleSub, $googleEmail, $metamaskAddress]);
                $localId = (int) $this->pdo->lastInsertId();
                $result['created']++;
            } else {
                $localId = (int) $existing['id'];
                // Session path is left untouched: on this server it may
                // still be valid after a same-server re-import, and after
                // a migration the next Telegram login replaces it.
                $stmt = $this->pdo->prepare(
                    'UPDATE users SET phone = ?, first_name = ?, last_name = ?, username = ?, status = ?, is_admin = ?, updated_at = ?, last_login_at = ?, google_sub = ?, google_email = ?, metamask_address = ? WHERE telegram_id = ?'
                );
                $stmt->execute([$phone, $firstName, $lastName, $username, $status, $isAdmin, $now, $lastLoginAt, $googleSub, $googleEmail, $metamaskAddress, $telegramId]);
                $result['updated']++;
            }

            $channels = [];
            $rawChannels = $entry['channels'] ?? [];
            if (is_array($rawChannels)) {
                foreach ($rawChannels as $channel) {
                    if (!is_array($channel)) {
                        continue;
                    }
                    $peerId = trim((string) ($channel['peer_id'] ?? ''));
                    if ($peerId === '' || strlen($peerId) > 64) {
                        continue;
                    }
                    $title = trim((string) ($channel['title'] ?? ''));
                    $channels[$peerId] = [
                        'peer_id' => $peerId,
                        'title' => $title !== '' ? substr($title, 0, 256) : $peerId,
                        'username' => self::normalizeExportUsername($channel['username'] ?? null),
                        'status' => (string) ($channel['status'] ?? self::CHANNEL_NEEDS_BOT) === self::CHANNEL_READY ? self::CHANNEL_READY : self::CHANNEL_NEEDS_BOT,
                    ];
                }
            }
            $this->replaceChannels($localId, array_values($channels));
            $result['channels'] += count($channels);
        }

        return $result;
    }

    private static function normalizeExportUsername(mixed $username): ?string
    {
        if ($username === null) {
            return null;
        }
        $username = substr(trim((string) $username), 0, 64);
        $username = ltrim($username, '@');
        return $username === '' ? null : '@' . $username;
    }

    /** @return list<array{peer_id:string,title:string,username:?string}> */
    public function readyTargets(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT peer_id, title, username FROM user_channels
             WHERE user_id = ? AND status = 'ready' ORDER BY title COLLATE NOCASE"
        );
        $stmt->execute([$userId]);
        return array_map(static fn (array $row): array => [
            'peer_id' => (string) $row['peer_id'],
            'title' => (string) $row['title'],
            'username' => $row['username'] !== null ? (string) $row['username'] : null,
        ], $stmt->fetchAll());
    }

    /**
     * Find one of the user's ready channels by id, @username, or title.
     *
     * @return array<string,mixed>|null
     */
    public function findReadyTarget(int $userId, string $target): ?array
    {
        $needle = strtolower(trim($target));
        if ($needle === '') {
            return null;
        }
        $bare = ltrim($needle, '@');
        foreach ($this->listChannels($userId) as $channel) {
            if ($channel['status'] !== self::CHANNEL_READY) {
                continue;
            }
            $peer = strtolower((string) $channel['peer_id']);
            $username = strtolower(ltrim((string) ($channel['username'] ?? ''), '@'));
            $title = strtolower((string) $channel['title']);
            if ($needle === $peer || $needle === '@' . $username || $bare === $username || $needle === $title) {
                return $channel;
            }
        }
        return null;
    }
}
