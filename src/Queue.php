<?php declare(strict_types=1);

namespace TgApp;

use PDO;
use PDOException;

final class Queue
{
    public const RUNNING_STATUSES = ['starting', 'downloading', 'probing', 'uploading'];
    public const ACTIVE_STATUSES = ['queued', 'starting', 'downloading', 'probing', 'uploading'];
    public const TERMINAL_STATUSES = ['done', 'failed', 'canceled'];

    private const UPDATABLE = [
        'status', 'source_type', 'source_ref', 'source_meta', 'target_peer', 'resolved_peer',
        'caption', 'parse_mode', 'kind', 'requested_by', 'notice_chat_id', 'notice_message_id',
        'file_path', 'file_name', 'file_size', 'total_bytes', 'mime', 'duration', 'width', 'height',
        'thumb_path', 'bytes_done', 'progress', 'attempts', 'max_attempts', 'available_at',
        'heartbeat_at', 'error', 'note', 'message_id', 'file_id', 'file_unique_id', 'started_at', 'finished_at',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    private function pdo(): PDO
    {
        return $this->db->pdo();
    }

    /**
     * @param array<string,mixed> $data
     */
    public function enqueue(array $data): int
    {
        $now = time();
        $idempotencyKey = isset($data['idempotency_key']) && $data['idempotency_key'] !== ''
            ? (string) $data['idempotency_key']
            : null;

        if ($idempotencyKey !== null) {
            $stmt = $this->pdo()->prepare('SELECT id FROM jobs WHERE idempotency_key = ? LIMIT 1');
            $stmt->execute([$idempotencyKey]);
            $existing = $stmt->fetchColumn();
            if ($existing !== false) {
                return (int) $existing;
            }
        }

        $meta = $data['source_meta'] ?? [];
        if (is_array($meta)) {
            $meta = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        $sql = 'INSERT INTO jobs (
            status, source_type, source_ref, source_meta, target_peer, caption, parse_mode, kind,
            requested_by, user_id, notice_chat_id, notice_message_id, file_path, file_name, file_size, total_bytes, mime,
            duration, width, height, max_attempts, available_at, idempotency_key, created_at, updated_at
        ) VALUES (
            :status, :source_type, :source_ref, :source_meta, :target_peer, :caption, :parse_mode, :kind,
            :requested_by, :user_id, :notice_chat_id, :notice_message_id, :file_path, :file_name, :file_size, :total_bytes, :mime,
            :duration, :width, :height, :max_attempts, :available_at, :idempotency_key, :created_at, :updated_at
        )';

        try {
            $stmt = $this->pdo()->prepare($sql);
            $stmt->execute([
                ':status' => (string) ($data['status'] ?? 'queued'),
                ':source_type' => (string) ($data['source_type'] ?? 'url'),
                ':source_ref' => (string) ($data['source_ref'] ?? ''),
                ':source_meta' => is_string($meta) ? $meta : '{}',
                ':target_peer' => (string) ($data['target_peer'] ?? ''),
                ':caption' => (string) ($data['caption'] ?? ''),
                ':parse_mode' => (string) ($data['parse_mode'] ?? 'text'),
                ':kind' => (string) ($data['kind'] ?? 'auto'),
                ':requested_by' => (string) ($data['requested_by'] ?? ''),
                ':user_id' => max(0, (int) ($data['user_id'] ?? 0)),
                ':notice_chat_id' => isset($data['notice_chat_id']) ? (string) $data['notice_chat_id'] : null,
                ':notice_message_id' => isset($data['notice_message_id']) ? (int) $data['notice_message_id'] : null,
                ':file_path' => $data['file_path'] ?? null,
                ':file_name' => $data['file_name'] ?? null,
                ':file_size' => isset($data['file_size']) ? (int) $data['file_size'] : null,
                ':total_bytes' => isset($data['total_bytes']) ? (int) $data['total_bytes'] : 0,
                ':mime' => $data['mime'] ?? null,
                ':duration' => isset($data['duration']) ? (float) $data['duration'] : null,
                ':width' => isset($data['width']) ? (int) $data['width'] : null,
                ':height' => isset($data['height']) ? (int) $data['height'] : null,
                ':max_attempts' => max(1, (int) ($data['max_attempts'] ?? 3)),
                ':available_at' => (int) ($data['available_at'] ?? $now),
                ':idempotency_key' => $idempotencyKey,
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            return (int) $this->pdo()->lastInsertId();
        } catch (PDOException $e) {
            if ($idempotencyKey !== null && str_contains($e->getMessage(), 'UNIQUE')) {
                $stmt = $this->pdo()->prepare('SELECT id FROM jobs WHERE idempotency_key = ? LIMIT 1');
                $stmt->execute([$idempotencyKey]);
                $existing = $stmt->fetchColumn();
                if ($existing !== false) {
                    return (int) $existing;
                }
            }
            throw $e;
        }
    }

    public function claim(): ?array
    {
        $pdo = $this->pdo();
        $now = time();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $pdo->prepare(
                "SELECT * FROM jobs WHERE status = 'queued' AND available_at <= ? ORDER BY id ASC LIMIT 1"
            );
            $stmt->execute([$now]);
            $job = $stmt->fetch();
            if ($job === false) {
                $pdo->exec('COMMIT');
                return null;
            }
            $upd = $pdo->prepare(
                "UPDATE jobs SET status = 'starting', attempts = attempts + 1, started_at = ?,
                 heartbeat_at = ?, updated_at = ?, error = NULL WHERE id = ? AND status = 'queued'"
            );
            $upd->execute([$now, $now, $now, (int) $job['id']]);
            if ($upd->rowCount() !== 1) {
                $pdo->exec('ROLLBACK');
                return null;
            }
            $pdo->exec('COMMIT');
            return $this->get((int) $job['id']);
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    public function get(int $id): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM jobs WHERE id = ?');
        $stmt->execute([$id]);
        $job = $stmt->fetch();
        return $job === false ? null : $job;
    }

    /** @return list<array<string,mixed>> */
    public function list(int $limit = 50, ?string $status = null, int $offset = 0, ?int $userId = null): array
    {
        $limit = max(1, min($limit, 200));
        $offset = max(0, $offset);
        $where = [];
        $args = [];
        if ($status !== null && $status !== '') {
            $where[] = 'status = ?';
            $args[] = $status;
        }
        if ($userId !== null) {
            $where[] = 'user_id = ?';
            $args[] = $userId;
        }
        $sql = 'SELECT * FROM jobs'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' ORDER BY id DESC LIMIT ? OFFSET ?';
        $args[] = $limit;
        $args[] = $offset;
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll();
    }

    /** @param array<string,mixed> $fields */
    public function update(int $id, array $fields): bool
    {
        if ($fields === []) {
            return false;
        }
        $sets = [];
        $args = [];
        foreach ($fields as $key => $value) {
            if (!in_array($key, self::UPDATABLE, true)) {
                continue;
            }
            if ($key === 'source_meta' && is_array($value)) {
                $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            }
            $sets[] = "{$key} = ?";
            $args[] = $value;
        }
        if ($sets === []) {
            return false;
        }
        $sets[] = 'updated_at = ?';
        $args[] = time();
        $args[] = $id;
        $stmt = $this->pdo()->prepare('UPDATE jobs SET ' . implode(', ', $sets) . ' WHERE id = ?');
        $stmt->execute($args);
        return $stmt->rowCount() > 0;
    }

    public function progress(int $id, int $bytesDone, int $totalBytes, float $progress): void
    {
        $now = time();
        $stmt = $this->pdo()->prepare(
            "UPDATE jobs SET bytes_done = ?, total_bytes = ?, progress = ?, heartbeat_at = ?, updated_at = ?
             WHERE id = ? AND status IN ('starting','downloading','probing','uploading')"
        );
        $stmt->execute([
            max(0, $bytesDone),
            max(0, $totalBytes),
            max(0.0, min(100.0, $progress)),
            $now,
            $now,
            $id,
        ]);
    }

    public function heartbeat(int $id): void
    {
        $now = time();
        $stmt = $this->pdo()->prepare(
            "UPDATE jobs SET heartbeat_at = ?, updated_at = ? WHERE id = ? AND status IN ('starting','downloading','probing','uploading')"
        );
        $stmt->execute([$now, $now, $id]);
    }

    public function isCanceled(int $id): bool
    {
        $stmt = $this->pdo()->prepare('SELECT status FROM jobs WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetchColumn() === 'canceled';
    }

    /** @param array<string,mixed> $result */
    public function complete(int $id, array $result = []): void
    {
        $now = time();
        $fields = [
            'status' => 'done',
            'progress' => 100,
            'error' => null,
            'heartbeat_at' => null,
            'finished_at' => $now,
            'updated_at' => $now,
        ];
        foreach (['message_id', 'file_id', 'file_unique_id', 'file_size', 'total_bytes', 'mime', 'duration', 'width', 'height', 'resolved_peer', 'thumb_path', 'bytes_done', 'note'] as $key) {
            if (array_key_exists($key, $result)) {
                $fields[$key] = $result[$key];
            }
        }
        $this->update($id, $fields);
    }

    /** @return 'queued'|'failed'|'canceled' */
    public function fail(int $id, string $error, bool $retryable = true): string
    {
        $job = $this->get($id);
        if ($job === null) {
            return 'failed';
        }
        $now = time();
        if ($job['status'] === 'canceled') {
            $this->update($id, ['finished_at' => $now, 'heartbeat_at' => null, 'updated_at' => $now]);
            return 'canceled';
        }
        $error = mb_substr(trim($error), 0, 4000);
        $attempts = (int) $job['attempts'];
        $maxAttempts = max(1, (int) $job['max_attempts']);
        if ($retryable && $attempts < $maxAttempts) {
            $delay = min(600, 15 * (2 ** max(0, $attempts - 1)));
            $this->update($id, [
                'status' => 'queued',
                'error' => $error,
                'progress' => 0,
                'bytes_done' => 0,
                'heartbeat_at' => null,
                'available_at' => $now + $delay,
                'updated_at' => $now,
            ]);
            return 'queued';
        }
        $this->update($id, [
            'status' => 'failed',
            'error' => $error,
            'heartbeat_at' => null,
            'finished_at' => $now,
            'updated_at' => $now,
        ]);
        return 'failed';
    }

    public function cancel(int $id): bool
    {
        $now = time();
        $stmt = $this->pdo()->prepare(
            "UPDATE jobs SET status = 'canceled', error = 'Canceled by user', heartbeat_at = NULL,
             finished_at = ?, updated_at = ? WHERE id = ? AND status NOT IN ('done','failed','canceled')"
        );
        $stmt->execute([$now, $now, $id]);
        return $stmt->rowCount() > 0;
    }

    public function retry(int $id): bool
    {
        $now = time();
        $stmt = $this->pdo()->prepare(
            "UPDATE jobs SET status = 'queued', attempts = 0, progress = 0, bytes_done = 0, error = NULL, note = NULL,
             available_at = ?, heartbeat_at = NULL, started_at = NULL, finished_at = NULL, updated_at = ?
             WHERE id = ? AND status IN ('failed','canceled')"
        );
        $stmt->execute([$now, $now, $id]);
        return $stmt->rowCount() > 0;
    }

    public function recoverStale(int $olderThanSeconds = 300): int
    {
        $cutoff = time() - max(30, $olderThanSeconds);
        $pdo = $this->pdo();
        $stmt = $pdo->prepare(
            "SELECT * FROM jobs WHERE status IN ('starting','downloading','probing','uploading')
             AND (heartbeat_at IS NULL OR heartbeat_at < ?)"
        );
        $stmt->execute([$cutoff]);
        $jobs = $stmt->fetchAll();
        $count = 0;
        foreach ($jobs as $job) {
            $id = (int) $job['id'];
            $attempts = (int) $job['attempts'];
            $maxAttempts = max(1, (int) $job['max_attempts']);
            if ($attempts >= $maxAttempts) {
                $this->fail($id, 'Worker stopped during processing (stale job)', false);
            } else {
                $this->update($id, [
                    'status' => 'queued',
                    'error' => 'Recovered stale job after worker restart',
                    'progress' => 0,
                    'bytes_done' => 0,
                    'heartbeat_at' => null,
                    'available_at' => time() + 5,
                ]);
            }
            $count++;
        }
        return $count;
    }

    public function activeCount(?int $userId = null): int
    {
        $sql = "SELECT COUNT(*) FROM jobs WHERE status IN ('queued','starting','downloading','probing','uploading')";
        $args = [];
        if ($userId !== null) {
            $sql .= ' AND user_id = ?';
            $args[] = $userId;
        }
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($args);
        return (int) $stmt->fetchColumn();
    }

    /** @return array<string,int> */
    public function stats(?int $userId = null): array
    {
        $out = [
            'queued' => 0, 'starting' => 0, 'downloading' => 0, 'probing' => 0,
            'uploading' => 0, 'done' => 0, 'failed' => 0, 'canceled' => 0, 'total' => 0,
        ];
        $sql = 'SELECT status, COUNT(*) AS n FROM jobs';
        $args = [];
        if ($userId !== null) {
            $sql .= ' WHERE user_id = ?';
            $args[] = $userId;
        }
        $sql .= ' GROUP BY status';
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($args);
        foreach ($stmt->fetchAll() as $row) {
            $status = (string) $row['status'];
            $count = (int) $row['n'];
            $out[$status] = $count;
            $out['total'] += $count;
        }
        return $out;
    }

    public function getChatTarget(int|string $chatId): ?string
    {
        $stmt = $this->pdo()->prepare('SELECT default_target FROM chat_settings WHERE chat_id = ?');
        $stmt->execute([(string) $chatId]);
        $value = $stmt->fetchColumn();
        return $value === false || $value === '' ? null : (string) $value;
    }

    public function setChatTarget(int|string $chatId, string $target): void
    {
        $now = time();
        $stmt = $this->pdo()->prepare(
            'INSERT INTO chat_settings (chat_id, default_target, updated_at) VALUES (?, ?, ?)
             ON CONFLICT(chat_id) DO UPDATE SET default_target = excluded.default_target, updated_at = excluded.updated_at'
        );
        $stmt->execute([(string) $chatId, $target, $now]);
    }

    /** @param list<array{peer_id:string,title:string,username:?string}> $targets */
    public function replaceTargets(array $targets): void
    {
        $now = time();
        $pdo = $this->pdo();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $pdo->exec('DELETE FROM targets');
            $stmt = $pdo->prepare('INSERT INTO targets (peer_id, title, username, updated_at) VALUES (?, ?, ?, ?)');
            foreach ($targets as $target) {
                $stmt->execute([
                    (string) $target['peer_id'],
                    (string) $target['title'],
                    $target['username'] !== null && $target['username'] !== '' ? (string) $target['username'] : null,
                    $now,
                ]);
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /** @return list<array{peer_id:string,title:string,username:?string}> */
    public function listTargets(): array
    {
        $rows = $this->pdo()->query('SELECT peer_id, title, username FROM targets ORDER BY title COLLATE NOCASE')->fetchAll();
        return array_map(static fn (array $row): array => [
            'peer_id' => (string) $row['peer_id'],
            'title' => (string) $row['title'],
            'username' => $row['username'] !== null ? (string) $row['username'] : null,
        ], $rows);
    }

    /** @return list<string> */
    public function knownTargetPeers(): array
    {
        $rows = $this->pdo()->query('SELECT target_peer, resolved_peer FROM jobs')->fetchAll();
        $unique = [];
        foreach ($rows as $row) {
            foreach ([$row['target_peer'] ?? '', $row['resolved_peer'] ?? ''] as $value) {
                foreach (preg_split('/[\s,;]+/', (string) $value) ?: [] as $item) {
                    $item = trim($item);
                    if ($item !== '') {
                        $unique[strtolower($item)] = $item;
                    }
                }
            }
        }
        return array_values($unique);
    }

    /** @param array<string,mixed> $data */
    public function createUpload(array $data): void
    {
        $now = time();
        $stmt = $this->pdo()->prepare(
            'INSERT INTO uploads (id, name, size, mime, target, caption, kind, parse_mode, chunk_size, requested_by, user_id, created_at, updated_at)
             VALUES (:id, :name, :size, :mime, :target, :caption, :kind, :parse_mode, :chunk_size, :requested_by, :user_id, :created_at, :updated_at)'
        );
        $stmt->execute([
            ':id' => (string) $data['id'],
            ':name' => (string) $data['name'],
            ':size' => (int) $data['size'],
            ':mime' => (string) ($data['mime'] ?? ''),
            ':target' => (string) ($data['target'] ?? ''),
            ':caption' => (string) ($data['caption'] ?? ''),
            ':kind' => (string) ($data['kind'] ?? 'auto'),
            ':parse_mode' => (string) ($data['parse_mode'] ?? 'text'),
            ':chunk_size' => (int) $data['chunk_size'],
            ':requested_by' => (string) ($data['requested_by'] ?? ''),
            ':user_id' => max(0, (int) ($data['user_id'] ?? 0)),
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
    }

    public function getUpload(string $id): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM uploads WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function touchUpload(string $id): void
    {
        $stmt = $this->pdo()->prepare('UPDATE uploads SET updated_at = ? WHERE id = ?');
        $stmt->execute([time(), $id]);
    }

    public function deleteUpload(string $id): void
    {
        $stmt = $this->pdo()->prepare('DELETE FROM uploads WHERE id = ?');
        $stmt->execute([$id]);
    }

    /** @return list<array<string,mixed>> */
    public function staleUploads(int $olderThanHours): array
    {
        $cutoff = time() - max(1, $olderThanHours) * 3600;
        $stmt = $this->pdo()->prepare('SELECT * FROM uploads WHERE updated_at < ?');
        $stmt->execute([$cutoff]);
        return $stmt->fetchAll();
    }

    public function prune(int $jobRetentionDays): int
    {
        $cutoff = time() - max(1, $jobRetentionDays) * 86400;
        $stmt = $this->pdo()->prepare(
            "DELETE FROM jobs WHERE status IN ('done','failed','canceled') AND updated_at < ?"
        );
        $stmt->execute([$cutoff]);
        return $stmt->rowCount();
    }

    public function pruneLoginAttempts(int $olderThanSeconds = 86400): void
    {
        $stmt = $this->pdo()->prepare('DELETE FROM login_attempts WHERE ts < ?');
        $stmt->execute([time() - $olderThanSeconds]);
    }

    public function setMeta(string $key, string $value): void
    {
        $stmt = $this->pdo()->prepare(
            'INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value'
        );
        $stmt->execute([$key, $value]);
    }

    public function getMeta(string $key): ?string
    {
        $stmt = $this->pdo()->prepare('SELECT value FROM meta WHERE key = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    /** @return array<string,mixed>|null */
    public function publicJob(?array $job): ?array
    {
        if ($job === null) {
            return null;
        }
        $out = [
            'id' => (int) $job['id'],
            'status' => (string) $job['status'],
            'source_type' => (string) $job['source_type'],
            'target' => (string) $job['target_peer'],
            'caption' => (string) $job['caption'],
            'kind' => (string) $job['kind'],
            'requested_by' => (string) $job['requested_by'],
            'user_id' => (int) ($job['user_id'] ?? 0),
            'file_name' => $job['file_name'],
            'file_size' => $job['file_size'] !== null ? (int) $job['file_size'] : null,
            'total_bytes' => (int) $job['total_bytes'],
            'bytes_done' => (int) $job['bytes_done'],
            'mime' => $job['mime'],
            'duration' => $job['duration'] !== null ? (float) $job['duration'] : null,
            'width' => $job['width'] !== null ? (int) $job['width'] : null,
            'height' => $job['height'] !== null ? (int) $job['height'] : null,
            'progress' => round((float) $job['progress'], 2),
            'attempts' => (int) $job['attempts'],
            'max_attempts' => (int) $job['max_attempts'],
            'error' => $job['error'],
            'note' => $job['note'] ?? null,
            'message_id' => $job['message_id'] !== null ? (int) $job['message_id'] : null,
            'file_id' => $job['file_id'],
            'file_unique_id' => $job['file_unique_id'],
            'created_at' => (int) $job['created_at'],
            'updated_at' => (int) $job['updated_at'],
            'started_at' => $job['started_at'] !== null ? (int) $job['started_at'] : null,
            'finished_at' => $job['finished_at'] !== null ? (int) $job['finished_at'] : null,
            'source' => in_array($job['source_type'], ['url', 'ytdlp', 'youtube'], true) ? (string) $job['source_ref'] : null,
        ];
        return $out;
    }
}
