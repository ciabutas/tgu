<?php declare(strict_types=1);

namespace TgApp\Bot;

use TgApp\Config;
use TgApp\Queue;
use TgApp\Util;

/**
 * Reads recent media posts of one channel over the bot's MTProto
 * session for the owner Repost page. Only the worker can do this (it
 * holds the session); the snapshot — including Bot API file_ids — is
 * stored in repost_browses and the web UI re-posts from the snapshot,
 * so re-posting needs no download or re-upload at all.
 */
final class ChannelBrowseService
{
    private const MAX_CHUNKS = 10;
    private const CHUNK_SIZE = 100;
    private const PAGE_SIZE = 50;

    public function __construct(
        private readonly object $api,
        private readonly Config $config,
        private readonly Queue $queue,
    ) {
    }

    /**
     * Fetch one claimed browse request.
     *
     * @param array<string,mixed> $request repost_browses row
     */
    public function process(array $request): void
    {
        $this->pruneThumbnails();
        $peerId = (string) $request['peer_id'];
        $mode = (string) ($request['mode'] ?? 'replace');
        $append = in_array($mode, ['append', 'full'], true)
            && isset($request['next_before_id']) && (int) $request['next_before_id'] > 0;
        $beforeId = $append ? (int) $request['next_before_id'] : null;
        try {
            $result = $this->fetchPosts($peerId, $beforeId);
            $continueFull = $mode === 'full' && $result['has_more'] && $result['cursor'] > 0;
            $this->queue->completeRepostBrowse(
                $peerId,
                $result['posts'],
                $result['cursor'],
                $result['has_more'],
                $continueFull
            );
            $this->log(
                "repost browse {$peerId}" . ($append ? ' (load more)' : '') . ': '
                . count($result['posts']) . ' media post(s)' . ($continueFull ? ', continuing' : '')
            );
        } catch (\Throwable $e) {
            $this->queue->failRepostBrowse($peerId, $e->getMessage());
            $this->log("repost browse {$peerId} failed: " . $e->getMessage());
        }
    }

    /**
     * One page of media posts (newest first) of a channel/group peer:
     * starting at the channel top, or below $beforeId when loading
     * older posts ("Load more"). Returns the posts plus the scan
     * cursor for the next page (`cursor` is the highest message id
     * not yet scanned; 0 when the channel start was reached) and
     * whether older posts may remain (`has_more`).
     *
     * Bot accounts may not call messages.getHistory on channels
     * (BOT_METHOD_INVALID) and MadelineProto's getFullDialogs()
     * refuses bot sessions outright, so the latest message id is
     * found via the raw messages.getDialogs dialog list
     * (top_message), falling back to probing message ids with
     * channels.getMessages / messages.getMessages. Posts are then
     * read downward in batches; missing ids come back as empty
     * messages and are skipped.
     *
     * @return array{posts: list<array<string,mixed>>, cursor: int, has_more: bool}
     */
    public function fetchPosts(string $peerId, ?int $beforeId = null, int $limit = self::PAGE_SIZE): array
    {
        $limit = max(1, $limit);
        if ($beforeId !== null) {
            if ($beforeId < 1) {
                return ['posts' => [], 'cursor' => 0, 'has_more' => false];
            }
            $startId = $beforeId;
            // Probing overshoot only matters when starting from the top.
            $overshootChunks = 0;
        } else {
            $topId = $this->latestMessageId($peerId);
            if ($topId === null || $topId <= 0) {
                throw new \RuntimeException(
                    'Could not find the latest post of this channel (bot dialog list and message probing both failed). '
                    . 'Is the bot still an admin of the channel?'
                );
            }
            $startId = $topId;
            // Probing may overshoot the real top by a little; allow extra
            // chunks to walk down past empty ids above the newest post.
            $overshootChunks = (int) ceil($this->topOvershoot($peerId, $topId) / self::CHUNK_SIZE);
        }

        $posts = [];
        $nextId = $startId;
        $cursor = max(0, $startId - 1);
        $exhausted = false;
        $stoppedAtLimit = false;
        $maxChunks = self::MAX_CHUNKS + min($overshootChunks, 50);
        for ($chunk = 0; $chunk < $maxChunks && count($posts) < $limit && $nextId >= 1; $chunk++) {
            $ids = [];
            for ($id = $nextId; $id >= max(1, $nextId - self::CHUNK_SIZE + 1); $id--) {
                $ids[] = $id;
            }
            $messages = $this->fetchRawMessages($peerId, $ids);
            if ($messages === []) {
                $exhausted = true;
                break;
            }
            foreach ($messages as $raw) {
                $rawId = is_array($raw) ? (int) ($raw['id'] ?? 0) : 0;
                if ($rawId > 0) {
                    // Next page resumes below the last id examined, so
                    // stopping mid-chunk at the page limit skips nothing.
                    $cursor = $rawId - 1;
                }
                if (!is_array($raw) || ($raw['_'] ?? '') === 'messageEmpty') {
                    continue;
                }
                $post = $this->postFromMessage($raw, $peerId);
                if ($post !== null) {
                    $posts[] = $post;
                    if (count($posts) >= $limit) {
                        $stoppedAtLimit = true;
                        break;
                    }
                }
            }
            if ($stoppedAtLimit) {
                break;
            }
            $nextId = min($ids) - 1;
            $cursor = max(0, $nextId);
        }

        return [
            'posts' => $posts,
            'cursor' => max(0, $cursor),
            'has_more' => !$exhausted && $cursor >= 1,
        ];
    }

