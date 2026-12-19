<?php declare(strict_types=1);

namespace TgApp\Bot;

use Amp\DeferredCancellation;
use TgApp\Config;
use TgApp\Queue;
use TgApp\Util;

/**
 * Stages a finished job's file from Telegram onto local disk so the web
 * UI can serve it as a browser download.
 *
 * Large files (the uploader accepts up to 2 GB) cannot go through the
 * Bot API `getFile` download (20 MB cap), so the download runs here in
 * the worker over the bot's MTProto session, exactly like uploads.
 * The staged file lives at pathFor() until the web UI has served it
 * once or the 24h cleanup removes it.
 */
final class DownloadService
{
    public const TTL_SECONDS = 86400;

    public function __construct(
        private readonly object $api,
        private readonly Config $config,
        private readonly Queue $queue,
    ) {
    }

    public static function pathFor(Config $config, int $jobId): string
    {
        return rtrim($config->downloadDir, '/') . '/job-' . $jobId . '.bin';
    }

    /**
     * @param array<string,mixed> $request Claimed download_requests row.
     */
    public function process(array $request): void
    {
        $jobId = (int) $request['job_id'];
        $job = $this->queue->get($jobId);
        if ($job === null) {
            $this->queue->deleteDownload($jobId);
            return;
        }

        $path = self::pathFor($this->config, $jobId);
        $expectedSize = (int) ($request['size'] ?? 0);
        $existingBytes = is_file($path) ? (int) @filesize($path) : 0;
        $this->queue->updateDownload($jobId, [
            'status' => 'downloading',
            'progress' => $expectedSize > 0 ? round($existingBytes * 100 / $expectedSize, 2) : 0,
            'bytes_done' => $existingBytes,
            'heartbeat_at' => time(),
            'error' => null,
        ]);

        $deferred = new DeferredCancellation();
        $lastUi = 0.0;

        try {
            $source = $this->resolveSource($request, $job);
            $callback = function (float $percent, float $speed, float $time) use ($jobId, $expectedSize, $deferred, &$lastUi): void {
                $row = $this->queue->getDownload($jobId);
                if ($row === null || (string) $row['status'] !== 'downloading') {
                    $deferred->cancel(new \RuntimeException('Download request removed'));
                    return;
                }
                $now = microtime(true);
                if ($now - $lastUi < 1.0 && $percent < 100) {
                    return;
                }
                $lastUi = $now;
                $bytes = (int) round($expectedSize * max(0.0, min(100.0, $percent)) / 100);
                $this->queue->downloadProgress($jobId, $bytes, $expectedSize, $percent);
            };

            // downloadToFile() resumes from the size of an existing
            // partial file, so a retried attempt continues where the
            // previous one stopped.
            $this->api->downloadToFile($source, $path, $callback, $deferred->getCancellation());

            $actualSize = is_file($path) ? (int) @filesize($path) : 0;
            if ($actualSize <= 0) {
                throw new \RuntimeException('Download produced an empty file');
            }
            if ($expectedSize > 0 && $actualSize < $expectedSize) {
                throw new \RuntimeException("Incomplete download ({$actualSize} of {$expectedSize} bytes)");
            }

            $this->queue->updateDownload($jobId, [
                'status' => 'ready',
                'progress' => 100,
                'bytes_done' => $actualSize,
                'size' => $actualSize,
                'heartbeat_at' => null,
                'error' => null,
                'finished_at' => time(),
            ]);
            $this->log("download for job #{$jobId} ready ({$actualSize} bytes)");
        } catch (\Throwable $e) {
            $status = $this->queue->failDownload($jobId, $e->getMessage());
            $this->log("download for job #{$jobId} failed ({$status}): " . $e->getMessage());
            // The partial staged file is kept so a retry resumes it; it
            // is removed by cleanupStale() once the request expires.
        }
    }

