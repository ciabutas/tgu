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

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM user_channels WHERE user_id = ?');
        $stmt->execute([$id]);
        $stmt = $this->pdo->prepare('DELETE FROM users WHERE id = ?');
        $stmt->execute([$id]);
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
