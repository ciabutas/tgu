<?php declare(strict_types=1);

namespace TgApp\Bot;

use Amp\DeferredCancellation;
use danog\MadelineProto\EventHandler\Message;
use danog\MadelineProto\LocalFile;
use danog\MadelineProto\ParseMode;
use TgApp\Config;
use TgApp\MediaProbe;
use TgApp\Queue;
use TgApp\SourceResolver;
use TgApp\Util;
use TgApp\VideoSplitter;

final class UploadService
{
    public function __construct(
        private readonly object $api,
        private readonly Config $config,
        private readonly Queue $queue,
        private readonly SourceResolver $resolver,
        private readonly MediaProbe $probe,
        private readonly VideoSplitter $splitter,
    ) {
    }

    /**
     * @param array<string,mixed> $job
     */
    public function process(array $job): void
    {
        $id = (int) $job['id'];
        $target = trim((string) $job['target_peer']);
        if ($target === '') {
            $target = $this->config->defaultTarget;
        }

        $cleanup = [];
        $success = false;
        $terminal = false;

        try {
            $targets = $this->targetList($target);
            if ($targets === []) {
                throw new \RuntimeException('No target configured. Use /target <@channel|chat_id> in the bot or set DEFAULT_TARGET in .env.');
            }

            $resolvedTargets = [];
            foreach ($targets as $label) {
                $resolvedTargets[] = [
                    'label' => $label,
                    'peer' => $this->resolveTarget($label),
                ];
            }
            $targetLabel = implode(', ', $targets);
            $resolvedLabel = implode(', ', array_map(static fn (array $t): string => (string) $t['peer'], $resolvedTargets));
            $this->queue->update($id, [
                'target_peer' => $targetLabel,
                'resolved_peer' => $resolvedLabel,
            ]);
            $job['target_peer'] = $targetLabel;

            $meta = [];
            if (($job['source_meta'] ?? '') !== '' && $job['source_meta'] !== null) {
                $decoded = json_decode((string) $job['source_meta'], true);
                if (is_array($decoded)) {
                    $meta = $decoded;
                }
            }

            $results = [];
            $errors = [];
            $note = null;
            if ($job['source_type'] === 'telegram') {
                foreach ($resolvedTargets as $resolvedTarget) {
                    try {
                        $results[] = $this->processTelegramMedia($job, $meta, $resolvedTarget['peer']);
                    } catch (\Throwable $e) {
                        $errors[] = $resolvedTarget['label'] . ': ' . $e->getMessage();
                    }
                }
            } else {
                $prepared = $this->prepareLocalSource($job, $cleanup, $meta);
                $note = $prepared['note'] ?? null;
                $parts = $prepared['parts'] ?? [$prepared];
                $delivered = 0;
                foreach ($resolvedTargets as $resolvedTarget) {
                    $targetOk = true;
                    foreach ($parts as $part) {
                        try {
                            $results[] = $this->sendPrepared($job, $part, $resolvedTarget['peer']);
                        } catch (\Throwable $e) {
                            $targetOk = false;
                            $errors[] = $resolvedTarget['label'] . ' part ' . (int) ($part['part_index'] ?? 1) . ': ' . $e->getMessage();
                        }
                    }
                    if ($targetOk) {
                        $delivered++;
                    }
                }
                if ($job['source_type'] === 'reupload' && $results !== []) {
                    $this->deleteOriginalPost($meta);
                }
            }

            if ($errors !== []) {
                $delivered ??= count($results) > 0 ? 1 : 0;
                $partial = $delivered > 0 ? 'Delivered to ' . $delivered . ' of ' . count($resolvedTargets) . ' targets. ' : '';
                $this->queue->update($id, ['note' => $note]);
                throw new \RuntimeException($partial . implode('; ', $errors));
            }

            $result = $results[0];
            if (count($parts ?? []) > 1) {
                $ids = [];
                foreach ($results as $sent) {
                    $ids[] = '#' . (int) ($sent['message_id'] ?? 0);
                }
                $note = trim((string) ($note ?? '') . ' (messages ' . implode(', ', $ids) . ')', '; ');
            }
            if (($delivered ?? 0) > 1) {
                $note = trim((string) ($note ?? '') . '; sent to ' . $delivered . ' targets', '; ');
            }
            if ($note !== null && $note !== '') {
                $result['note'] = $note;
            }
            $this->queue->complete($id, $result);
            $success = true;
            $this->notifyDone($job, $result);
            $this->log("job #{$id} complete -> {$targetLabel} (message {$result['message_id']})");
        } catch (\Throwable $e) {
            $status = $this->queue->fail($id, $e->getMessage());
            $terminal = in_array($status, ['failed', 'canceled'], true);
            $this->log("job #{$id} failed ({$status}): " . $e->getMessage());
            $this->notifyFailure($job, $e);
            if (!$terminal && $job['source_type'] === 'web') {
                // Keep the assembled web upload for the automatic retry.
                $cleanup = [];
            }
        } finally {
            if ($success || $terminal) {
                $this->cleanupFiles($cleanup);
            }
        }
    }