    /**
     * Remove expired ready/failed requests, orphaned requests (job
     * gone) and stray staged files without a request row.
     */
    public function cleanupStale(): void
    {
        $cutoff = time() - self::TTL_SECONDS;
        $rows = [];
        foreach (array_merge($this->queue->staleDownloads($cutoff), $this->queue->orphanDownloads()) as $row) {
            $rows[(int) $row['job_id']] = $row;
        }
        $now = time();
        foreach ($rows as $jobId => $row) {
            // Do not pull the rug from under a download still running.
            if ((string) $row['status'] === 'downloading'
                && $row['heartbeat_at'] !== null
                && (int) $row['heartbeat_at'] > $now - 300) {
                continue;
            }
            $path = self::pathFor($this->config, $jobId);
            if (is_file($path)) {
                @unlink($path);
            }
            $this->queue->deleteDownload($jobId);
        }

        foreach (glob(rtrim($this->config->downloadDir, '/') . '/job-*.bin') ?: [] as $file) {
            if (!preg_match('/^job-(\d+)\.bin$/', basename($file), $m)) {
                continue;
            }
            if ($this->queue->getDownload((int) $m[1]) !== null) {
                continue;
            }
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $now - 3600) {
                @unlink($file);
            }
        }
    }

    /**
     * Pick what downloadToFile() should fetch: preferably the original
     * posted message (fresh file reference, full attributes), falling
     * back to a document built from the pinned Bot API file_id.
     *
     * @param array<string,mixed> $request
     * @param array<string,mixed> $job
     */
    private function resolveSource(array $request, array $job): mixed
    {
        $message = $this->fetchMessageSource($job);
        if ($message !== null) {
            return $message;
        }
        return $this->documentSource($request, $job);
    }

    /**
     * Fetch the message the job was delivered as (first target), if it
     * is still available, and return it when it carries media.
     *
     * @param array<string,mixed> $job
     * @return array<string,mixed>|null
     */
    private function fetchMessageSource(array $job): ?array
    {
        $messageId = (int) ($job['message_id'] ?? 0);
        $peers = preg_split('/[\s,;]+/', (string) ($job['resolved_peer'] ?? '')) ?: [];
        $peer = '';
        foreach ($peers as $candidate) {
            $candidate = trim($candidate);
            if ($candidate !== '') {
                $peer = $candidate;
                break;
            }
        }
        if ($messageId <= 0 || $peer === '') {
            return null;
        }

        try {
            // MadelineProto namespace calls require named arguments.
            $result = str_starts_with($peer, '-100')
                ? $this->api->channels->getMessages(channel: $peer, id: [$messageId])
                : $this->api->messages->getMessages(id: [['_' => 'inputMessageID', 'id' => $messageId]]);
        } catch (\Throwable $e) {
            $this->log('message lookup for download failed: ' . $e->getMessage());
            return null;
        }

        foreach (($result['messages'] ?? []) as $message) {
            if (!is_array($message) || (int) ($message['id'] ?? 0) !== $messageId) {
                continue;
            }
            $media = $message['media'] ?? null;
            if (is_array($media) && isset($media['_']) && ($media['_'] ?? '') !== 'messageMediaEmpty') {
                return $message;
            }
        }
        return null;
    }

    /**
     * Build a document array from the pinned Bot API file_id plus the
     * job's known name/size/mime. A bare file_id string carries no size,
     * which the download logic needs to request the right byte ranges.
     *
     * @param array<string,mixed> $request
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    private function documentSource(array $request, array $job): array
    {
        $fileId = (string) ($request['file_id'] ?? $job['file_id'] ?? '');
        try {
            $decoded = \danog\Decoder\FileId::fromBotAPI($fileId);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Stored file_id cannot be decoded: ' . $e->getMessage(), 0, $e);
        }
        if ($decoded->id === null) {
            throw new \RuntimeException('This file_id type cannot be downloaded from the stored reference');
        }

        $name = Util::safeFilename(
            (string) (($request['file_name'] ?? '') !== '' ? $request['file_name'] : ($job['file_name'] ?? '')),
            'file',
        );
        $mime = (string) ($request['mime'] ?? $job['mime'] ?? '') ?: 'application/octet-stream';

        return [
            '_' => 'document',
            'id' => $decoded->id,
            'access_hash' => $decoded->accessHash,
            'file_reference' => $decoded->fileReference ?? '',
            'dc_id' => $decoded->dcId,
            'mime_type' => $mime,
            'size' => (int) ($request['size'] ?? 0),
            'attributes' => [
                ['_' => 'documentAttributeFilename', 'file_name' => $name],
            ],
        ];
    }

    private function log(string $message): void
    {
        $line = '[' . date('c') . '] ' . $message . "\n";
        @file_put_contents($this->config->logDir . '/worker.log', $line, FILE_APPEND | LOCK_EX);
        @chmod($this->config->logDir . '/worker.log', 0600);
    }
}