    /**
     * How far above the real newest post the scan may start (only
     * nonzero on the probing fallback path).
     */
    private function topOvershoot(string $peerId, int $topId): int
    {
        return isset($this->probeBounds[$peerId])
            ? max(0, $topId - (int) $this->probeBounds[$peerId])
            : 0;
    }

    /** @var array<string,int> peer_id => last known non-empty id from probing */
    private array $probeBounds = [];

    /**
     * Raw messages for the given ids, in request order where the
     * server preserves it. Missing ids return messageEmpty entries.
     *
     * @param list<int> $ids
     * @return list<array<string,mixed>>
     */
    private function fetchRawMessages(string $peerId, array $ids): array
    {
        $isChannel = str_starts_with($peerId, '-100');
        // MadelineProto namespace calls require named arguments.
        $result = $isChannel
            ? $this->api->channels->getMessages(channel: $peerId, id: $ids)
            : $this->api->messages->getMessages(id: array_map(
                static fn (int $id): array => ['_' => 'inputMessageID', 'id' => $id],
                $ids,
            ));
        $messages = is_array($result) ? ($result['messages'] ?? []) : [];
        return is_array($messages) ? array_values($messages) : [];
    }

    /**
     * The peer's newest message id: exactly from the dialog list
     * when available, otherwise an upper bound found by probing.
     */
    private function latestMessageId(string $peerId): ?int
    {
        $fromDialogs = $this->latestIdFromDialogs($peerId);
        if ($fromDialogs !== null && $fromDialogs > 0) {
            return $fromDialogs;
        }
        return $this->probeTopId($peerId);
    }

    /**
     * Page through messages.getDialogs looking for the peer's dialog
     * and return its top_message. Returns null when the bot session
     * may not list dialogs or the peer is not found.
     */
    private function latestIdFromDialogs(string $peerId): ?int
    {
        $offsetDate = 0;
        $offsetId = 0;
        $offsetPeer = ['_' => 'inputPeerEmpty'];
        try {
            for ($page = 0; $page < 50; $page++) {
                $result = $this->api->messages->getDialogs(
                    offset_date: $offsetDate,
                    offset_id: $offsetId,
                    offset_peer: $offsetPeer,
                    limit: 100,
                );
                if (!is_array($result) || ($result['_'] ?? '') === 'messages.dialogsNotModified') {
                    return null;
                }
                $dialogs = $result['dialogs'] ?? [];
                $messages = $result['messages'] ?? [];
                if (!is_array($dialogs) || $dialogs === []) {
                    return null;
                }
                foreach ($dialogs as $dialog) {
                    if (!is_array($dialog) || !$this->peerMatches($dialog['peer'] ?? null, $peerId)) {
                        continue;
                    }
                    $top = (int) ($dialog['top_message'] ?? 0);
                    return $top > 0 ? $top : null;
                }
                if (count($dialogs) < 100) {
                    return null;
                }
                // Advance: offset from the oldest dialog of this page,
                // dated by its top message in the same response.
                $last = $dialogs[array_key_last($dialogs)];
                $lastPeer = is_array($last) ? ($last['peer'] ?? null) : null;
                $lastTop = is_array($last) ? (int) ($last['top_message'] ?? 0) : 0;
                $lastDate = 0;
                foreach ((array) $messages as $message) {
                    if (
                        is_array($message)
                        && (int) ($message['id'] ?? 0) === $lastTop
                        && $this->samePeer($message['peer_id'] ?? null, $lastPeer)
                    ) {
                        $lastDate = (int) ($message['date'] ?? 0);
                        break;
                    }
                }
                if ($lastDate <= 0 || $lastPeer === null) {
                    // Fall back to the newest message date as the cut-off.
                    foreach ((array) $messages as $message) {
                        if (is_array($message) && ($message['_'] ?? '') !== 'messageEmpty') {
                            $lastDate = max($lastDate, (int) ($message['date'] ?? 0));
                        }
                    }
                    if ($lastDate <= 0) {
                        return null;
                    }
                }
                $offsetDate = $lastDate;
                $offsetId = $lastTop;
                $offsetPeer = $lastPeer;
            }
        } catch (\Throwable) {
            return null;
        }
        return null;
    }

