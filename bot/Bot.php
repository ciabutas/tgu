<?php declare(strict_types=1);

namespace TgApp\Bot;

use danog\MadelineProto\EventHandler\Attributes\Cron;
use danog\MadelineProto\EventHandler\Attributes\Handler;
use danog\MadelineProto\EventHandler\Media\AbstractAudio;
use danog\MadelineProto\EventHandler\Media\AbstractVideo;
use danog\MadelineProto\EventHandler\Media\Audio;
use danog\MadelineProto\EventHandler\Media\Document;
use danog\MadelineProto\EventHandler\Media\Gif;
use danog\MadelineProto\EventHandler\Media\RoundVideo;
use danog\MadelineProto\EventHandler\Media\Video;
use danog\MadelineProto\EventHandler\Message;
use danog\MadelineProto\EventHandler\Plugin\RestartPlugin;
use danog\MadelineProto\EventHandler\SimpleFilter\Incoming;
use danog\MadelineProto\SimpleEventHandler;
use TgApp\BotApi;
use TgApp\Config;
use TgApp\Database;
use TgApp\MediaProbe;
use TgApp\Queue;
use TgApp\SourceResolver;
use TgApp\TargetRegistry;
use TgApp\Util;
use TgApp\VideoSplitter;

final class Bot extends SimpleEventHandler
{
    private Config $config;
    private Queue $queue;
    private SourceResolver $resolver;
    private MediaProbe $probe;
    private VideoSplitter $splitter;
    /** @var array<int,bool> */
    private array $running = [];
    /** @var array<int,bool> */
    private array $runningDownloads = [];
    /** @var array<string,bool> */
    private array $runningBrowses = [];
    private int $lastRecover = 0;
    private int $lastPrune = 0;
    private int $lastWatch = 0;
    private int $lastTargetScan = 0;
    private bool $stopping = false;

    /** @return list<class-string> */
    public static function getPlugins(): array
    {
        return [RestartPlugin::class];
    }

    /** @return list<int|string> */
    public function getReportPeers(): array
    {
        try {
            // Internal MadelineProto reports must never be posted to a channel
            // or group, even if a channel ID was mistakenly put in ADMIN_IDS.
            // Only positive Telegram user IDs are safe report destinations.
            return array_values(array_filter(
                Config::instance()->adminIds,
                static fn (int $id): bool => $id > 0,
            ));
        } catch (\Throwable) {
            return [];
        }
    }

    public function onStart(): void
    {
        $this->init();
        try {
            $recovered = $this->queue->recoverStale(300);
            if ($recovered > 0) {
                $this->log("recovered {$recovered} stale job(s)");
            }
            $this->queue->setMeta('daemon_heartbeat', (string) time());
            $this->queue->setMeta('daemon_pid', (string) getmypid());
            // A restart request made while the daemon was down is stale: ignore it.
            $this->queue->setMeta('daemon_restart_requested', '');
            $this->queue->setMeta('daemon_restart_requested_at', '');
            $this->interceptSignals();
            try {
                $targets = $this->refreshTargetsFromDialogs();
                $this->log('channels where the bot is admin: ' . count($targets));
            } catch (\Throwable $e) {
                $this->log('channel discovery failed: ' . $e->getMessage());
            }
            $this->log('bot started');
        } catch (\Throwable $e) {
            $this->log('startup error: ' . $e->getMessage());
        }
    }

    #[Handler]
    public function handleMessage(Incoming&Message $message): void
    {
        $this->init();
        $command = $message->command;
        if (!$this->isAdmin($message->senderId)) {
            // Only respond to explicit commands; ignore random channel/group messages.
            if ($command === 'id') {
                $message->reply("chat_id: {$message->chatId}\nsender_id: {$message->senderId}");
            } elseif ($command !== null && $command !== '') {
                $message->reply(
                    "⛔ Not authorized.\nYour user ID: {$message->senderId}\n"
                    . 'Add it to ADMIN_IDS in the app .env file.'
                );
            }
            return;
        }

        if ($command !== null && $command !== '') {
            $this->handleCommand($message, strtolower(ltrim($command, '/')));
            return;
        }

        if ($message->media !== null) {
            // Media posted in a channel/group is that chat's own content, not
            // a queue request. Ignore it silently there (no replies, no
            // duplicate re-uploads of admins' posts). Only explicit commands
            // such as /upload act in public chats; direct media queued by
            // sending it to the bot happens in the private chat.
            if (!$this->isPrivateChat($message)) {
                return;
            }
            $this->enqueueTelegramMedia($message);
            return;
        }

        // Hint only in the private chat. Plain text in a channel or group is ignored.
        if ($this->isPrivateChat($message)) {
            $message->reply(
                "Send a video, audio, GIF or document to queue it, or use /upload <url> | <caption>.\n"
                . "Use /help for all commands."
            );
        }
    }

