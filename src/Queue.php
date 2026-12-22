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

    public function cancel(int $id, bool $force = false): bool
    {
        $now = time();
        if ($force) {
            $stmt = $this->pdo()->prepare(
                "UPDATE jobs SET status = 'canceled', error = 'Canceled by user (forced)', heartbeat_at = NULL,
                 finished_at = ?, updated_at = ? WHERE id = ? AND status != 'canceled'"
            );
            $stmt->execute([$now, $now, $id]);
            return $stmt->rowCount() > 0;
        }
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

    public function delete(int $id): bool
    {
        $stmt = $this->pdo()->prepare("DELETE FROM jobs WHERE id = ?");
        $stmt->execute([$id]);
        if ($stmt->rowCount() > 0) {
            $this->pdo()->prepare('DELETE FROM download_requests WHERE job_id = ?')->execute([$id]);
            return true;
        }
        return false;
    }

    /** @return int number of deleted rows */
    public function deleteMany(?string $status = null, ?int $userId = null, bool $onlyTerminal = true): int
    {
        $where = [];
        $args = [];
        if ($userId !== null) {
            $where[] = 'user_id = ?';
            $args[] = $userId;
        }
        if ($status !== null && $status !== '') {
            $where[] = 'status = ?';
            $args[] = $status;
        } elseif ($onlyTerminal) {
            $where[] = "status IN ('done','failed','canceled')";
        }
        $sql = 'SELECT id FROM jobs' . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where));
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($args);
        $ids = array_map(static fn($r) => (int)$r['id'], $stmt->fetchAll());
        if ($ids === []) return 0;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $del = $this->pdo()->prepare("DELETE FROM jobs WHERE id IN ($placeholders)");
        $del->execute($ids);
        $dr = $this->pdo()->prepare("DELETE FROM download_requests WHERE job_id IN ($placeholders)");
        $dr->execute($ids);
        return count($ids);
    }

    public function count(?string $status = null, ?int $userId = null): int
    {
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
        $sql = 'SELECT COUNT(*) FROM jobs' . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where));
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($args);
        return (int) $stmt->fetchColumn();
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
        $deleted = $stmt->rowCount();
        // Download rows of pruned jobs are orphans now; their staged files
        // are swept by the worker's download cleanup.
        $this->pdo()->exec('DELETE FROM download_requests WHERE job_id NOT IN (SELECT id FROM jobs)');
        $browseCleanup = $this->pdo()->prepare(
            "DELETE FROM repost_browses WHERE status IN ('ready','failed') AND updated_at < ?"
        );
        $browseCleanup->execute([time() - 86400]);
        return $deleted;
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

    // ------------------------------------------------------------------
    // On-demand downloads of finished jobs (dashboard download button).
    // Requests live in download_requests, keyed by job; the job's
    // file_id/name/size/mime are pinned at request time so a later job
    // update cannot change what gets staged.
    // ------------------------------------------------------------------

    public function getDownload(int $jobId): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM download_requests WHERE job_id = ?');
        $stmt->execute([$jobId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * Create (or reuse/reset) a download request for a finished job.
     * Idempotent while queued/downloading/ready and the job's file_id is
     * unchanged; a failed request is re-queued on the next click.
     *
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    public function requestDownload(array $job, int $userId): array
    {
        $jobId = (int) ($job['id'] ?? 0);
        $fileId = (string) ($job['file_id'] ?? '');
        $now = time();
        $existing = $this->getDownload($jobId);
        if ($existing !== null && hash_equals((string) $existing['file_id'], $fileId)) {
            if (in_array((string) $existing['status'], ['queued', 'downloading', 'ready'], true)) {
                return $existing;
            }
            // Failed before: reset for another attempt (the staged
            // partial file, if any, is resumed by the worker).
            $this->updateDownload($jobId, [
                'status' => 'queued',
                'file_name' => (string) ($job['file_name'] ?? $existing['file_name']),
                'mime' => $job['mime'] ?? $existing['mime'],
                'size' => (int) ($job['file_size'] ?? $job['total_bytes'] ?? $existing['size']),
                'progress' => 0,
                'bytes_done' => 0,
                'attempts' => 0,
                'available_at' => $now,
                'heartbeat_at' => null,
                'error' => null,
                'finished_at' => null,
            ]);
            return $this->getDownload($jobId) ?? $existing;
        }

        $row = [
            'job_id' => $jobId,
            'user_id' => max(0, $userId),
            'file_id' => $fileId,
            'file_name' => (string) ($job['file_name'] ?? ''),
            'mime' => $job['mime'] ?? null,
            'size' => (int) ($job['file_size'] ?? $job['total_bytes'] ?? 0),
            'status' => 'queued',
            'progress' => 0,
            'bytes_done' => 0,
            'attempts' => 0,
            'max_attempts' => 3,
            'available_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $stmt = $this->pdo()->prepare(
            'INSERT INTO download_requests (
                job_id, user_id, file_id, file_name, mime, size, status, progress, bytes_done,
                attempts, max_attempts, available_at, created_at, updated_at
             ) VALUES (
                :job_id, :user_id, :file_id, :file_name, :mime, :size, :status, :progress, :bytes_done,
                :attempts, :max_attempts, :available_at, :created_at, :updated_at
             )
             ON CONFLICT(job_id) DO UPDATE SET
                user_id = excluded.user_id,
                file_id = excluded.file_id,
                file_name = excluded.file_name,
                mime = excluded.mime,
                size = excluded.size,
                status = excluded.status,
                progress = excluded.progress,
                bytes_done = excluded.bytes_done,
                attempts = excluded.attempts,
                available_at = excluded.available_at,
                heartbeat_at = NULL,
                error = NULL,
                finished_at = NULL,
                updated_at = excluded.updated_at'
        );
        $stmt->execute($row);
        return $this->getDownload($jobId) ?? $row;
    }

    public function claimDownload(): ?array
    {
        $pdo = $this->pdo();
        $now = time();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $pdo->prepare(
                "SELECT * FROM download_requests WHERE status = 'queued' AND available_at <= ? ORDER BY created_at ASC LIMIT 1"
            );
            $stmt->execute([$now]);
            $row = $stmt->fetch();
            if ($row === false) {
                $pdo->exec('COMMIT');
                return null;
            }
            $upd = $pdo->prepare(
                "UPDATE download_requests SET status = 'downloading', attempts = attempts + 1,
                 heartbeat_at = ?, updated_at = ?, error = NULL WHERE job_id = ? AND status = 'queued'"
            );
            $upd->execute([$now, $now, (int) $row['job_id']]);
            if ($upd->rowCount() !== 1) {
                $pdo->exec('ROLLBACK');
                return null;
            }
            $pdo->exec('COMMIT');
            return $this->getDownload((int) $row['job_id']);
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /** @param array<string,mixed> $fields */
    public function updateDownload(int $jobId, array $fields): bool
    {
        $allowed = ['status', 'file_name', 'mime', 'size', 'progress', 'bytes_done', 'attempts', 'available_at', 'heartbeat_at', 'error', 'finished_at'];
        $sets = [];
        $args = [];
        foreach ($fields as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            $sets[] = "{$key} = ?";
            $args[] = $value;
        }
        if ($sets === []) {
            return false;
        }
        $sets[] = 'updated_at = ?';
        $args[] = time();
        $args[] = $jobId;
        $stmt = $this->pdo()->prepare('UPDATE download_requests SET ' . implode(', ', $sets) . ' WHERE job_id = ?');
        $stmt->execute($args);
        return $stmt->rowCount() > 0;
    }

    public function downloadProgress(int $jobId, int $bytesDone, int $totalBytes, float $progress): void
    {
        $now = time();
        $stmt = $this->pdo()->prepare(
            "UPDATE download_requests SET bytes_done = ?, size = CASE WHEN ? > 0 THEN ? ELSE size END,
             progress = ?, heartbeat_at = ?, updated_at = ? WHERE job_id = ? AND status = 'downloading'"
        );
        $stmt->execute([
            max(0, $bytesDone),
            max(0, $totalBytes),
            max(0, $totalBytes),
            max(0.0, min(100.0, $progress)),
            $now,
            $now,
            $jobId,
        ]);
    }

    /** @return 'queued'|'failed' */
    public function failDownload(int $jobId, string $error, bool $retryable = true): string
    {
        $row = $this->getDownload($jobId);
        if ($row === null) {
            return 'failed';
        }
        $now = time();
        $error = mb_substr(trim($error), 0, 4000);
        $attempts = (int) $row['attempts'];
        $maxAttempts = max(1, (int) $row['max_attempts']);
        if ($retryable && $attempts < $maxAttempts) {
            $delay = min(300, 10 * (2 ** max(0, $attempts - 1)));
            $this->updateDownload($jobId, [
                'status' => 'queued',
                'error' => $error,
                'progress' => 0,
                'bytes_done' => 0,
                'heartbeat_at' => null,
                'available_at' => $now + $delay,
                'finished_at' => null,
            ]);
            return 'queued';
        }
        $this->updateDownload($jobId, [
            'status' => 'failed',
            'error' => $error,
            'heartbeat_at' => null,
            'available_at' => $now,
            'finished_at' => $now,
        ]);
        return 'failed';
    }

    public function recoverStaleDownloads(int $olderThanSeconds = 300): int
    {
        $cutoff = time() - max(30, $olderThanSeconds);
        $stmt = $this->pdo()->prepare(
            "SELECT * FROM download_requests WHERE status = 'downloading'
             AND (heartbeat_at IS NULL OR heartbeat_at < ?)"
        );
        $stmt->execute([$cutoff]);
        $count = 0;
        foreach ($stmt->fetchAll() as $row) {
            $jobId = (int) $row['job_id'];
            if ((int) $row['attempts'] >= max(1, (int) $row['max_attempts'])) {
                $this->failDownload($jobId, 'Worker stopped during download (stale request)', false);
            } else {
                $this->updateDownload($jobId, [
                    'status' => 'queued',
                    'error' => 'Recovered stale download after worker restart',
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

    /** @return list<array<string,mixed>> Ready/failed requests untouched since the cutoff. */
    public function staleDownloads(int $cutoffTs): array
    {
        $stmt = $this->pdo()->prepare(
            "SELECT * FROM download_requests WHERE status IN ('ready','failed') AND updated_at < ?"
        );
        $stmt->execute([$cutoffTs]);
        return $stmt->fetchAll();
    }

    /** @return list<array<string,mixed>> Requests whose job no longer exists. */
    public function orphanDownloads(): array
    {
        return $this->pdo()->query(
            'SELECT d.* FROM download_requests d LEFT JOIN jobs j ON j.id = d.job_id WHERE j.id IS NULL'
        )->fetchAll();
    }

    public function deleteDownload(int $jobId): void
    {
        $stmt = $this->pdo()->prepare('DELETE FROM download_requests WHERE job_id = ?');
        $stmt->execute([$jobId]);
    }

    /** @return array<string,mixed>|null */
    public function publicDownload(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        return [
            'job_id' => (int) $row['job_id'],
            'status' => (string) $row['status'],
            'ready' => (string) $row['status'] === 'ready',
            'file_name' => (string) ($row['file_name'] ?? ''),
            'mime' => $row['mime'] ?? null,
            'size' => (int) ($row['size'] ?? 0),
            'bytes_done' => (int) ($row['bytes_done'] ?? 0),
            'progress' => round((float) ($row['progress'] ?? 0), 2),
            'error' => $row['error'] ?? null,
            'updated_at' => (int) ($row['updated_at'] ?? 0),
            'finished_at' => $row['finished_at'] !== null ? (int) $row['finished_at'] : null,
        ];
    }

    // ------------------------------------------------------------------
    // Channel browse snapshots for the owner Repost page. The worker
    // fills posts_json with media posts (including Bot API file_ids);
    // the web UI only ever re-posts posts found in a stored snapshot.
    // ------------------------------------------------------------------

    public function getRepostBrowse(string $peerId): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM repost_browses WHERE peer_id = ?');
        $stmt->execute([$peerId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function listRepostBrowses(): array
    {
        $rows = $this->pdo()->query('SELECT * FROM repost_browses ORDER BY title COLLATE NOCASE')->fetchAll();
        return is_array($rows) ? $rows : [];
    }

    /**
     * Queue (or re-queue) a browse of one channel. A browse already in
     * flight is left alone; a ready/failed snapshot is refreshed.
     *
     * @return array<string,mixed>
     */
    public function requestRepostBrowse(
        string $peerId,
        string $title = '',
        ?string $username = null,
        bool $preservePosts = false,
        string $mode = 'replace'
    ): array {
        $now = time();
        $existing = $this->getRepostBrowse($peerId);
        if ($existing !== null && (string) $existing['status'] === 'fetching') {
            return $existing;
        }
        // A bulk duplicate scan keeps the last snapshot in place until the
        // worker replaces it, so previously found groups stay visible while
        // the other channels are still refreshing.
        $postsJson = $preservePosts && $existing !== null
            ? (string) ($existing['posts_json'] ?? '[]')
            : '[]';
        $hasMore = $preservePosts && $existing !== null
            ? (int) ($existing['has_more'] ?? 1)
            : 1;
        $stmt = $this->pdo()->prepare(
            'INSERT INTO repost_browses (peer_id, title, username, status, posts_json, error, created_at, updated_at, mode, next_before_id, has_more)
             VALUES (:peer_id, :title, :username, :status, :posts_json, NULL, :created_at, :updated_at, :mode, NULL, :has_more)
             ON CONFLICT(peer_id) DO UPDATE SET
                title = excluded.title,
                username = excluded.username,
                status = excluded.status,
                posts_json = excluded.posts_json,
                error = NULL,
                updated_at = excluded.updated_at,
                mode = excluded.mode,
                next_before_id = NULL,
                has_more = excluded.has_more'
        );
        $stmt->execute([
            ':peer_id' => $peerId,
            ':title' => $title,
            ':username' => $username,
            ':status' => 'queued',
            ':posts_json' => $postsJson,
            ':created_at' => $now,
            ':updated_at' => $now,
            ':mode' => $mode,
            ':has_more' => $hasMore,
        ]);
        return $this->getRepostBrowse($peerId) ?? [];
    }

    /**
     * Queue loading the next older batch of posts ("Load more"). The
     * already-loaded posts and the scan cursor are kept; the worker
     * appends below next_before_id. Returns null when there is no
     * ready snapshot with older posts left to load.
     *
     * @return array<string,mixed>|null
     */
    public function requestRepostBrowseMore(string $peerId): ?array
    {
        $existing = $this->getRepostBrowse($peerId);
        if ($existing === null) {
            return null;
        }
        $status = (string) $existing['status'];
        if ($status === 'queued' || $status === 'fetching') {
            return $existing;
        }
        if ($status !== 'ready' || (int) ($existing['has_more'] ?? 1) !== 1) {
            return null;
        }
        $stmt = $this->pdo()->prepare(
            "UPDATE repost_browses SET status = 'queued', mode = 'append', error = NULL, updated_at = ? WHERE peer_id = ?"
        );
        $stmt->execute([time(), $peerId]);
        return $this->getRepostBrowse($peerId);
    }

    public function claimRepostBrowse(): ?array
    {
        $pdo = $this->pdo();
        $now = time();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $pdo->prepare(
                "SELECT * FROM repost_browses WHERE status = 'queued' ORDER BY created_at ASC LIMIT 1"
            );
            $stmt->execute();
            $row = $stmt->fetch();
            if ($row === false) {
                $pdo->exec('COMMIT');
                return null;
            }
            $upd = $pdo->prepare(
                "UPDATE repost_browses SET status = 'fetching', updated_at = ? WHERE peer_id = ? AND status = 'queued'"
            );
            $upd->execute([$now, (string) $row['peer_id']]);
            if ($upd->rowCount() !== 1) {
                $pdo->exec('ROLLBACK');
                return null;
            }
            $pdo->exec('COMMIT');
            return $this->getRepostBrowse((string) $row['peer_id']);
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /**
     * Store a finished browse. In append/full-scan mode the new (older)
     * posts are merged after the already-loaded ones, de-duplicated by
     * message_id, and the scan cursor/has_more advance. A full scan keeps
     * the browse queued until the channel start is reached; a one-shot
     * browse marks the snapshot ready.
     *
     * @param list<array<string,mixed>> $posts
     */
    public function completeRepostBrowse(
        string $peerId,
        array $posts,
        int $nextBeforeId = 0,
        bool $hasMore = true,
        bool $continue = false
    ): void {
        $existing = $this->getRepostBrowse($peerId);
        $mode = $existing !== null ? (string) ($existing['mode'] ?? 'replace') : 'replace';
        $hasCursor = $existing !== null
            && isset($existing['next_before_id'])
            && (int) $existing['next_before_id'] > 0;
        // Merge only for continuation pages (append/load-more or a full scan
        // after its first page). A fresh full scan starts from the top with
        // no cursor and must replace the old snapshot so deleted posts do
        // not survive forever.
        if ($existing !== null && in_array($mode, ['append', 'full'], true) && ($mode === 'append' || $hasCursor)) {
            $loaded = json_decode((string) ($existing['posts_json'] ?? '[]'), true);
            $merged = [];
            $seen = [];
            foreach (array_merge(is_array($loaded) ? $loaded : [], $posts) as $post) {
                if (!is_array($post)) {
                    continue;
                }
                $mid = (int) ($post['message_id'] ?? 0);
                if ($mid > 0) {
                    if (isset($seen[$mid])) {
                        continue;
                    }
                    $seen[$mid] = true;
                }
                $merged[] = $post;
            }
            $posts = $merged;
        }
        $stmt = $this->pdo()->prepare(
            "UPDATE repost_browses SET status = ?, posts_json = ?, error = NULL, mode = ?,
             next_before_id = ?, has_more = ?, updated_at = ? WHERE peer_id = ?"
        );
        $stmt->execute([
            $continue ? 'queued' : 'ready',
            json_encode(array_values($posts), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            $continue ? 'full' : 'replace',
            $nextBeforeId > 0 ? $nextBeforeId : null,
            $hasMore ? 1 : 0,
            time(),
            $peerId,
        ]);
    }

    public function failRepostBrowse(string $peerId, string $error): void
    {
        // A failed append/full scan must not wipe the posts already loaded:
        // keep the snapshot ready (with the error noted) so the user can
        // retry Load more or run another full scan.
        $existing = $this->getRepostBrowse($peerId);
        $mode = $existing !== null ? (string) ($existing['mode'] ?? 'replace') : 'replace';
        if ($existing !== null && in_array($mode, ['append', 'full'], true)) {
            $stmt = $this->pdo()->prepare(
                "UPDATE repost_browses SET status = 'ready', mode = 'replace', error = ?, updated_at = ? WHERE peer_id = ?"
            );
            $stmt->execute([mb_substr(trim($error), 0, 2000), time(), $peerId]);
            return;
        }
        $stmt = $this->pdo()->prepare(
            "UPDATE repost_browses SET status = 'failed', posts_json = '[]', error = ?, updated_at = ? WHERE peer_id = ?"
        );
        $stmt->execute([mb_substr(trim($error), 0, 2000), time(), $peerId]);
    }

    public function recoverStaleRepostBrowses(int $olderThanSeconds = 180): int
    {
        $stmt = $this->pdo()->prepare(
            "UPDATE repost_browses SET status = 'queued', updated_at = ? WHERE status = 'fetching' AND updated_at < ?"
        );
        $stmt->execute([time(), time() - max(30, $olderThanSeconds)]);
        return $stmt->rowCount();
    }

    /** @return array<string,mixed>|null */
    public function publicRepostBrowse(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $posts = json_decode((string) ($row['posts_json'] ?? '[]'), true);
        return [
            'peer_id' => (string) $row['peer_id'],
            'title' => (string) ($row['title'] ?? ''),
            'username' => $row['username'] ?? null,
            'status' => (string) $row['status'],
            'posts' => is_array($posts) ? $posts : [],
            'has_more' => (int) ($row['has_more'] ?? 1) === 1,
            'next_before_id' => isset($row['next_before_id']) && $row['next_before_id'] !== null
                ? (int) $row['next_before_id']
                : null,
            'error' => $row['error'] ?? null,
            'updated_at' => (int) ($row['updated_at'] ?? 0),
        ];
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
            'download_state' => $this->downloadState((int) $job['id']),
            'started_at' => $job['started_at'] !== null ? (int) $job['started_at'] : null,
            'finished_at' => $job['finished_at'] !== null ? (int) $job['finished_at'] : null,
            'source' => in_array($job['source_type'], ['url', 'ytdlp', 'youtube'], true) ? (string) $job['source_ref'] : null,
        ];
        return $out;
    }

    private function downloadState(int $jobId): ?string
    {
        try {
            $stmt = $this->pdo()->prepare('SELECT status FROM download_requests WHERE job_id = ?');
            $stmt->execute([$jobId]);
            $status = $stmt->fetchColumn();
            return $status === false ? null : (string) $status;
        } catch (\Throwable) {
            return null;
        }
    }
}