    private function samePeer(mixed $a, mixed $b): bool
    {
        $ia = $this->peerToBotApiId($a);
        $ib = $this->peerToBotApiId($b);
        return $ia !== null && $ib !== null && $ia === $ib;
    }

    private function peerMatches(mixed $peer, string $peerId): bool
    {
        $converted = $this->peerToBotApiId($peer);
        if ($converted !== null) {
            return $converted === $peerId;
        }
        if (is_array($peer) || is_int($peer) || is_string($peer)) {
            try {
                $info = $this->api->getInfo($peer);
                return is_array($info) && (string) ($info['bot_api_id'] ?? '') === $peerId;
            } catch (\Throwable) {
                return false;
            }
        }
        return false;
    }

    private function peerToBotApiId(mixed $peer): ?string
    {
        if (is_int($peer) || (is_string($peer) && preg_match('/^-?\d+$/', $peer))) {
            return (string) $peer;
        }
        if (!is_array($peer)) {
            return null;
        }
        return match ($peer['_'] ?? '') {
            'inputPeerChannel' => '-100' . (int) ($peer['channel_id'] ?? 0),
            'inputPeerChat' => '-' . (int) ($peer['chat_id'] ?? 0),
            'inputPeerUser' => (string) (int) ($peer['user_id'] ?? 0),
            default => null,
        };
    }

    /**
     * Fallback top finder: probe exponentially increasing id clusters
     * until several in a row are empty, then binary-narrow to a
     * 100-id window. Returns an upper bound at or just above the
     * newest post (deleted-id gaps may make it slightly low, which
     * only risks missing posts inside a large deleted gap).
     */
    private function probeTopId(string $peerId): ?int
    {
        $lastFound = 0;
        $emptyClusters = 0;
        $firstEmpty = null;
        for ($point = 100; $point <= 2097152; $point *= 2) {
            $ids = [$point - 2, $point - 1, $point];
            $found = 0;
            foreach ($this->fetchRawMessages($peerId, $ids) as $raw) {
                if (is_array($raw) && ($raw['_'] ?? '') !== 'messageEmpty' && (int) ($raw['id'] ?? 0) > $found) {
                    $found = (int) $raw['id'];
                }
            }
            if ($found > 0) {
                $emptyClusters = 0;
                $lastFound = max($lastFound, $found);
                continue;
            }
            $emptyClusters++;
            if ($firstEmpty === null) {
                $firstEmpty = $point;
            }
            if ($emptyClusters >= 3) {
                break;
            }
        }
        if ($firstEmpty === null) {
            // Every probed cluster had content up to the cap (or the
            // channel is enormous): scan from the cap downward.
            $firstEmpty = 2097152;
            $lastFound = $lastFound ?: 0;
        }
        $hi = $firstEmpty;
        $lo = $lastFound;
        // Binary-narrow the bracket with 3-id clusters.
        while ($hi - $lo > 100) {
            $mid = intdiv($lo + $hi, 2);
            $found = 0;
            foreach ($this->fetchRawMessages($peerId, [$mid - 2, $mid - 1, $mid]) as $raw) {
                if (is_array($raw) && ($raw['_'] ?? '') !== 'messageEmpty' && (int) ($raw['id'] ?? 0) > $found) {
                    $found = (int) $raw['id'];
                }
            }
            if ($found > 0) {
                $lo = $found;
            } else {
                $hi = $mid - 3;
            }
        }
        if ($lo <= 0 && $lastFound <= 0) {
            // Nothing found at or below the first probe point either;
            // walk the first 1-100 window directly.
            $hi = 100;
            $lo = 0;
        }
        $this->probeBounds[$peerId] = $lo;
        return max(1, $hi);
    }