    private function resolveTarget(string $target): string|int
    {
        try {
            $info = $this->api->getInfo($target);
        } catch (\Throwable $e) {
            throw new \RuntimeException("Cannot resolve target '{$target}': " . $e->getMessage(), 0, $e);
        }
        if (is_array($info)) {
            if (isset($info['bot_api_id'])) {
                return $info['bot_api_id'];
            }
            if (isset($info['id'])) {
                return $info['id'];
            }
            if (isset($info['channel_id'])) {
                return $info['channel_id'];
            }
            if (isset($info['user_id'])) {
                return $info['user_id'];
            }
        }
        if (is_int($info) || is_string($info)) {
            return $info;
        }
        return $target;
    }

    /** @return list<string> */
    private function targetList(string $raw): array
    {
        $parts = preg_split('/[\s,;]+/', trim($raw)) ?: [];
        $unique = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $unique[strtolower($part)] ??= $part;
        }
        return array_values($unique);
    }

    /**
     * Keep the original caption but always leave room for the part label so
     * it survives Telegram's 1024-character caption limit.
     */
    private function partCaption(string $base, string $label): string
    {
        $base = trim($base);
        if ($base === '') {
            return $label;
        }
        $room = 1024 - mb_strlen($label) - 2;
        return mb_substr($base, 0, max(0, $room)) . "\n\n" . $label;
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $meta
     * @return array<string,mixed>
     */
    private function processTelegramMedia(array $job, array $meta, string|int $target): array
    {
        $id = (int) $job['id'];
        $fileId = (string) ($meta['file_id'] ?? $job['source_ref']);
        $size = (int) ($meta['size'] ?? $job['file_size'] ?? 0);
        $name = Util::safeFilename((string) ($meta['name'] ?? $job['file_name'] ?? 'video.mp4'), 'video.mp4');
        $mime = (string) ($meta['mime'] ?? $job['mime'] ?? 'video/mp4');
        $protected = (bool) ($meta['protected'] ?? false);
        $duration = isset($meta['duration']) ? (int) round((float) $meta['duration']) : null;
        $width = isset($meta['width']) ? (int) $meta['width'] : null;
        $height = isset($meta['height']) ? (int) $meta['height'] : null;
        $kind = (string) ($job['kind'] !== 'auto' ? $job['kind'] : ($meta['kind'] ?? 'video'));

        if ($fileId === '' || $size <= 0) {
            throw new \RuntimeException('Telegram media reference is incomplete (missing file_id or size)');
        }
        if ($size > $this->config->maxFileBytes) {
            throw new \RuntimeException('File exceeds the configured maximum of ' . Util::formatBytes($this->config->maxFileBytes));
        }

        $this->queue->update($id, [
            'status' => 'uploading',
            'kind' => $kind,
            'file_name' => $name,
            'file_size' => $size,
            'total_bytes' => $size,
            'mime' => $mime,
            'duration' => $duration,
            'width' => $width,
            'height' => $height,
            'progress' => 0,
            'bytes_done' => 0,
        ]);

        $message = $this->sendTelegramFileId(
            target: $target,
            fileId: $fileId,
            caption: (string) ($job['caption'] ?? ''),
            parseMode: (string) ($job['parse_mode'] ?? 'text'),
            protected: $protected,
        );

        return $this->resultFromMessage($message, $size);
    }

    /**
     * Re-send a file already stored on Telegram without downloading/re-uploading it.
     *
     * MadelineProto's high-level BotApiFileId path currently hands a raw file ID to
     * inputMediaDocument, which Telegram rejects with MEDIA_INVALID. Building the
     * inputDocument ourselves preserves the original document attributes and works
     * for video, GIF and document file IDs.
     */
    private function sendTelegramFileId(
        string|int $target,
        string $fileId,
        string $caption,
        string $parseMode,
        bool $protected,
    ): Message {
        $decoded = \danog\Decoder\FileId::fromBotAPI($fileId);
        $media = [
            '_' => 'inputMediaDocument',
            'id' => [
                '_' => 'inputDocument',
                'id' => $decoded->id,
                'access_hash' => $decoded->accessHash,
                'file_reference' => $decoded->fileReference,
            ],
        ];

        $mode = match (strtolower($parseMode)) {
            'html' => ParseMode::HTML,
            'markdown', 'md' => ParseMode::MARKDOWN,
            default => ParseMode::TEXT,
        };

        $updates = $this->api->messages->sendMedia(
            peer: $target,
            media: $media,
            message: mb_substr($caption, 0, 1024),
            parse_mode: $mode,
            noforwards: $protected,
        );
        $message = $this->api->wrapMessage($this->api->extractMessage($updates));
        if (!$message instanceof Message) {
            throw new \RuntimeException('Telegram did not return the re-sent media message');
        }

        return $message;
    }

    /**
     * Resolve/download/probe a local, web, URL or yt-dlp source once.
     *
     * @param array<string,mixed> $job
     * @param list<string> $cleanup
     * @return array<string,mixed>
     */
    /**
     * @param array<string,mixed> $meta
     */
    private function prepareLocalSource(array $job, array &$cleanup, array $meta = []): array
    {
        $id = (int) $job['id'];
        $type = (string) $job['source_type'];
        $initialStatus = in_array($type, ['url', 'ytdlp', 'youtube'], true) ? 'downloading' : 'probing';
        $this->queue->update($id, ['status' => $initialStatus, 'progress' => 0, 'bytes_done' => 0, 'error' => null]);

        $lastProgress = 0.0;
        if ($type === 'reupload') {
            $source = $this->downloadOriginal($job, $meta, $cleanup);
        } else {
            $source = $this->resolver->resolve(
                $job,
                function (int $done, int $total, float $percent) use ($id, &$lastProgress): void {
                    $now = microtime(true);
                    if ($now - $lastProgress < 0.6 && $percent < 100) {
                        return;
                    }
                    $lastProgress = $now;
                    $this->queue->update($id, [
                        'status' => 'downloading',
                        'bytes_done' => $done,
                        'total_bytes' => $total,
                        'progress' => $percent,
                        'heartbeat_at' => time(),
                    ]);
                },
                fn (): bool => $this->queue->isCanceled($id),
            );
        }

        if ($source['cleanup']) {
            $cleanup[] = $source['path'];
        }

        $path = $source['path'];
        $name = $source['name'];
        $mime = $source['mime'];
        $size = (int) filesize($path);
        if ($size <= 0) {
            throw new \RuntimeException('Source file is empty');
        }
        $uploadLimit = $this->config->maxUploadBytes();
        if ($size > $uploadLimit && !$this->config->splitLarge) {
            throw new \RuntimeException('File exceeds the Telegram upload limit of ' . Util::formatBytes($uploadLimit));
        }

        $this->queue->update($id, [
            'status' => 'probing',
            'file_path' => $path,
            'file_name' => $name,
            'file_size' => $size,
            'total_bytes' => $size,
            'mime' => $mime,
            'progress' => 0,
            'bytes_done' => 0,
        ]);

        $probe = $this->probe->probe($path);
        $duration = $probe['duration'] > 0 ? (int) round((float) $probe['duration']) : null;
        $width = (int) ($probe['width'] ?? 0) ?: null;
        $height = (int) ($probe['height'] ?? 0) ?: null;
        $requestedKind = strtolower((string) ($job['kind'] ?: 'auto'));
        $kind = $requestedKind;
        $note = null;
        $isAudioOnly = (($probe['ok'] && !empty($probe['has_audio']) && empty($probe['has_video']))
            || str_starts_with(strtolower($mime), 'audio/'));
        if ($kind === 'auto') {
            if ($probe['ok'] && $probe['has_video']) {
                $kind = 'video';
            } elseif ($isAudioOnly) {
                $kind = 'audio';
            } else {
                $kind = 'document';
            }
        } elseif ($kind === 'audio' && !$isAudioOnly) {
            $kind = 'document';
            $note = 'Sent as document: no audio-only stream found';
        }
        $transcodeAllowed = $this->config->autoTranscode || $requestedKind === 'video';

        $compatible = (bool) ($probe['compatible'] ?? false);
        if ($kind === 'video' && !$compatible && $probe['ok']) {
            if ($this->config->autoRemux && $probe['can_remux']) {
                $out = $this->config->tmpDir . '/job-' . $id . '-remux.mp4';
                $this->queue->update($id, ['status' => 'probing', 'progress' => 0]);
                if ($this->probe->remux($path, $out)) {
                    $path = $out;
                    $name = preg_replace('/\.[A-Za-z0-9]+$/', '', $name) . '.mp4';
                    $mime = 'video/mp4';
                    $size = (int) filesize($out);
                    $compatible = true;
                    $note = 'Remuxed to MP4 for Telegram playback';
                    $cleanup[] = $out;
                    $this->queue->update($id, [
                        'file_path' => $path,
                        'file_name' => $name,
                        'file_size' => $size,
                        'total_bytes' => $size,
                        'mime' => $mime,
                    ]);
                } else {
                    @unlink($out);
                }
            }
            if (!$compatible && $transcodeAllowed) {
                $out = $this->config->tmpDir . '/job-' . $id . '-transcode.mp4';
                $this->queue->update($id, ['status' => 'probing', 'progress' => 0]);
                if ($this->probe->transcode($path, $out)) {
                    $path = $out;
                    $name = preg_replace('/\.[A-Za-z0-9]+$/', '', $name) . '.mp4';
                    $mime = 'video/mp4';
                    $size = (int) filesize($out);
                    $compatible = true;
                    $note = 'Transcoded to H.264/AAC for Telegram playback';
                    $cleanup[] = $out;
                    $this->queue->update($id, [
                        'file_path' => $path,
                        'file_name' => $name,
                        'file_size' => $size,
                        'total_bytes' => $size,
                        'mime' => $mime,
                    ]);
                } else {
                    @unlink($out);
                }
            }
            if (!$compatible) {
                $kind = 'document';
                $note = 'Sent as document: ' . $probe['reason'];
                $note .= $transcodeAllowed
                    ? ' (transcode failed)'
                    : '. Set AUTO_TRANSCODE=true to convert incompatible videos.';
                $this->log("job #{$id}: falling back to document ({$probe['reason']})");
            }
        } elseif ($kind === 'video' && !$probe['ok']) {
            $kind = 'document';
            $note = 'Sent as document: ffprobe could not read this file';
            $this->log("job #{$id}: ffprobe unavailable/failed, sending document");
        }

        if ($kind === 'gif' && !$compatible) {
            $kind = 'document';
            $note ??= 'Sent as document: ' . ($probe['reason'] ?? 'incompatible video');
        }

        if ($size > $uploadLimit
            && (!$this->config->splitLarge || $kind !== 'video' || !$this->probe->ffmpegAvailable())) {
            $hint = $kind === 'video' ? '' : '; automatic splitting applies to videos only';
            throw new \RuntimeException('File exceeds the Telegram upload limit of ' . Util::formatBytes($uploadLimit) . $hint);
        }

        $thumb = null;
        if ($kind === 'video' || $kind === 'gif') {
            $thumb = $this->probe->thumbnail($path, $this->config->tmpDir, (float) ($probe['duration'] ?? 0));
            if ($thumb !== null) {
                $cleanup[] = $thumb;
            }
        }

        $parts = [];
        if ($size > $uploadLimit) {
            $this->queue->update($id, [
                'status' => 'probing',
                'progress' => 0,
                'bytes_done' => 0,
                'note' => 'Splitting large video into uploadable parts',
            ]);
            $cutParts = $this->splitter->split(
                $path,
                (float) ($probe['duration'] ?? 0),
                $cleanup,
                fn (): bool => $this->queue->isCanceled($id),
                function (int $done, int $totalParts) use ($id): void {
                    $this->queue->update($id, [
                        'note' => "Splitting large video into uploadable parts ({$done}/{$totalParts})",
                    ]);
                },
                $uploadLimit,
            );
            $partCount = count($cutParts);
            $baseCaption = trim((string) ($job['caption'] ?? ''));
            $ext = strtolower($mime) === 'video/mp4' ? 'mp4' : (pathinfo($name, PATHINFO_EXTENSION) ?: 'mp4');
            $stem = preg_replace('/\.[A-Za-z0-9]+$/', '', $name) ?: $name;
            foreach ($cutParts as $i => $cut) {
                $number = $i + 1;
                $label = "Part {$number}/{$partCount}";
                $parts[] = [
                    'path' => $cut['path'],
                    'name' => $stem . '.part' . $number . 'of' . $partCount . '.' . $ext,
                    'mime' => $mime,
                    'size' => $cut['size'],
                    'kind' => $kind,
                    'duration' => (int) round($cut['duration']) ?: null,
                    'width' => $width,
                    'height' => $height,
                    'thumb' => $thumb,
                    'note' => $note,
                    'caption' => $this->partCaption($baseCaption, $label),
                    'part_index' => $number,
                    'part_count' => $partCount,
                ];
            }
            $note = trim((string) ($note ?? '') . '; split into ' . $partCount . ' parts', '; ');
            $this->log("job #{$id}: split into {$partCount} parts");
        }

        $this->queue->update($id, [
            'status' => 'uploading',
            'kind' => $kind,
            'file_path' => $path,
            'file_name' => $name,
            'file_size' => $size,
            'total_bytes' => $size,
            'mime' => $mime,
            'duration' => $duration,
            'width' => $width,
            'height' => $height,
            'thumb_path' => $thumb,
            'note' => $note,
            'progress' => 0,
            'bytes_done' => 0,
        ]);

        $prepared = [
            'path' => $path,
            'name' => $name,
            'mime' => $mime,
            'size' => $size,
            'kind' => $kind,
            'duration' => $duration,
            'width' => $width,
            'height' => $height,
            'thumb' => $thumb,
            'note' => $note,
        ];
        $prepared['parts'] = $parts !== []
            ? $parts
            : [$prepared + [
                'caption' => (string) ($job['caption'] ?? ''),
                'part_index' => 1,
                'part_count' => 1,
            ]];
        return $prepared;
    }

    /**
     * Download the original channel post's file (Repost page
     * Re-upload action) so it can be uploaded fresh — with a newly
     * generated thumbnail — through the normal local pipeline.
     *
     * @param array<string,mixed> $job
     * @param array<string,mixed> $meta
     * @return array{path:string,name:string,mime:string,cleanup:bool}
     */
    private function downloadOriginal(array $job, array $meta, array &$cleanup): array
    {
        $id = (int) $job['id'];
        $peer = trim((string) ($meta['peer_id'] ?? ''));
        $messageId = (int) ($meta['message_id'] ?? 0);
        if ($peer === '' || $messageId <= 0) {
            throw new \RuntimeException('Re-upload source post is missing its channel or message id');
        }

        // MadelineProto namespace calls require named arguments.
        $result = str_starts_with($peer, '-100')
            ? $this->api->channels->getMessages(channel: $peer, id: [$messageId])
            : $this->api->messages->getMessages(id: [['_' => 'inputMessageID', 'id' => $messageId]]);
        $raw = is_array($result) ? ($result['messages'][0] ?? null) : null;
        if (!is_array($raw) || ($raw['_'] ?? '') === 'messageEmpty' || !isset($raw['media'])) {
            throw new \RuntimeException("Original post #{$messageId} no longer exists or has no media");
        }

        $name = Util::safeFilename((string) ($meta['name'] ?? 'media'), 'media');
        $mime = (string) ($meta['mime'] ?? 'application/octet-stream');
        $total = max(1, (int) ($meta['size'] ?? $job['file_size'] ?? 0));
        $path = rtrim($this->config->tmpDir, '/') . '/job-' . $id . '-reupload-' . $name;
        $cleanup[] = $path;

        $this->queue->update($id, [
            'status' => 'downloading',
            'bytes_done' => 0,
            'total_bytes' => $total,
            'progress' => 0,
            'error' => null,
            'heartbeat_at' => time(),
        ]);
        $deferred = new DeferredCancellation();
        $lastUi = 0.0;
        $callback = function (float $percent, float $speed, float $time) use ($id, $total, $deferred, &$lastUi): void {
            if ($this->queue->isCanceled($id)) {
                $deferred->cancel(new \RuntimeException('Canceled by user'));
                return;
            }
            $now = microtime(true);
            if ($now - $lastUi < 1.0 && $percent < 100) {
                return;
            }
            $lastUi = $now;
            $this->queue->update($id, [
                'status' => 'downloading',
                'bytes_done' => (int) round($total * max(0.0, min(100.0, $percent)) / 100),
                'total_bytes' => $total,
                'progress' => $percent,
                'heartbeat_at' => time(),
            ]);
        };
        $this->api->downloadToFile($raw, $path, $callback, $deferred->getCancellation());
        if (!is_file($path) || (int) filesize($path) <= 0) {
            throw new \RuntimeException('Re-upload download produced an empty file');
        }

        return ['path' => $path, 'name' => $name, 'mime' => $mime, 'cleanup' => true];
    }

    /**
     * Best-effort removal of the original post after a successful
     * re-upload (the fresh copy replaces it in the channel).
     *
     * @param array<string,mixed> $meta
     */
    private function deleteOriginalPost(array $meta): void
    {
        $peer = trim((string) ($meta['peer_id'] ?? ''));
        $messageId = (int) ($meta['message_id'] ?? 0);
        if ($peer === '' || $messageId <= 0) {
            return;
        }
        try {
            // MadelineProto namespace calls require named arguments.
            if (str_starts_with($peer, '-100')) {
                $this->api->channels->deleteMessages(channel: $peer, id: [$messageId]);
            } else {
                $this->api->messages->deleteMessages(revoke: true, id: [$messageId]);
            }
            $this->log("re-upload: deleted original post #{$messageId} in {$peer}");
        } catch (\Throwable $e) {
            $this->log("re-upload: could not delete original post #{$messageId} in {$peer}: " . $e->getMessage());
        }
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $prepared
     * @return array<string,mixed>
     */
    private function sendPrepared(array $job, array $prepared, string|int $target): array
    {
        $index = max(1, (int) ($prepared['part_index'] ?? 1));
        $count = max(1, (int) ($prepared['part_count'] ?? 1));
        $message = $this->send(
            job: $job,
            target: $target,
            file: new LocalFile((string) $prepared['path']),
            thumbPath: $prepared['thumb'] !== null ? (string) $prepared['thumb'] : null,
            name: (string) $prepared['name'],
            mime: (string) $prepared['mime'],
            kind: (string) $prepared['kind'],
            duration: $prepared['duration'] !== null ? (int) $prepared['duration'] : null,
            width: $prepared['width'] !== null ? (int) $prepared['width'] : null,
            height: $prepared['height'] !== null ? (int) $prepared['height'] : null,
            totalBytes: (int) $prepared['size'],
            captionOverride: $prepared['caption'] ?? null,
            progressBase: ($index - 1) * 100 / $count,
            progressScale: 1 / $count,
        );

        return $this->resultFromMessage($message, (int) $prepared['size']) + [
            'file_path' => (string) $prepared['path'],
            'file_name' => (string) $prepared['name'],
            'file_size' => (int) $prepared['size'],
            'mime' => (string) $prepared['mime'],
            'duration' => $prepared['duration'],
            'width' => $prepared['width'],
            'height' => $prepared['height'],
            'note' => $prepared['note'],
        ];
    }

    /**
     * @param array<string,mixed> $job
     */
    private function send(
        array $job,
        string|int $target,
        LocalFile $file,
        ?string $thumbPath,
        string $name,
        string $mime,
        string $kind,
        ?int $duration,
        ?int $width,
        ?int $height,
        int $totalBytes,
        ?string $captionOverride = null,
        float $progressBase = 0.0,
        float $progressScale = 1.0,
    ): Message {
        $id = (int) $job['id'];
        $caption = mb_substr($captionOverride ?? (string) ($job['caption'] ?? ''), 0, 1024);
        $parseMode = match (strtolower((string) ($job['parse_mode'] ?? 'text'))) {
            'html' => ParseMode::HTML,
            'markdown', 'md' => ParseMode::MARKDOWN,
            default => ParseMode::TEXT,
        };
        $thumb = $thumbPath !== null ? new LocalFile($thumbPath) : null;
        $deferred = new DeferredCancellation();
        $lastUi = 0.0;
        $lastPercent = -1.0;

        $callback = function (float $percent, float $speed, float $time) use ($id, $job, $totalBytes, $progressBase, $progressScale, &$lastUi, &$lastPercent, $deferred): void {
            if ($this->queue->isCanceled($id)) {
                $deferred->cancel(new \RuntimeException('Canceled by user'));
                return;
            }
            $now = microtime(true);
            if ($now - $lastUi < 4.0 && $percent < 100 && abs($percent - $lastPercent) < 3.0) {
                return;
            }
            $lastUi = $now;
            $lastPercent = $percent;
            $bytes = (int) round($totalBytes * max(0.0, min(100.0, $percent)) / 100);
            $overall = max(0.0, min(100.0, $progressBase + $percent * $progressScale));
            $this->queue->progress($id, $bytes, $totalBytes, $overall);
            $this->notifyProgress($job, $overall, $speed, $bytes, $totalBytes);
        };

        $cancellation = $deferred->getCancellation();

        return match ($kind) {
            'audio' => $this->api->sendAudio(
                peer: $target,
                file: $file,
                thumb: $thumb,
                caption: $caption,
                parseMode: $parseMode,
                callback: $callback,
                fileName: $name,
                mimeType: $mime,
                duration: $duration,
                title: trim(pathinfo($name, PATHINFO_FILENAME)) !== '' ? pathinfo($name, PATHINFO_FILENAME) : null,
                cancellation: $cancellation,
            ),
            'document' => $this->api->sendDocument(
                peer: $target,
                file: $file,
                thumb: $thumb,
                caption: $caption,
                parseMode: $parseMode,
                callback: $callback,
                fileName: $name,
                mimeType: $mime,
                cancellation: $cancellation,
            ),
            'gif' => $this->api->sendGif(
                peer: $target,
                file: $file,
                thumb: $thumb,
                caption: $caption,
                parseMode: $parseMode,
                callback: $callback,
                fileName: $name,
                duration: $duration,
                width: $width,
                height: $height,
                cancellation: $cancellation,
            ),
            default => $this->api->sendVideo(
                peer: $target,
                file: $file,
                thumb: $thumb,
                caption: $caption,
                parseMode: $parseMode,
                callback: $callback,
                fileName: $name,
                mimeType: $mime,
                duration: $duration,
                width: $width,
                height: $height,
                supportsStreaming: true,
                cancellation: $cancellation,
            ),
        };
    }

    /** @return array<string,mixed> */
    private function resultFromMessage(Message $message, int $size): array
    {
        $media = $message->media;
        return [
            'message_id' => $message->id,
            'file_id' => $media?->botApiFileId,
            'file_unique_id' => $media?->botApiFileUniqueId,
            'file_size' => $media?->size ?: $size,
            'total_bytes' => $size,
            'mime' => $media?->mimeType,
            'bytes_done' => $size,
        ];
    }

    /** @param array<string,mixed> $job */
    private function notifyProgress(array $job, float $percent, float $speed, int $bytes, int $total): void
    {
        if ($this->isPublicNoticeChat($job)) {
            return;
        }
        $text = sprintf(
            "⏳ Job #%d uploading…\n%.1f%% · %s%s · %.1f Mbps",
            (int) $job['id'],
            $percent,
            Util::formatBytes($bytes),
            $total > 0 ? ' / ' . Util::formatBytes($total) : '',
            $speed,
        );
        $this->editNotice($job, $text);
    }

    /** @param array<string,mixed> $job */
    private function notifyDone(array $job, array $result): void
    {
        if ($this->isPublicNoticeChat($job)) {
            // Do not leave status/file_id chatter in a channel or group, and
            // remove the original /upload command post now that the uploaded
            // media is delivered.
            $this->deleteNotice($job);
            $this->deleteCommandMessage($job);
            return;
        }
        $lines = [
            "✅ Job #" . (int) $job['id'] . ' complete.',
            'Target: ' . ((string) $job['target_peer'] !== '' ? (string) $job['target_peer'] : $this->config->defaultTarget),
        ];
        if (!empty($result['file_id'])) {
            $lines[] = 'file_id: ' . $result['file_id'];
        }
        if (!empty($result['file_unique_id'])) {
            $lines[] = 'unique_id: ' . $result['file_unique_id'];
        }
        $this->editNotice($job, implode("\n", $lines));
    }

    /** @param array<string,mixed> $job */
    private function notifyFailure(array $job, \Throwable $e): void
    {
        $text = "❌ Job #" . (int) $job['id'] . " failed.\n" . mb_substr($e->getMessage(), 0, 1500);
        if ($this->isPublicNoticeChat($job)) {
            // Never post failure details into a channel/group. Remove the
            // temporary queued notice instead; the web panel and logs carry
            // the error.
            $this->deleteNotice($job);
        } else {
            $this->editNotice($job, $text);
        }
        try {
            $this->api->report($text);
        } catch (\Throwable) {
        }
    }

    /**
     * Queue notices live in notice_chat_id, which is a Bot API ID: positive
     * for a private/user chat, negative for a group/channel/supergroup.
     *
     * @param array<string,mixed> $job
     */
    private function isPublicNoticeChat(array $job): bool
    {
        $chatId = $job['notice_chat_id'] ?? null;
        return is_numeric($chatId) && (int) $chatId < 0;
    }

    /** @param array<string,mixed> $job */
    private function deleteNotice(array $job): void
    {
        $chatId = $job['notice_chat_id'] ?? null;
        $messageId = $job['notice_message_id'] ?? null;
        if ($chatId === null || $messageId === null || $messageId === '') {
            return;
        }
        $this->deleteChatMessage($chatId, (int) $messageId, 'notice');
    }

    /**
     * Delete the original /upload command post after a successful upload.
     * Only channel/group (supergroup) chats are cleaned up this way; private
     * chat history is left alone. Best effort: it needs delete permission.
     *
     * @param array<string,mixed> $job
     */
    private function deleteCommandMessage(array $job): void
    {
        $meta = $job['source_meta'] ?? [];
        if (is_string($meta) && $meta !== '') {
            $decoded = json_decode($meta, true);
            $meta = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($meta)) {
            return;
        }

        $chatId = $meta['command_chat_id'] ?? $job['notice_chat_id'] ?? null;
        $messageId = isset($meta['command_message_id']) ? (int) $meta['command_message_id'] : 0;
        if ($chatId === null || $messageId <= 0) {
            return;
        }
        if (!is_numeric($chatId) || (int) $chatId >= 0) {
            return;
        }

        // Avoid a second delete when the command post is the notice itself.
        if ((string) $chatId === (string) ($job['notice_chat_id'] ?? '')
            && $messageId === (int) ($job['notice_message_id'] ?? 0)) {
            return;
        }

        $this->deleteChatMessage($chatId, $messageId, 'command message for job #' . (int) ($job['id'] ?? 0));
    }

    private function deleteChatMessage(int|string $chatId, int $messageId, string $what): void
    {
        try {
            $this->api->channels->deleteMessages(
                channel: $chatId,
                id: [$messageId],
            );
        } catch (\Throwable $e) {
            $this->log("{$what} delete failed: " . $e->getMessage());
        }
    }

    /** @param array<string,mixed> $job */
    private function editNotice(array $job, string $text): void
    {
        if ($this->isPublicNoticeChat($job)) {
            return;
        }
        $chatId = $job['notice_chat_id'] ?? null;
        $messageId = $job['notice_message_id'] ?? null;
        if ($chatId === null || $messageId === null || $messageId === '') {
            return;
        }
        try {
            $this->api->messages->editMessage(
                peer: $chatId,
                id: (int) $messageId,
                message: mb_substr($text, 0, 3900),
            );
        } catch (\Throwable $e) {
            $this->log('notice edit failed: ' . $e->getMessage());
        }
    }

    /** @param list<string> $paths */
    private function cleanupFiles(array $paths): void
    {
        foreach (array_unique($paths) as $path) {
            if (!is_string($path) || $path === '') {
                continue;
            }
            if (is_file($path)) {
                @unlink($path);
            }
            $dir = dirname($path);
            if (is_dir($dir) && str_starts_with($dir, $this->config->downloadDir . '/yt-')) {
                @rmdir($dir);
            }
        }
    }

    private function log(string $message): void
    {
        $line = '[' . date('c') . '] ' . $message . "\n";
        @file_put_contents($this->config->logDir . '/worker.log', $line, FILE_APPEND | LOCK_EX);
        @chmod($this->config->logDir . '/worker.log', 0600);
    }
}