    /**
     * True when the chat is the private chat of the bot with one user.
     * Channels, supergroups and groups return false.
     */
    private function isPrivateChat(Message $message): bool
    {
        try {
            $type = (string) ($this->getInfo($message->chatId)['type'] ?? '');
        } catch (\Throwable $e) {
            $this->log('chat type lookup failed: ' . $e->getMessage());
            return false;
        }
        return $type === 'user' || $type === 'bot';
    }

    /**
     * Target for a job queued from this chat.
     *
     * An explicit /target saved for the chat wins. Otherwise, when the
     * command/media was sent in a channel, supergroup or group, the upload
     * goes back to that same chat. Only a private chat falls back to
     * DEFAULT_TARGET.
     */
    private function effectiveChatTarget(Message $message): string
    {
        $stored = $this->queue->getChatTarget($message->chatId);
        if ($stored !== null && trim($stored) !== '') {
            return trim($stored);
        }

        $sameChat = $this->currentChatUploadTarget($message);
        if ($sameChat !== '') {
            return $sameChat;
        }

        return $this->config->defaultTarget;
    }

    /**
     * The current chat's uploadable ID, or '' for a private/user chat.
     * Channels, supergroups and groups upload back to themselves.
     */
    private function currentChatUploadTarget(Message $message): string
    {
        try {
            $info = $this->getInfo($message->chatId);
        } catch (\Throwable $e) {
            $this->log('current chat lookup failed: ' . $e->getMessage());
            return '';
        }
        if (!is_array($info)) {
            return '';
        }

        $type = (string) ($info['type'] ?? '');
        if (!in_array($type, ['channel', 'supergroup', 'group', 'chat'], true)) {
            return '';
        }

        $id = $info['bot_api_id'] ?? $message->chatId;
        return is_int($id) || is_string($id) ? (string) $id : '';
    }

    private function handleCommand(Message $message, string $command): void
    {
        $args = $message->commandArgs ?? [];
        switch ($command) {
            case 'start':
            case 'help':
                $message->reply($this->helpText());
                return;

            case 'id':
                $message->reply(
                    "chat_id: {$message->chatId}\n"
                    . "sender_id: {$message->senderId}\n"
                    . 'message_id: ' . $message->id
                );
                return;

            case 'target':
                $this->commandTarget($message, $args);
                return;

            case 'channels':
            case 'targets':
                $this->commandChannels($message);
                return;

            case 'upload':
                $this->commandUpload($message, $args);
                return;

            case 'queue':
            case 'jobs':
                $this->commandQueue($message);
                return;

            case 'status':
                $this->commandStatus($message, $args);
                return;

            case 'cancel':
                $this->commandCancel($message, $args);
                return;

            case 'retry':
                $this->commandRetry($message, $args);
                return;

            default:
                $message->reply('Unknown command. Use /help.');
        }
    }

    /** @param list<string> $args */
    private function commandTarget(Message $message, array $args): void
    {
        $raw = trim(implode(' ', $args));
        if ($raw === '') {
            $current = $this->effectiveChatTarget($message);
            $message->reply('Default target: ' . ($current !== '' ? $current : '(not set)'));
            return;
        }
        $targets = $this->normalizeTargets($raw);
        if ($targets === []) {
            $message->reply('Usage: /target <@channel|chat_id>[, <@channel|chat_id>]');
            return;
        }
        foreach ($targets as $target) {
            try {
                $info = $this->getInfo($target);
                if (!is_array($info)) {
                    throw new \RuntimeException('Target not found');
                }
            } catch (\Throwable $e) {
                $message->reply("Could not resolve target '{$target}': " . $e->getMessage());
                return;
            }
        }
        $joined = implode(', ', $targets);
        $this->queue->setChatTarget($message->chatId, $joined);
        try {
            $this->refreshKnownTargets($targets);
        } catch (\Throwable $e) {
            $this->log('target registry refresh failed: ' . $e->getMessage());
        }
        $message->reply("✅ Default target(s) for this chat set to: {$joined}");
    }