    /**
     * @param array<string,mixed> $raw Raw MTProto message.
     * @return array<string,mixed>|null Null when the message carries no re-postable media.
     */
    private function postFromMessage(array $raw, string $peerId): ?array
    {
        try {
            $message = $this->api->wrapMessage($raw);
        } catch (\Throwable) {
            return null;
        }
        if (!is_object($message)) {
            return null;
        }
        $media = $message->media ?? null;
        if (!is_object($media)) {
            return null;
        }
        $fileId = isset($media->botApiFileId) && is_string($media->botApiFileId) ? $media->botApiFileId : '';
        $size = isset($media->size) ? (int) $media->size : 0;
        if ($fileId === '' || $size <= 0) {
            return null;
        }

        $shortName = (new \ReflectionClass($media))->getShortName();
        $mime = isset($media->mimeType) && is_string($media->mimeType) ? $media->mimeType : '';
        $kind = match ($shortName) {
            'Video', 'RoundVideo' => 'video',
            'Gif' => 'gif',
            'Audio', 'Voice' => 'audio',
            default => str_starts_with(strtolower($mime), 'audio/') ? 'audio' : 'document',
        };

        $name = '';
        if (isset($media->fileName) && is_string($media->fileName) && $media->fileName !== '') {
            $name = $media->fileName;
        } elseif ($kind === 'audio' && isset($media->title) && is_string($media->title) && $media->title !== '') {
            $name = $media->title;
        }

        $post = [
            'message_id' => isset($message->id) ? (int) $message->id : (int) ($raw['id'] ?? 0),
            'date' => isset($message->date) ? (int) $message->date : (int) ($raw['date'] ?? 0),
            'kind' => $kind,
            'file_id' => $fileId,
            'file_unique_id' => isset($media->botApiFileUniqueId) ? (string) $media->botApiFileUniqueId : null,
            'name' => Util::safeFilename($name, 'media-' . (int) ($raw['id'] ?? 0)),
            'mime' => $mime !== '' ? $mime : null,
            'size' => $size,
            'protected' => !empty($media->protected),
            'caption' => mb_substr((string) ($message->message ?? ''), 0, 1024),
        ];
        foreach (['duration', 'width', 'height'] as $field) {
            if (isset($media->{$field})) {
                $post[$field] = (int) $media->{$field};
            }
        }
        if (isset($media->title) && is_string($media->title) && $media->title !== '') {
            $post['title'] = $media->title;
        }
        if (isset($media->performer) && is_string($media->performer) && $media->performer !== '') {
            $post['performer'] = $media->performer;
        }
        if ($kind === 'video' || $kind === 'gif') {
            $thumb = $this->fetchThumbnail($media, $peerId, (int) $post['message_id']);
            if ($thumb !== null) {
                $post['thumb'] = $thumb;
            }
        }
        return $post;
    }

    /**
     * Download a small preview image for a video/GIF post into the
     * thumb dir and return its bare filename (the snapshot stores
     * only the filename; the web UI serves it owner-only). Returns
     * null when no usable thumbnail exists or the download fails —
     * the post is still listed without a preview.
     */
    private function fetchThumbnail(object $media, string $peerId, int $messageId): ?string
    {
        $candidates = [];
        foreach (['videoThumbs', 'thumbs'] as $prop) {
            if (!isset($media->{$prop}) || !is_array($media->{$prop})) {
                continue;
            }
            foreach ($media->{$prop} as $thumb) {
                if (!is_object($thumb) || $thumb instanceof \danog\MadelineProto\EventHandler\Media\InlineThumbnail) {
                    continue;
                }
                if (!isset($thumb->location) || !is_array($thumb->location) || $thumb->location === []) {
                    continue;
                }
                $candidates[] = $thumb;
            }
        }
        if ($candidates === []) {
            return null;
        }
        $pick = null;
        foreach ($candidates as $thumb) {
            $width = isset($thumb->width) ? (int) $thumb->width : 0;
            if ($width > 0 && $width <= 320 && ($pick === null || $width > (int) ($pick->width ?? 0))) {
                $pick = $thumb;
            }
        }
        $pick ??= $candidates[array_key_last($candidates)];

        $name = substr(hash('sha256', $peerId . ':' . $messageId), 0, 32) . '.jpg';
        $path = rtrim($this->config->thumbDir, '/') . '/' . $name;
        if (is_file($path) && filesize($path) > 0) {
            return $name;
        }
        try {
            $this->api->downloadToFile($pick, $path);
        } catch (\Throwable) {
            return null;
        }
        $size = is_file($path) ? (int) filesize($path) : 0;
        if ($size <= 0 || $size > 524288) {
            @unlink($path);
            return null;
        }
        @chmod($path, 0600);
        return $name;
    }

    private function pruneThumbnails(): void
    {
        $cutoff = time() - 86400;
        foreach (glob(rtrim($this->config->thumbDir, '/') . '/*.jpg') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($file);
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