    /** @param list<string> $args */
    private function commandUpload(Message $message, array $args): void
    {
        $raw = trim(implode(' ', $args));
        if ($raw === '') {
            $message->reply("Usage:\n/upload <url> | <caption>\n/upload --document <url> | <caption>");
            return;
        }

        $kind = 'auto';
        if (preg_match('/^--(?:document|doc|file)\s+/i', $raw, $m)) {
            $kind = 'document';
            $raw = trim(substr($raw, strlen($m[0])));
        }

        $parts = explode('|', $raw, 2);
        $url = trim($parts[0]);
        $caption = trim($parts[1] ?? '');
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            $message->reply('That does not look like an http(s) URL.');
            return;
        }

        $target = $this->effectiveChatTarget($message);
        if ($target === '') {
            $message->reply('No target set. Send this in the target channel/group, use /target @channel first, or set DEFAULT_TARGET in .env.');
            return;
        }

        $type = Util::isYoutubeUrl($url) ? 'ytdlp' : 'url';
        if ($type === 'ytdlp' && !$this->config->allowYtdlp) {
            $message->reply('yt-dlp downloads are disabled.');
            return;
        }

        $jobId = $this->queue->enqueue([
            'source_type' => $type,
            'source_ref' => $url,
            'source_meta' => [
                'auto' => true,
                // Remember the original /upload post so UploadService can
                // delete it from a channel/group once the upload succeeds.
                'command_chat_id' => (string) $message->chatId,
                'command_message_id' => (int) $message->id,
            ],
            'target_peer' => $target,
            'caption' => $caption,
            'kind' => $kind,
            'requested_by' => (string) $message->senderId,
            'available_at' => time() + 2,
        ]);
        $notice = $message->reply("⏳ Queued job #{$jobId} ({$type} → {$target}).");
        $this->queue->update($jobId, [
            'notice_chat_id' => (string) $notice->chatId,
            'notice_message_id' => $notice->id,
        ]);
    }

    private function enqueueTelegramMedia(Message $message): void
    {
        $media = $message->media;
        if ($media === null) {
            return;
        }
        if (!($media instanceof Video || $media instanceof Gif || $media instanceof RoundVideo || $media instanceof AbstractAudio || $media instanceof Document)) {
            $message->reply('Unsupported media type. Send a video, audio, GIF or document.');
            return;
        }

        $kind = match (true) {
            $media instanceof Video => 'video',
            $media instanceof Gif => 'gif',
            $media instanceof RoundVideo => 'video',
            $media instanceof AbstractAudio => 'audio',
            default => 'document',
        };
        // An audio file sent as a document should still upload as audio.
        if ($kind === 'document' && str_starts_with(strtolower($media->mimeType), 'audio/')) {
            $kind = 'audio';
        }

        $meta = [
            'file_id' => $media->botApiFileId,
            'file_unique_id' => $media->botApiFileUniqueId,
            'name' => $media->fileName !== '' ? $media->fileName : 'media-' . $message->id,
            'mime' => $media->mimeType,
            'size' => $media->size,
            'protected' => $media->protected,
            'kind' => $kind,
        ];
        if ($media instanceof AbstractVideo) {
            $meta['duration'] = $media->duration;
            $meta['width'] = $media->width;
            $meta['height'] = $media->height;
        }
        if ($media instanceof AbstractAudio) {
            $meta['duration'] = $media->duration;
        }
        if ($media instanceof Audio) {
            if (($media->title ?? '') !== '') {
                $meta['title'] = $media->title;
            }
            if (($media->performer ?? '') !== '') {
                $meta['performer'] = $media->performer;
            }
        }

        if ($media->size <= 0) {
            $message->reply('Could not determine the file size.');
            return;
        }
        if ($media->size > $this->config->maxFileBytes) {
            $message->reply('File exceeds the configured maximum of ' . Util::formatBytes($this->config->maxFileBytes) . '.');
            return;
        }

        $target = $this->effectiveChatTarget($message);
        if ($target === '') {
            $message->reply('No target set. Use /target @channel first, or set DEFAULT_TARGET in .env.');
            return;
        }

        $jobId = $this->queue->enqueue([
            'source_type' => 'telegram',
            'source_ref' => $media->botApiFileId,
            'source_meta' => $meta,
            'target_peer' => $target,
            'caption' => $message->message,
            'kind' => $kind,
            'requested_by' => (string) $message->senderId,
            'file_name' => $meta['name'],
            'file_size' => $media->size,
            'total_bytes' => $media->size,
            'mime' => $media->mimeType,
            'duration' => $meta['duration'] ?? null,
            'width' => $meta['width'] ?? null,
            'height' => $meta['height'] ?? null,
            'available_at' => time() + 2,
        ]);
        $notice = $message->reply("⏳ Queued job #{$jobId} ({$kind} → {$target}).");
        $this->queue->update($jobId, [
            'notice_chat_id' => (string) $notice->chatId,
            'notice_message_id' => $notice->id,
        ]);
    }

    private function commandQueue(Message $message): void
    {
        $jobs = $this->queue->list(10);
        if ($jobs === []) {
            $message->reply('Queue is empty.');
            return;
        }
        $lines = ['Recent jobs:'];
        foreach ($jobs as $job) {
            $name = (string) ($job['file_name'] ?? '');
            $line = sprintf(
                '#%d %s %s → %s',
                (int) $job['id'],
                (string) $job['status'],
                $name !== '' ? $name : (string) $job['source_type'],
                (string) ($job['target_peer'] !== '' ? $job['target_peer'] : $this->config->defaultTarget),
            );
            if ($job['status'] === 'uploading' || $job['status'] === 'downloading') {
                $line .= sprintf(' (%.0f%%)', (float) $job['progress']);
            }
            $lines[] = $line;
        }
        $message->reply(mb_substr(implode("\n", $lines), 0, 3900));
    }

    /** @param list<string> $args */
    private function commandStatus(Message $message, array $args): void
    {
        $id = isset($args[0]) ? (int) $args[0] : 0;
        if ($id <= 0) {
            $message->reply('Usage: /status <job_id>');
            return;
        }
        $job = $this->queue->get($id);
        if ($job === null) {
            $message->reply("Job #{$id} not found.");
            return;
        }
        $lines = [
            "Job #{$id}: {$job['status']}",
            'Target: ' . (string) ($job['target_peer'] !== '' ? $job['target_peer'] : $this->config->defaultTarget),
            'File: ' . (string) ($job['file_name'] ?? '(unknown)'),
            'Size: ' . ($job['file_size'] !== null ? Util::formatBytes((int) $job['file_size']) : '(unknown)'),
            'Progress: ' . number_format((float) $job['progress'], 1) . '%',
            'Attempts: ' . (int) $job['attempts'] . '/' . (int) $job['max_attempts'],
        ];
        if (!empty($job['file_id'])) {
            $lines[] = 'file_id: ' . $job['file_id'];
        }
        if (!empty($job['error'])) {
            $lines[] = 'Error: ' . mb_substr((string) $job['error'], 0, 1000);
        }
        $message->reply(implode("\n", $lines));
    }

    /** @param list<string> $args */
    private function commandCancel(Message $message, array $args): void
    {
        $id = isset($args[0]) ? (int) $args[0] : 0;
        if ($id <= 0) {
            $message->reply('Usage: /cancel <job_id>');
            return;
        }
        $message->reply($this->queue->cancel($id) ? "Job #{$id} canceled." : "Job #{$id} is not cancelable.");
    }

    /** @param list<string> $args */
    private function commandRetry(Message $message, array $args): void
    {
        $id = isset($args[0]) ? (int) $args[0] : 0;
        if ($id <= 0) {
            $message->reply('Usage: /retry <job_id>');
            return;
        }
        $message->reply($this->queue->retry($id) ? "Job #{$id} queued again." : "Job #{$id} cannot be retried.");
    }

    #[Cron(period: 2.0)]
    public function queueTick(): void
    {
        $this->init();
        try {
            $now = time();
            $this->queue->setMeta('daemon_heartbeat', (string) $now);

            $restart = $this->queue->getMeta('daemon_restart_requested');
            if ($restart !== null && $restart !== '' && empty($this->running) && empty($this->runningDownloads) && empty($this->runningBrowses)) {
                $this->requestStop('restart requested from web UI');
                $this->queue->setMeta('daemon_restart_requested', '');
                $this->queue->setMeta('daemon_restart_requested_at', '');
                return;
            }
            if ($now - $this->lastRecover >= 60) {
                $this->lastRecover = $now;
                $this->queue->recoverStale(300);
                $this->queue->recoverStaleDownloads(300);
                $this->queue->recoverStaleRepostBrowses(180);
                $this->cleanupStaleUploads();
            }
            if ($now - $this->lastPrune >= 3600) {
                $this->lastPrune = $now;
                $this->queue->prune($this->config->jobRetentionDays);
                $this->queue->pruneLoginAttempts();
                $this->cleanupStaleDownloads();
            }
            if ($now - $this->lastTargetScan >= 900 && empty($this->running)) {
                $this->lastTargetScan = $now;
                try {
                    $count = count($this->refreshTargetsFromDialogs());
                    $this->log("channels where the bot is admin: {$count}");
                } catch (\Throwable $e) {
                    $this->log('channel discovery failed: ' . $e->getMessage());
                }
            }
            if ($this->config->watchDirs !== [] && $now - $this->lastWatch >= $this->config->watchIntervalSeconds) {
                $this->lastWatch = $now;
                $this->scanWatchedFolders();
            }

            while (count($this->running) < $this->config->maxConcurrentJobs) {
                $job = $this->queue->claim();
                if ($job === null) {
                    break;
                }
                $id = (int) $job['id'];
                $this->running[$id] = true;
                $service = new UploadService($this, $this->config, $this->queue, $this->resolver, $this->probe, $this->splitter);
                \Amp\async(function () use ($service, $job, $id): void {
                    try {
                        $service->process($job);
                    } catch (\Throwable $e) {
                        $this->log("job #{$id} uncaught: " . $e->getMessage());
                        $this->queue->fail($id, 'Uncaught worker error: ' . $e->getMessage(), false);
                    } finally {
                        unset($this->running[$id]);
                    }
                });
            }

            // On-demand file downloads (dashboard button) run one at a
            // time next to uploads; they are network-bound and must not
            // starve the upload queue.
            while (count($this->runningDownloads) < 1) {
                $request = $this->queue->claimDownload();
                if ($request === null) {
                    break;
                }
                $jobId = (int) $request['job_id'];
                $this->runningDownloads[$jobId] = true;
                $service = new DownloadService($this, $this->config, $this->queue);
                \Amp\async(function () use ($service, $request, $jobId): void {
                    try {
                        $service->process($request);
                    } catch (\Throwable $e) {
                        $this->log("download for job #{$jobId} uncaught: " . $e->getMessage());
                        $this->queue->failDownload($jobId, 'Uncaught worker error: ' . $e->getMessage(), false);
                    } finally {
                        unset($this->runningDownloads[$jobId]);
                    }
                });
            }

            // Repost page channel browsing (owner only): one channel at
            // a time, read over the bot session into a snapshot.
            while (count($this->runningBrowses) < 1) {
                $browse = $this->queue->claimRepostBrowse();
                if ($browse === null) {
                    break;
                }
                $peerId = (string) $browse['peer_id'];
                $this->runningBrowses[$peerId] = true;
                $service = new ChannelBrowseService($this, $this->config, $this->queue);
                \Amp\async(function () use ($service, $browse, $peerId): void {
                    try {
                        $service->process($browse);
                    } catch (\Throwable $e) {
                        $this->log("repost browse {$peerId} uncaught: " . $e->getMessage());
                        $this->queue->failRepostBrowse($peerId, 'Uncaught worker error: ' . $e->getMessage());
                    } finally {
                        unset($this->runningBrowses[$peerId]);
                    }
                });
            }
        } catch (\Throwable $e) {
            $this->log('queue tick error: ' . $e->getMessage());
        }
    }

    /**
     * Queue new files that appear in WATCH_DIRS.
     *
     * The state file prevents re-queueing the same path/size/mtime after a
     * daemon restart. Files are only considered once their mtime is older than
     * WATCH_STABLE_SECONDS, which avoids picking up partially copied files.
     */
    private function scanWatchedFolders(): void
    {
        $target = trim($this->config->watchTarget) ?: $this->config->defaultTarget;
        if ($target === '') {
            $this->log('watch: WATCH_TARGET and DEFAULT_TARGET are empty; skipping scan');
            return;
        }

        $stateFile = $this->config->runtimeDir . '/watch-state.json';
        $state = [];
        if (is_file($stateFile)) {
            try {
                $handle = \Amp\File\openFile($stateFile, 'r');
                $contents = '';
                while (!$handle->eof()) {
                    $chunk = $handle->read();
                    if ($chunk === null || $chunk === '') {
                        break;
                    }
                    $contents .= $chunk;
                }
                $handle->close();
                $decoded = json_decode($contents, true);
                if (is_array($decoded)) {
                    $state = $decoded;
                }
            } catch (\Throwable $e) {
                $this->log('watch: could not read state file: ' . $e->getMessage());
            }
        }

        $changed = false;
        $seen = [];
        $now = time();

        foreach ($this->config->watchDirs as $dir) {
            if (!is_dir($dir) || !$this->config->isAllowedLocalPath($dir)) {
                $this->log("watch: skipping unavailable or disallowed directory {$dir}");
                continue;
            }

            try {
                $iterator = $this->config->watchRecursive
                    ? new \RecursiveIteratorIterator(
                        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
                    )
                    : new \IteratorIterator(new \DirectoryIterator($dir));
                foreach ($iterator as $file) {
                    if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->isLink()) {
                        continue;
                    }
                    $real = realpath($file->getPathname());
                    if ($real === false) {
                        continue;
                    }

                    $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
                    if (!in_array('*', $this->config->watchExtensions, true)
                        && !in_array($ext, $this->config->watchExtensions, true)) {
                        continue;
                    }

                    $size = @filesize($real);
                    $mtime = @filemtime($real);
                    if ($size === false || $mtime === false || $size <= 0) {
                        continue;
                    }
                    if ($size > $this->config->maxSourceBytes()) {
                        $this->log("watch: skipping oversized file {$real} (" . Util::formatBytes($size) . ')');
                        continue;
                    }
                    if ($now - $mtime < $this->config->watchStableSeconds) {
                        continue;
                    }

                    $key = $real;
                    $previous = $state[$key] ?? null;
                    if (is_array($previous)
                        && (int) ($previous['size'] ?? -1) === $size
                        && (int) ($previous['mtime'] ?? -1) === $mtime) {
                        $seen[$key] = $previous;
                        continue;
                    }

                    try {
                        $jobId = $this->queue->enqueue([
                            'source_type' => 'local',
                            'source_ref' => $real,
                            'target_peer' => $target,
                            'caption' => '',
                            'kind' => 'auto',
                            'requested_by' => 'watch',
                            'file_name' => basename($real),
                            'file_size' => $size,
                            'total_bytes' => $size,
                            'mime' => Util::mimeForName($real),
                            'available_at' => $now + 2,
                        ]);
                        $state[$key] = [
                            'size' => $size,
                            'mtime' => $mtime,
                            'job_id' => $jobId,
                            'seen_at' => $now,
                        ];
                        $seen[$key] = $state[$key];
                        $changed = true;
                        $this->log("watch: queued job #{$jobId} for {$real}");
                    } catch (\Throwable $e) {
                        $this->log("watch: could not queue {$real}: " . $e->getMessage());
                    }
                }
            } catch (\Throwable $e) {
                $this->log("watch: scan failed for {$dir}: " . $e->getMessage());
            }
        }

        foreach ($state as $path => $entry) {
            if (!isset($seen[$path]) && !is_file($path)) {
                unset($state[$path]);
                $changed = true;
            }
        }

        if ($changed) {
            $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                $this->log('watch: could not encode state file');
                return;
            }
            $tmp = $stateFile . '.tmp';
            try {
                $handle = \Amp\File\openFile($tmp, 'w');
                $handle->write($json . "\n");
                $handle->close();
                \Amp\File\changePermissions($tmp, 0600);
                \Amp\File\move($tmp, $stateFile);
                \Amp\File\changePermissions($stateFile, 0600);
            } catch (\Throwable $e) {
                try {
                    \Amp\File\deleteFile($tmp);
                } catch (\Throwable) {
                    // Best effort cleanup only.
                }
                $this->log('watch: could not write state file: ' . $e->getMessage());
                return;
            }
        }
    }

    /**
     * Stop the update loop cleanly on SIGTERM (systemd stop) and SIGINT (Ctrl-C).
     *
     * MadelineProto answers these signals by throwing SignalException out of the
     * event loop. That ends the run before the loop is resumed, and the session
     * serializer then fails at shutdown. Catch the signal here and stop the loop
     * in the normal way, so the session is saved before the process ends.
     */
    private function interceptSignals(): void
    {
        if (!\function_exists('pcntl_signal')) {
            // PHP builds without pcntl cannot receive signals: SIGTERM and Ctrl-C kill the process.
            $this->log('pcntl is missing: SIGTERM and Ctrl-C cannot stop the update loop cleanly');
            return;
        }
        $previous = \Revolt\EventLoop::getErrorHandler();
        \Revolt\EventLoop::setErrorHandler(function (\Throwable $e) use ($previous): void {
            $inner = $e;
            while (true) {
                if ($inner instanceof \Amp\Future\UnhandledFutureError && $inner->getPrevious() !== null) {
                    $inner = $inner->getPrevious();
                    continue;
                }
                if ($inner instanceof \Revolt\EventLoop\UncaughtThrowable && $inner->getPrevious() !== null) {
                    $inner = $inner->getPrevious();
                    continue;
                }
                break;
            }
            if ($inner instanceof \Amp\SignalException) {
                $reason = trim($inner->getMessage());
                $reason = $reason !== '' ? $reason : 'termination signal received';
                // Queue it: this handler runs in the loop's error fiber, where no await is allowed.
                \Revolt\EventLoop::queue(fn () => $this->requestStop($reason));
                return;
            }
            if ($previous !== null) {
                $previous($e);
                return;
            }
            throw $e;
        });
    }

    /**
     * End the update loop cleanly. Never call exit() from a handler fiber.
     */
    private function requestStop(string $reason): void
    {
        if ($this->stopping) {
            return;
        }
        $this->stopping = true;
        $this->log($reason . '; stopping update loop');
        try {
            // Lets startAndLoopBot() return, then MadelineProto serializes the session.
            $this->stop();
        } catch (\Throwable $e) {
            $this->stopping = false;
            $this->log('could not stop the update loop: ' . $e->getMessage());
        }
    }

    private function init(): void
    {
        if (isset($this->config)) {
            return;
        }
        $this->config = Config::instance();
        $db = new Database($this->config->dbPath);
        $this->queue = new Queue($db);
        $this->probe = new MediaProbe($this->config);
        $this->resolver = new SourceResolver($this->config, $this->probe);
        $this->splitter = new VideoSplitter($this->config);
    }

    private function isAdmin(int $senderId): bool
    {
        return $this->config->adminIds !== [] && in_array($senderId, $this->config->adminIds, true);
    }

    private function commandChannels(Message $message): void
    {
        try {
            $targets = $this->refreshTargetsFromDialogs();
        } catch (\Throwable $e) {
            $targets = $this->queue->listTargets();
            if ($targets === []) {
                $message->reply('Could not list channels: ' . $e->getMessage());
                return;
            }
        }

        if ($targets === []) {
            $message->reply('No channels found. Add the bot as an admin, then send /channels again.');
            return;
        }

        $lines = ['Channels where the bot is an admin:'];
        foreach ($targets as $target) {
            $suffix = $target['username'] !== null ? ' ' . $target['username'] : '';
            $lines[] = '• ' . $target['title'] . $suffix . ' — ' . $target['peer_id'];
        }
        $lines[] = '';
        $lines[] = 'Use /target <name|id>[, <name|id>] to select one or more.';
        $message->reply(mb_substr(implode("\n", $lines), 0, 3900));
    }

    /**
     * Refresh the channel picker used by the web panel.
     *
     * @param list<string> $extra
     * @return list<array{peer_id:string,title:string,username:?string}>
     */
    private function refreshKnownTargets(array $extra = []): array
    {
        return (new TargetRegistry($this->config, $this->queue, new BotApi($this->config)))->refresh($extra);
    }

    /**
     * Ask Telegram for every chat of the bot account, then keep the channels
     * where the bot is an admin. The Bot API check happens in TargetRegistry.
     *
     * @return list<array{peer_id:string,title:string,username:?string}>
     */
    private function refreshTargetsFromDialogs(): array
    {
        $peers = [];
        try {
            foreach ($this->getDialogIds() as $peer) {
                if (is_int($peer) || is_string($peer)) {
                    $peers[] = (string) $peer;
                }
            }
        } catch (\Throwable $e) {
            $this->log('dialog list failed: ' . $e->getMessage());
        }

        // Keep chats found earlier: the dialog list can be slow to fill.
        $stored = $this->queue->getMeta('bot_dialog_ids');
        if ($stored !== null && $stored !== '') {
            $old = json_decode($stored, true);
            if (is_array($old)) {
                foreach ($old as $id) {
                    if (is_string($id) || is_int($id)) {
                        $peers[] = (string) $id;
                    }
                }
            }
        }
        $peers = array_values(array_unique($peers));
        if ($peers === []) {
            return $this->refreshKnownTargets();
        }

        $channels = [];
        foreach ($peers as $peer) {
            try {
                $info = $this->getInfo($peer);
            } catch (\Throwable) {
                continue;
            }
            if (!is_array($info)) {
                continue;
            }
            if (in_array((string) ($info['type'] ?? ''), ['channel', 'supergroup', 'group', 'chat'], true)) {
                $channels[] = $peer;
            }
        }
        if ($channels !== []) {
            $this->queue->setMeta('bot_dialog_ids', (string) json_encode($channels));
        }
        return $this->refreshKnownTargets($channels);
    }

    /** @return list<string> */
    private function normalizeTargets(string $raw): array
    {
        $parts = preg_split('/[\s,;]+/', trim($raw)) ?: [];
        $targets = [];
        foreach ($parts as $part) {
            $target = $this->normalizeTarget($part);
            if ($target !== '') {
                $targets[strtolower($target)] ??= $target;
            }
        }
        return array_values($targets);
    }

    private function normalizeTarget(string $raw): string
    {
        $raw = trim($raw, " \t\n\r\0\x0B<>");
        if (preg_match('#^https?://(?:www\.)?t\.me/c/(\d+)(?:/\d+)?#i', $raw, $m)) {
            return '-100' . $m[1];
        }
        if (preg_match('#^(?:https?://)?(?:www\.)?t\.me/([A-Za-z0-9_]{4,})#i', $raw, $m)) {
            return '@' . $m[1];
        }
        if (preg_match('#^(?:https?://)?(?:www\.)?t\.me/\+#i', $raw)) {
            return '';
        }
        if (preg_match('/^-?\d+$/', $raw)) {
            return $raw;
        }
        if (preg_match('/^@?[A-Za-z][A-Za-z0-9_]{3,}$/', $raw)) {
            return '@' . ltrim($raw, '@');
        }
        return '';
    }

    private function helpText(): string
    {
        return <<<TXT
        Telegram large-file uploader (MTProto, up to 2 GB)

        In the private chat, send or forward a video, audio file, GIF or document to upload it to the current target.
        Media posted in a channel/group is ignored; use /upload there, and it goes back to that same chat unless /target overrides it.
        Caption of the media message becomes the Telegram caption.

        Commands:
        /target <name|id>[, ...]      Set default target(s) for this chat
        /channels                    List channels the bot can see
        /upload <url> | <caption>    Queue a direct URL or a yt-dlp-supported page
        /upload --document <url> | <caption>
        /queue                       Show recent jobs
        /status <id>                 Show job details
        /cancel <id>                 Cancel a queued/running job
        /retry <id>                  Retry a failed/canceled job
        /id                          Show chat/user IDs
        /help                        This help

        Notes:
        • The bot must be a member/admin of the target channel.
        • MTProto bot uploads are capped at 2 GB.
        • Incompatible codecs are remuxed/transcoded for playback (AUTO_REMUX/AUTO_TRANSCODE);
          with transcoding disabled they are sent as a document.
        TXT;
    }

    private function cleanupStaleDownloads(): void
    {
        try {
            (new DownloadService($this, $this->config, $this->queue))->cleanupStale();
        } catch (\Throwable $e) {
            $this->log('download cleanup failed: ' . $e->getMessage());
        }
    }

    private function cleanupStaleUploads(): void
    {
        foreach ($this->queue->staleUploads($this->config->uploadRetentionHours) as $upload) {
            $id = (string) $upload['id'];
            $dir = $this->config->chunkDir . '/' . $id;
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
            $this->queue->deleteUpload($id);
        }
    }

    private function log(string $message): void
    {
        $line = '[' . date('c') . '] ' . $message . "\n";
        try {
            $file = \Amp\File\openFile($this->config->logDir . '/bot.log', 'a');
            $file->write($line);
            $file->close();
            @chmod($this->config->logDir . '/bot.log', 0600);
        } catch (\Throwable) {
            // Logging must never interrupt bot handling.
        }
    }
}
