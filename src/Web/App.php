<?php declare(strict_types=1);

namespace TgApp\Web;

use Google\Auth\OAuth2;
use PDO;
use TgApp\Bot\DownloadService;
use TgApp\BotApi;
use TgApp\Config;
use TgApp\Database;
use TgApp\EthereumSignature;
use TgApp\MediaProbe;
use TgApp\Queue;
use TgApp\TargetRegistry;
use TgApp\TelegramLogin;
use TgApp\Users;
use TgApp\Util;

final class App
{
    private PDO $pdo;
    private Queue $queue;
    private MediaProbe $probe;
    private Users $users;
    private BotApi $botApi;
    private TelegramLogin $telegram;
    private string $route = '/';
    private bool $apiMode = false;

    public function __construct(private Config $config, Database $db)
    {
        $this->pdo = $db->pdo();
        $this->queue = new Queue($db);
        $this->probe = new MediaProbe($config);
        $this->users = new Users($this->pdo);
        $this->botApi = new BotApi($config);
        $this->telegram = new TelegramLogin($config);
    }

    public function run(): void
    {
        $this->securityHeaders();

        $rawPath = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

        // Pretty URLs (/profile, /api/v1/health) are the primary form. The
        // bundled Docker nginx and deploy/nginx-*.conf snippets rewrite them
        // to /index.php?r=...; older query-string URLs remain supported.
        $routeParam = $_GET['r'] ?? null;
        if (is_string($routeParam) && $routeParam !== '') {
            $parts = parse_url($routeParam);
            $rawPath = is_array($parts) && isset($parts['path']) ? (string) $parts['path'] : $routeParam;
            if (is_array($parts) && isset($parts['query'])) {
                parse_str((string) $parts['query'], $extraQuery);
                $_GET = array_merge($_GET, $extraQuery);
            }
        }

        // Support /index.php/login style PATH_INFO when nginx forwards it.
        // This is applied after stripping a subpath below.

        $base = $this->config->basePath;
        if ($base !== '/' && ($rawPath === $base || $rawPath === $base . '/index.php')) {
            header('Location: ' . $this->url('/'), true, 303);
            exit;
        }
        $path = $rawPath;
        if ($base !== '/' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }
        if (str_starts_with($path, '/index.php')) {
            $path = substr($path, strlen('/index.php')) ?: '/';
        }
        $path = '/' . ltrim($path, '/');
        $path = rtrim($path, '/') ?: '/';
        $this->route = $path;
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        try {
            if ($path === '/health') {
                $this->health(false);
            }

            if (str_starts_with($path, '/api/v1/')) {
                $this->requireApiAuth();
                $this->routeApiV1($method, substr($path, 7));
                return;
            }

            $this->startSession();
            $this->validatePrincipal();
            $this->confineLimitedSession($path);

            if ($path === '/setup') {
                $this->handleSetup($method);
                return;
            }

            if ($path === '/telegram') {
                $this->handleTelegramLogin($method);
                return;
            }

            if ($path === '/google') {
                $this->startGoogleFlow();
                return;
            }

            if ($path === '/google/callback') {
                $this->handleGoogleCallback();
                return;
            }

            if ($path === '/metamask/nonce') {
                $this->metamaskNonce();
                return;
            }

            if ($path === '/metamask/callback') {
                $this->handleMetamaskCallback();
                return;
            }

            if ($path === '/') {
                if ($this->isAuthed()) {
                    if (!$this->telegramConfigured() && $this->isOwner()) {
                        header('Location: ' . $this->url('/setup'), true, 303);
                        exit;
                    }
                    $this->renderDashboard();
                } else {
                    $this->renderLogin();
                }
                return;
            }

            if ($path === '/channels' || str_starts_with($path, '/channels/')) {
                $channelPeer = str_starts_with($path, '/channels/')
                    ? trim(rawurldecode(substr($path, strlen('/channels/'))))
                    : null;
                if ($this->isOwner()) {
                    $this->requireOwnerPage();
                    // Old shared links (/channels?channel=<peer>) redirect to
                    // the canonical path form (/channels/<peer>).
                    if ($channelPeer === null && isset($_GET['channel']) && is_string($_GET['channel']) && trim($_GET['channel']) !== '') {
                        $query = $_GET;
                        unset($query['r'], $query['channel']);
                        $qs = http_build_query($query);
                        header('Location: ' . $this->url('/channels/' . rawurlencode(trim($_GET['channel']))) . ($qs !== '' ? '?' . $qs : ''), true, 303);
                        exit;
                    }
                    $this->renderRepost();
                    return;
                }
                if (!$this->isAuthed()) {
                    header('Location: ' . $this->url('/login'), true, 303);
                    exit;
                }
                if ($channelPeer !== null) {
                    // The path form belongs to the owner Channels page only.
                    header('Location: ' . $this->url('/channels'), true, 303);
                    exit;
                }
                $this->handleChannels($method);
                return;
            }

            // handleProfile decides (owner/pending/suspended aware), so no
            // isAuthed() gate here: pending/suspended users must still be
            // able to reach Profile to delete their account.
            if ($path === '/profile') {
                $this->handleProfile($method);
                return;
            }

            if ($path === '/users') {
                $this->requireOwnerPage();
                $this->handleUsers($method);
                return;
            }

            if ($path === '/logs') {
                $this->requireOwnerPage();
                $this->handleLogs($method);
                return;
            }

            if ($path === '/repost') {
                // Old URL: the page is now called Channels. Keep shared
                // links working, including the channel as a path segment.
                $query = $_GET;
                unset($query['r']);
                $channelPeer = isset($query['channel']) && is_string($query['channel']) ? trim($query['channel']) : '';
                unset($query['channel']);
                $qs = http_build_query($query);
                $target = $channelPeer !== '' ? '/channels/' . rawurlencode($channelPeer) : '/channels';
                header('Location: ' . $this->url($target) . ($qs !== '' ? '?' . $qs : ''), true, 303);
                exit;
            }

            if ($path === '/login') {
                if ($method === 'POST') {
                    $this->login();
                } else {
                    $this->renderLogin();
                }
                return;
            }

            if ($path === '/logout') {
                $this->requireCsrf();
                $this->logout();
                return;
            }

            if (str_starts_with($path, '/api/')) {
                $this->requireWebAuth();
                if ($method !== 'GET' && $method !== 'HEAD') {
                    $this->requireCsrf();
                }
                $this->routeWebApi($method, substr($path, 4));
                return;
            }

            $this->notFound();
        } catch (\Throwable $e) {
            $this->handleException($e);
        }
    }

    private function routeWebApi(string $method, string $path): void
    {
        if ($path === '/me' && $method === 'GET') {
            $user = $this->currentUser();
            Util::json([
                'authenticated' => true,
                'owner' => $this->isOwner(),
                'user' => $user === null ? null : $this->publicUser($user),
                'csrf' => $_SESSION['csrf'] ?? null,
            ]);
        }
        if ($path === '/stats' && $method === 'GET') {
            $this->stats();
        }
        if ($path === '/jobs' && $method === 'GET') {
            $this->listJobs();
        }
        if ($path === '/targets' && $method === 'GET') {
            $this->listTargets();
        }
        if ($path === '/jobs' && $method === 'POST') {
            $this->createUrlJob();
        }
        if (preg_match('#^/jobs/(\d+)$#', $path, $m) && $method === 'GET') {
            $job = $this->getOwnedJob((int) $m[1]);
            $job === null ? $this->error('Job not found', 404) : Util::json(['job' => $this->queue->publicJob($job)]);
        }
        if (preg_match('#^/jobs/(\d+)/cancel$#', $path, $m) && $method === 'POST') {
            $job = $this->getOwnedJob((int) $m[1]);
            try {
                $body = Util::readJsonBody();
            } catch (\Throwable) {
                $body = [];
            }
            $force = !empty($body['force']);
            $ok = $job !== null && $this->queue->cancel((int) $job['id'], $force);
            Util::json(['ok' => $ok], $ok ? 200 : 409);
        }
        if (preg_match('#^/jobs/(\d+)/retry$#', $path, $m) && $method === 'POST') {
            $job = $this->getOwnedJob((int) $m[1]);
            $ok = $job !== null && $this->queue->retry((int) $job['id']);
            Util::json(['ok' => $ok], $ok ? 200 : 409);
        }
        if (preg_match('#^/jobs/(\d+)$#', $path, $m) && $method === 'DELETE') {
            $job = $this->getOwnedJob((int) $m[1]);
            if ($job === null) {
                $this->error('Job not found', 404);
            }
            $status = (string) ($job['status'] ?? '');
            $active = in_array($status, Queue::ACTIVE_STATUSES, true);
            try {
                $body = Util::readJsonBody();
            } catch (\Throwable) {
                $body = [];
            }
            $force = !empty($body['force']);
            if ($active && !$force) {
                $this->error('Job is active. Cancel it first or use force delete.', 409);
            }
            if ($active && $force) {
                $this->queue->cancel((int) $job['id'], true);
            }
            $ok = $this->queue->delete((int) $job['id']);
            Util::json(['ok' => $ok], $ok ? 200 : 404);
        }
        if ($path === '/jobs' && $method === 'DELETE') {
            try {
                $body = Util::readJsonBody();
            } catch (\Throwable) {
                $body = [];
            }
            $status = isset($body['status']) ? trim((string) $body['status']) : null;
            $scope = isset($body['scope']) ? trim((string) $body['scope']) : 'terminal';
            $userId = $this->isOwner() ? null : $this->currentUserId();
            if ($status !== null && $status !== '' && !in_array($status, array_merge(Queue::ACTIVE_STATUSES, Queue::TERMINAL_STATUSES), true)) {
                $this->error('Invalid status', 422);
            }
            $onlyTerminal = $scope !== 'all';
            $deleted = $this->queue->deleteMany($status !== '' ? $status : null, $userId, $onlyTerminal);
            Util::json(['ok' => true, 'deleted' => $deleted]);
        }
        if (preg_match('#^/jobs/(\d+)/download$#', $path, $m) && $method === 'POST') {
            $this->requestJobDownload((int) $m[1]);
        }
        if (preg_match('#^/jobs/(\d+)/download$#', $path, $m) && $method === 'GET') {
            $this->jobDownloadStatus((int) $m[1]);
        }
        if (preg_match('#^/jobs/(\d+)/download/file$#', $path, $m) && $method === 'GET') {
            $this->serveJobDownload((int) $m[1]);
        }
        if ($path === '/repost/channels' && $method === 'GET') {
            $this->repostChannels();
        }
        if ($path === '/repost/duplicates' && $method === 'GET') {
            $this->repostDuplicates();
        }
        if ($path === '/repost/duplicates/scan' && $method === 'POST') {
            $this->startRepostDuplicateScan();
        }
        if ($path === '/logs' && $method === 'GET') {
            $this->requireOwnerApi();
            $this->logsApi();
        }
        if ($path === '/logs/clear' && $method === 'POST') {
            $this->requireOwnerApi();
            $this->clearLogApi();
        }
        if ($path === '/repost/browse' && $method === 'POST') {
            $this->requestRepostBrowseApi();
        }
        if ($path === '/repost/browse/more' && $method === 'POST') {
            $this->requestRepostBrowseMoreApi();
        }
        if (preg_match('#^/repost/browse/(-?\d+)$#', $path, $m) && $method === 'GET') {
            $this->repostBrowseStatus($m[1]);
        }
        if (preg_match('#^/repost/thumb/(-?\d+)/(\d+)$#', $path, $m) && $method === 'GET') {
            $this->serveRepostThumbnail($m[1], (int) $m[2]);
        }
        if ($path === '/repost' && $method === 'POST') {
            $this->createRepost();
        }
        if ($path === '/repost/reupload' && $method === 'POST') {
            $this->createReupload();
        }
        if ($path === '/uploads' && $method === 'POST') {
            $this->createUpload(false);
        }
        if (preg_match('#^/uploads/([a-f0-9]{32})$#', $path, $m) && $method === 'DELETE') {
            $this->deleteUpload($m[1]);
        }
        if (preg_match('#^/uploads/([a-f0-9]{32})/(\d+)$#', $path, $m) && $method === 'PUT') {
            $this->putChunk($m[1], (int) $m[2]);
        }
        if (preg_match('#^/uploads/([a-f0-9]{32})/complete$#', $path, $m) && $method === 'POST') {
            $this->completeUpload($m[1]);
        }
        $this->notFound();
    }

    private function routeApiV1(string $method, string $path): void
    {
        $this->apiMode = true;
        $path = '/' . ltrim($path, '/');
        if ($path === '/health' && $method === 'GET') {
            $this->health(true);
        }
        if ($path === '/jobs' && $method === 'POST') {
            $this->createUrlJob(true);
        }
        if ($path === '/jobs' && $method === 'GET') {
            $this->listJobs();
        }
        if ($path === '/targets' && $method === 'GET') {
            $this->listTargets();
        }
        if (preg_match('#^/jobs/(\d+)$#', $path, $m) && $method === 'GET') {
            $job = $this->queue->publicJob($this->queue->get((int) $m[1]));
            $job === null ? $this->error('Job not found', 404) : Util::json(['job' => $job]);
        }
        if (preg_match('#^/jobs/(\d+)/wait$#', $path, $m) && $method === 'GET') {
            $this->waitForJob((int) $m[1]);
        }
        if (preg_match('#^/jobs/(\d+)/cancel$#', $path, $m) && $method === 'POST') {
            try { $body = Util::readJsonBody(); } catch (\Throwable) { $body = []; }
            $force = !empty($body['force']);
            $ok = $this->queue->cancel((int) $m[1], $force);
            Util::json(['ok' => $ok], $ok ? 200 : 409);
        }
        if (preg_match('#^/jobs/(\d+)$#', $path, $m) && $method === 'DELETE') {
            $job = $this->queue->get((int) $m[1]);
            if ($job === null) { $this->error('Job not found', 404); }
            try { $body = Util::readJsonBody(); } catch (\Throwable) { $body = []; }
            $force = !empty($body['force']);
            $active = in_array((string)$job['status'], Queue::ACTIVE_STATUSES, true);
            if ($active && !$force) { $this->error('Job is active. Cancel it first or use force delete.', 409); }
            if ($active && $force) { $this->queue->cancel((int)$job['id'], true); }
            $ok = $this->queue->delete((int) $job['id']);
            Util::json(['ok' => $ok], $ok ? 200 : 404);
        }
        if ($path === '/jobs' && $method === 'DELETE') {
            try { $body = Util::readJsonBody(); } catch (\Throwable) { $body = []; }
            $status = isset($body['status']) ? trim((string) $body['status']) : null;
            $scope = isset($body['scope']) ? trim((string) $body['scope']) : 'terminal';
            $onlyTerminal = $scope !== 'all';
            $deleted = $this->queue->deleteMany($status !== '' ? $status : null, null, $onlyTerminal);
            Util::json(['ok' => true, 'deleted' => $deleted]);
        }
        if ($path === '/uploads' && $method === 'POST') {
            $this->createUpload(true);
        }
        if (preg_match('#^/uploads/([a-f0-9]{32})$#', $path, $m) && $method === 'DELETE') {
            $this->deleteUpload($m[1]);
        }
        if (preg_match('#^/uploads/([a-f0-9]{32})/(\d+)$#', $path, $m) && $method === 'PUT') {
            $this->putChunk($m[1], (int) $m[2]);
        }
        if (preg_match('#^/uploads/([a-f0-9]{32})/complete$#', $path, $m) && $method === 'POST') {
            $this->completeUpload($m[1]);
        }
        $this->notFound();
    }

    private function createUrlJob(bool $api = false): void
    {
        try {
            $body = Util::readJsonBody();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage(), 422);
        }
        $url = trim((string) ($body['url'] ?? $body['source'] ?? ''));
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            $this->error('A valid http(s) URL is required', 422);
        }
        $type = strtolower((string) ($body['type'] ?? 'auto'));
        if (!in_array($type, ['auto', 'url', 'ytdlp', 'youtube'], true)) {
            $this->error('type must be auto, url or ytdlp', 422);
        }
        $auto = $type === 'auto';
        if ($type === 'youtube') {
            // Backwards-compatible alias for API clients.
            $type = 'ytdlp';
        }
        if ($type === 'auto') {
            $type = Util::isYoutubeUrl($url) ? 'ytdlp' : 'url';
        }
        if ($type === 'ytdlp' && !$this->config->allowYtdlp) {
            $this->error('yt-dlp downloads are disabled (ALLOW_YTDLP=false)', 422);
        }

        if (!$api) {
            $scopeId = $this->currentUserId();
            if ($scopeId === null) {
                $this->error('unauthorized', 401);
            }
        } else {
            $scopeId = 0;
        }

        $target = $this->normalizeTargets($body['target'] ?? '');
        if ($scopeId === 0) {
            if ($target === '') {
                $target = $this->normalizeTargets($this->config->defaultTarget);
            }
            if ($target === '') {
                $this->error('No target configured', 422);
            }
        } else {
            if ($target === '') {
                $this->error('Select one of your channels first', 422);
            }
            $target = $this->assertTargetsAllowed($target, $scopeId);
        }
        if ($this->queue->activeCount($scopeId === 0 ? null : $scopeId) >= $this->config->maxQueue) {
            $this->error('Queue is full', 429);
        }

        $caption = mb_substr(trim((string) ($body['caption'] ?? '')), 0, 1024);
        $kind = strtolower((string) ($body['kind'] ?? 'auto'));
        if (!in_array($kind, ['auto', 'video', 'audio', 'document', 'gif'], true)) {
            $this->error('kind must be auto, video, audio, document or gif', 422);
        }
        $parseMode = strtolower((string) ($body['parse_mode'] ?? 'text'));
        if (!in_array($parseMode, ['text', 'html', 'markdown'], true)) {
            $this->error('parse_mode must be text, html or markdown', 422);
        }
        $idempotencyKey = trim((string) ($body['idempotency_key'] ?? ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '')));
        if ($idempotencyKey !== '' && strlen($idempotencyKey) > 128) {
            $this->error('Idempotency key is too long', 422);
        }

        $id = $this->queue->enqueue([
            'source_type' => $type,
            'source_ref' => $url,
            'source_meta' => $auto ? ['auto' => true] : [],
            'target_peer' => $target,
            'caption' => $caption,
            'kind' => $kind,
            'parse_mode' => $parseMode,
            'requested_by' => $api ? 'api' : $this->requestedBy(),
            'user_id' => $scopeId,
            'idempotency_key' => $idempotencyKey,
        ]);
        $job = $this->queue->publicJob($this->queue->get($id));
        Util::json(['id' => $id, 'job' => $job], 202);
    }

    /**
     * Queue staging of a finished job's file on the worker (the Bot API
     * download cap is 20 MB, files here can be 2 GB). The worker picks
     * the request up within a couple of seconds; the browser then polls
     * the status endpoint and fetches /download/file once ready.
     */
    private function requestJobDownload(int $id): void
    {
        $job = $this->getOwnedJob($id);
        if ($job === null) {
            $this->error('Job not found', 404);
        }
        $fileId = trim((string) ($job['file_id'] ?? ''));
        if ($fileId === '') {
            $this->error('This job has no downloadable file (no file_id).', 409);
        }

        $stagedPath = DownloadService::pathFor($this->config, $id);
        $existing = $this->queue->getDownload($id);
        if ($existing !== null && !hash_equals((string) $existing['file_id'], $fileId) && is_file($stagedPath)) {
            // The job was re-run and produced a different file; a staged
            // partial of the old one must not be resumed into the new.
            @unlink($stagedPath);
        }

        $row = $this->queue->requestDownload($job, $this->currentUserId() ?? 0);
        $heartbeat = $this->queue->getMeta('daemon_heartbeat');
        $daemonAlive = $heartbeat !== null && (time() - (int) $heartbeat) < 15;
        Util::json([
            'ok' => true,
            'daemon_alive' => $daemonAlive,
            'download' => $this->queue->publicDownload($row),
        ], (string) $row['status'] === 'ready' ? 200 : 202);
    }

    private function jobDownloadStatus(int $id): void
    {
        if ($this->getOwnedJob($id) === null) {
            $this->error('Job not found', 404);
        }
        Util::json(['download' => $this->queue->publicDownload($this->queue->getDownload($id))]);
    }

    /**
     * Serve the staged file once. A full-body serve deletes the staged
     * file and request row afterwards (ranges and aborted transfers
     * keep them so the browser can resume).
     */
    private function serveJobDownload(int $id): never
    {
        $job = $this->getOwnedJob($id);
        if ($job === null) {
            $this->error('Job not found', 404);
        }
        $row = $this->queue->getDownload($id);
        if ($row === null || (string) $row['status'] !== 'ready') {
            $this->error('Download is not ready yet.', 409);
        }
        $path = DownloadService::pathFor($this->config, $id);
        $size = is_file($path) ? (int) @filesize($path) : 0;
        if ($size <= 0) {
            $this->queue->deleteDownload($id);
            $this->error('Staged file is gone. Request the download again.', 410);
        }

        $name = Util::safeFilename(
            (string) (($row['file_name'] ?? '') !== '' ? $row['file_name'] : ($job['file_name'] ?? '')),
            'job-' . $id . '-file',
        );
        $mime = (string) ($row['mime'] ?? $job['mime'] ?? '') ?: 'application/octet-stream';

        $start = 0;
        $end = $size - 1;
        $status = 200;
        $range = trim((string) ($_SERVER['HTTP_RANGE'] ?? ''));
        if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m)) {
            if ($m[1] === '' && $m[2] !== '') {
                $start = max(0, $size - (int) $m[2]);
            } else {
                $start = (int) $m[1];
                $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
            }
            if ($start > $end || $start >= $size) {
                http_response_code(416);
                header('Content-Range: bytes */' . $size);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['error' => 'range_not_satisfiable']);
                exit;
            }
            $status = 206;
        }
        $length = $end - $start + 1;

        $fallbackName = str_replace('"', '_', (string) preg_replace('/[^\x20-\x7E]/', '_', $name));
        http_response_code($status);
        header('Content-Type: ' . $mime);
        header('Content-Disposition: attachment; filename="' . $fallbackName . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Content-Length: ' . $length);
        header('Accept-Ranges: bytes');
        header('Cache-Control: private, no-store');
        if ($status === 206) {
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            $this->queue->deleteDownload($id);
            $this->error('Staged file is gone. Request the download again.', 410);
        }
        @set_time_limit(0);
        fseek($handle, $start);
        $remaining = $length;
        $complete = true;
        while ($remaining > 0) {
            $chunk = fread($handle, (int) min(1048576, $remaining));
            if ($chunk === false || $chunk === '') {
                $complete = false;
                break;
            }
            echo $chunk;
            if (ob_get_level() > 0) {
                @ob_flush();
            }
            flush();
            $remaining -= strlen($chunk);
            if (connection_aborted() === true) {
                $complete = false;
                break;
            }
        }
        fclose($handle);

        if ($status === 200 && $complete && $remaining === 0) {
            @unlink($path);
            $this->queue->deleteDownload($id);
        }
        exit;
    }

    // ------------------------------------------------------------------
    // Repost page (owner only): browse a bot channel's media posts
    // (worker snapshot), then re-post a selected one to other bot
    // channels through the normal telegram-media job path — the file
    // is copied inside Telegram by file_id, never re-uploaded.
    // ------------------------------------------------------------------

    private function repostChannels(): void
    {
        $this->requireOwnerApi();
        Util::json(['channels' => $this->queue->listTargets()]);
    }

    /** Queue a fresh browse of every known bot channel for duplicate detection. */
    private function startRepostDuplicateScan(): void
    {
        $this->requireOwnerApi();
        $targets = $this->queue->listTargets();
        if ($targets === []) {
            $this->error('No bot channels found. Add the bot as a channel admin first.', 409);
        }
        $queued = [];
        foreach ($targets as $target) {
            $row = $this->queue->requestRepostBrowse(
                (string) $target['peer_id'],
                (string) $target['title'],
                $target['username'] !== null && $target['username'] !== '' ? (string) $target['username'] : null,
                true,
                'full',
            );
            $queued[] = $this->queue->publicRepostBrowse($row);
        }
        $this->queue->setMeta('duplicate_scan_requested_at', (string) time());
        $this->queue->setMeta('duplicate_scan_targets', (string) count($targets));
        Util::json([
            'ok' => true,
            'queued' => count($queued),
            'scanning' => true,
            'scan_requested_at' => time(),
            'channels' => $queued,
        ], 202);
    }

    /**
     * Group media posts from every ready channel snapshot by Bot API
     * file_unique_id. Unlike file_id, file_unique_id is stable for the
     * same file across chats and bots, so it is the right duplicate key.
     */
    private function repostDuplicates(): void
    {
        $this->requireOwnerApi();
        $targets = $this->queue->listTargets();
        $targetByPeer = [];
        foreach ($targets as $target) {
            $targetByPeer[(string) $target['peer_id']] = $target;
        }

        $rows = $this->queue->listRepostBrowses();
        $channels = [];
        $seenPeers = [];
        $groups = [];
        $statusCounts = [
            'ready' => 0,
            'queued' => 0,
            'fetching' => 0,
            'failed' => 0,
            'not_scanned' => 0,
        ];
        $postsScanned = 0;

        foreach ($rows as $row) {
            $peerId = (string) $row['peer_id'];
            $seenPeers[$peerId] = true;
            $browse = $this->queue->publicRepostBrowse($row);
            $status = (string) $row['status'];
            if (!isset($statusCounts[$status])) {
                $status = 'failed';
            }
            $statusCounts[$status]++;
            $channels[] = [
                'peer_id' => $peerId,
                'title' => (string) ($targetByPeer[$peerId]['title'] ?? $row['title'] ?? $peerId),
                'username' => $targetByPeer[$peerId]['username'] ?? ($row['username'] ?? null),
                'status' => $status,
                'tracked' => isset($targetByPeer[$peerId]),
                'posts' => count($browse['posts'] ?? []),
                'has_more' => (bool) ($browse['has_more'] ?? false),
                'error' => $browse['error'] ?? null,
                'updated_at' => (int) ($browse['updated_at'] ?? 0),
            ];
            // Include posts from a queued/fetching snapshot too: a bulk
            // scan preserves the previous posts until the worker finishes,
            // so grouped results stay visible while every channel refreshes.
            foreach ($browse['posts'] as $post) {
                if (!is_array($post)) {
                    continue;
                }
                $postsScanned++;
                $fileUniqueId = trim((string) ($post['file_unique_id'] ?? ''));
                if ($fileUniqueId === '') {
                    // Without a stable unique id we cannot safely group a file.
                    continue;
                }
                $messageId = (int) ($post['message_id'] ?? 0);
                $name = trim((string) ($post['name'] ?? ''));
                $occurrence = [
                    'peer_id' => $peerId,
                    'channel_title' => (string) ($targetByPeer[$peerId]['title'] ?? $row['title'] ?? $peerId),
                    'channel_username' => $targetByPeer[$peerId]['username'] ?? ($row['username'] ?? null),
                    'message_id' => $messageId,
                    'name' => $name,
                    'kind' => (string) ($post['kind'] ?? 'document'),
                    'mime' => $post['mime'] ?? null,
                    'size' => (int) ($post['size'] ?? 0),
                    'date' => (int) ($post['date'] ?? 0),
                    'caption' => (string) ($post['caption'] ?? ''),
                    'thumb' => (string) ($post['thumb'] ?? ''),
                    'file_id' => (string) ($post['file_id'] ?? ''),
                    'file_unique_id' => $fileUniqueId,
                ];
                if (!isset($groups[$fileUniqueId])) {
                    $groups[$fileUniqueId] = [
                        'file_unique_id' => $fileUniqueId,
                        'name' => '',
                        'kind' => $occurrence['kind'],
                        'mime' => $occurrence['mime'],
                        'size' => 0,
                        'channel_count' => 0,
                        'copies' => 0,
                        'channels' => [],
                        'occurrences' => [],
                    ];
                }
                $group = &$groups[$fileUniqueId];
                if ($group['name'] === '' && $name !== '') {
                    $group['name'] = $name;
                }
                if ($occurrence['size'] > $group['size']) {
                    $group['size'] = $occurrence['size'];
                }
                $group['channels'][$peerId] = true;
                $group['occurrences'][] = $occurrence;
                unset($group);
            }
        }

        foreach ($targets as $target) {
            $peerId = (string) $target['peer_id'];
            if (isset($seenPeers[$peerId])) {
                continue;
            }
            $statusCounts['not_scanned']++;
            $channels[] = [
                'peer_id' => $peerId,
                'title' => (string) $target['title'],
                'username' => $target['username'],
                'status' => 'not_scanned',
                'tracked' => true,
                'posts' => 0,
                'has_more' => false,
                'error' => null,
                'updated_at' => 0,
            ];
        }

        $duplicates = [];
        foreach ($groups as $group) {
            if (count($group['occurrences']) < 2) {
                continue;
            }
            $group['channel_count'] = count($group['channels']);
            $group['copies'] = count($group['occurrences']);
            if ($group['name'] === '') {
                $group['name'] = 'media-' . mb_substr($group['file_unique_id'], 0, 8);
            }
            unset($group['channels']);
            usort($group['occurrences'], static function (array $a, array $b): int {
                $byChannel = strcasecmp((string) $a['channel_title'], (string) $b['channel_title']);
                return $byChannel !== 0 ? $byChannel : ((int) $a['message_id'] <=> (int) $b['message_id']);
            });
            $duplicates[] = $group;
        }
        usort($duplicates, static fn (array $a, array $b): int => (
            [$b['copies'], $b['channel_count'], $b['size'], $a['name']]
            <=> [$a['copies'], $a['channel_count'], $a['size'], $b['name']]
        ));

        usort($channels, static fn (array $a, array $b): int => strcasecmp((string) $a['title'], (string) $b['title']));
        $scanRequestedAt = $this->queue->getMeta('duplicate_scan_requested_at');
        Util::json([
            'groups' => $duplicates,
            'channels' => $channels,
            'summary' => [
                'channels' => count($channels),
                'ready_channels' => $statusCounts['ready'],
                'queued_channels' => $statusCounts['queued'],
                'fetching_channels' => $statusCounts['fetching'],
                'failed_channels' => $statusCounts['failed'],
                'not_scanned_channels' => $statusCounts['not_scanned'],
                'scanning' => $statusCounts['queued'] > 0 || $statusCounts['fetching'] > 0,
                'scan_requested_at' => $scanRequestedAt !== null ? (int) $scanRequestedAt : null,
                'posts_scanned' => $postsScanned,
                'duplicate_groups' => count($duplicates),
                'duplicate_posts' => array_sum(array_map(static fn (array $g): int => $g['copies'], $duplicates)),
            ],
            'identifier' => 'file_unique_id',
        ]);
    }

    /** @return array{peer_id:string,title:string,username:?string}|null */
    private function targetByPeer(string $peerId): ?array
    {
        foreach ($this->queue->listTargets() as $target) {
            if ((string) $target['peer_id'] === $peerId) {
                return $target;
            }
        }
        return null;
    }

    private function requestRepostBrowseApi(): void
    {
        $this->requireOwnerApi();
        try {
            $body = Util::readJsonBody();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage(), 422);
        }
        $peerId = trim((string) ($body['peer_id'] ?? ''));
        $target = $peerId !== '' ? $this->targetByPeer($peerId) : null;
        if ($target === null) {
            $this->error('Unknown channel. Pick one of the listed bot channels.', 422);
        }
        $row = $this->queue->requestRepostBrowse(
            (string) $target['peer_id'],
            (string) $target['title'],
            $target['username'] !== null && $target['username'] !== '' ? (string) $target['username'] : null,
        );
        Util::json(
            ['browse' => $this->queue->publicRepostBrowse($row)],
            in_array((string) ($row['status'] ?? ''), ['ready'], true) ? 200 : 202,
        );
    }

    private function requestRepostBrowseMoreApi(): void
    {
        $this->requireOwnerApi();
        try {
            $body = Util::readJsonBody();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage(), 422);
        }
        $peerId = trim((string) ($body['peer_id'] ?? ''));
        if ($peerId === '' || $this->targetByPeer($peerId) === null) {
            $this->error('Unknown channel. Pick one of the listed bot channels.', 422);
        }
        $row = $this->queue->requestRepostBrowseMore($peerId);
        if ($row === null) {
            $this->error('No older posts to load. Browse the channel first.', 409);
        }
        Util::json(
            ['browse' => $this->queue->publicRepostBrowse($row)],
            in_array((string) ($row['status'] ?? ''), ['ready'], true) ? 200 : 202,
        );
    }

    private function repostBrowseStatus(string $peerId): void
    {
        $this->requireOwnerApi();
        if ($this->targetByPeer($peerId) === null) {
            $this->error('Unknown channel.', 404);
        }
        Util::json(['browse' => $this->queue->publicRepostBrowse($this->queue->getRepostBrowse($peerId))]);
    }

    private function serveRepostThumbnail(string $peerId, int $messageId): void
    {
        $this->requireOwnerApi();
        $browse = $this->queue->publicRepostBrowse($this->queue->getRepostBrowse($peerId));
        $thumb = '';
        if ($browse !== null && ($browse['status'] ?? '') === 'ready') {
            foreach (($browse['posts'] ?? []) as $post) {
                if (is_array($post) && (int) ($post['message_id'] ?? 0) === $messageId) {
                    $thumb = (string) ($post['thumb'] ?? '');
                    break;
                }
            }
        }
        if (!preg_match('/^[a-f0-9]{32}\.jpg$/', $thumb)) {
            $this->error('No preview for this post.', 404);
        }
        $path = rtrim($this->config->thumbDir, '/') . '/' . $thumb;
        if (!is_file($path)) {
            $this->error('Preview not available.', 404);
        }
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . (string) filesize($path));
        header('Cache-Control: private, max-age=3600');
        readfile($path);
        exit;
    }

    /**
     * Resolve and validate the posts named in a repost request
     * (message_ids list, or legacy singular message_id) against a
     * ready browse snapshot. Calls $this->error() (exits) on failure.
     *
     * @param array<string,mixed> $body
     * @param array<string,mixed> $browse
     * @return list<array<string,mixed>>
     */
    private function repostSelectedPosts(array $body, array $browse): array
    {
        $messageIds = [];
        foreach ((array) ($body['message_ids'] ?? []) as $rawId) {
            $mid = (int) $rawId;
            if ($mid > 0) {
                $messageIds[$mid] = $mid;
            }
        }
        if ($messageIds === [] && (int) ($body['message_id'] ?? 0) > 0) {
            $messageIds = [(int) $body['message_id']];
        }
        if ($messageIds === []) {
            $this->error('Select at least one post.', 422);
        }
        if (count($messageIds) > 50) {
            $this->error('Select at most 50 posts at a time.', 422);
        }

        $postsById = [];
        foreach (($browse['posts'] ?? []) as $candidate) {
            if (is_array($candidate)) {
                $postsById[(int) ($candidate['message_id'] ?? 0)] = $candidate;
            }
        }
        $selected = [];
        foreach ($messageIds as $mid) {
            $post = $postsById[$mid] ?? null;
            if ($post === null || (string) ($post['file_id'] ?? '') === '' || (int) ($post['size'] ?? 0) <= 0) {
                $this->error("Post #{$mid} is not in the loaded snapshot. Refresh the channel posts and try again.", 422);
            }
            $selected[] = $post;
        }
        return $selected;
    }

    private function createRepost(): void
    {
        $this->requireOwnerApi();
        try {
            $body = Util::readJsonBody();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage(), 422);
        }
        $sourcePeer = trim((string) ($body['source_peer'] ?? ''));
        if ($this->targetByPeer($sourcePeer) === null) {
            $this->error('Unknown source channel.', 422);
        }
        $browse = $this->queue->publicRepostBrowse($this->queue->getRepostBrowse($sourcePeer));
        if ($browse === null || ($browse['status'] ?? '') !== 'ready') {
            $this->error('Browse the source channel first so its posts are loaded.', 409);
        }

        $selected = $this->repostSelectedPosts($body, $browse);

        $known = [];
        foreach ($this->queue->listTargets() as $target) {
            $known[(string) $target['peer_id']] = true;
        }
        $rawTargets = $body['targets'] ?? [];
        if (!is_array($rawTargets)) {
            $rawTargets = [$rawTargets];
        }
        $destinations = [];
        foreach ($rawTargets as $raw) {
            $peer = trim((string) $raw);
            if ($peer === '' || $peer === $sourcePeer || !isset($known[$peer]) || isset($destinations[$peer])) {
                continue;
            }
            $destinations[$peer] = $peer;
            if (count($destinations) >= 20) {
                break;
            }
        }
        if ($destinations === []) {
            // No destination selected: re-post to the source channel itself.
            $destinations = [$sourcePeer];
        }

        $keepCaption = (($body['keep_caption'] ?? true) !== false);
        $targetPeer = implode(', ', array_values($destinations));
        $ids = [];
        foreach ($selected as $post) {
            $kind = (string) ($post['kind'] ?? 'document');
            if (!in_array($kind, ['video', 'audio', 'document', 'gif'], true)) {
                $kind = 'document';
            }
            $meta = [
                'file_id' => (string) $post['file_id'],
                'file_unique_id' => $post['file_unique_id'] ?? null,
                'name' => Util::safeFilename((string) ($post['name'] ?? 'media'), 'media'),
                'mime' => (string) ($post['mime'] ?? 'application/octet-stream'),
                'size' => (int) $post['size'],
                'protected' => (bool) ($post['protected'] ?? false),
                'kind' => $kind,
            ];
            foreach (['duration', 'width', 'height', 'title', 'performer'] as $field) {
                if (isset($post[$field]) && $post[$field] !== '') {
                    $meta[$field] = $post[$field];
                }
            }

            $ids[] = $this->queue->enqueue([
                'source_type' => 'telegram',
                'source_ref' => (string) $post['file_id'],
                'source_meta' => $meta,
                'target_peer' => $targetPeer,
                'caption' => $keepCaption
                    ? mb_substr((string) ($post['caption'] ?? ''), 0, 1024)
                    : '',
                'kind' => $kind,
                'requested_by' => $this->requestedBy(),
                'user_id' => 0,
                'file_name' => $meta['name'],
                'file_size' => (int) $post['size'],
                'total_bytes' => (int) $post['size'],
                'mime' => $meta['mime'],
                'duration' => isset($meta['duration']) ? (int) $meta['duration'] : null,
                'width' => isset($meta['width']) ? (int) $meta['width'] : null,
                'height' => isset($meta['height']) ? (int) $meta['height'] : null,
                'available_at' => time() + 1,
            ]);
        }
        Util::json([
            'ok' => true,
            'id' => $ids[0],
            'ids' => $ids,
            'count' => count($ids),
            'job' => $this->queue->publicJob($this->queue->get($ids[0])),
        ], 202);
    }

    /**
     * Queue a fresh re-upload of selected posts back into the same
     * channel: the worker downloads each file, uploads it again
     * through the normal local pipeline (new thumbnail generated),
     * then deletes the original post.
     */
    private function createReupload(): void
    {
        $this->requireOwnerApi();
        try {
            $body = Util::readJsonBody();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage(), 422);
        }
        $sourcePeer = trim((string) ($body['source_peer'] ?? ''));
        if ($this->targetByPeer($sourcePeer) === null) {
            $this->error('Unknown source channel.', 422);
        }
        $browse = $this->queue->publicRepostBrowse($this->queue->getRepostBrowse($sourcePeer));
        if ($browse === null || ($browse['status'] ?? '') !== 'ready') {
            $this->error('Browse the source channel first so its posts are loaded.', 409);
        }
        $selected = $this->repostSelectedPosts($body, $browse);

        $ids = [];
        foreach ($selected as $index => $post) {
            $mime = (string) ($post['mime'] ?? 'application/octet-stream');
            $kind = (string) ($post['kind'] ?? 'document');
            if ($kind === 'document' && str_starts_with(strtolower($mime), 'video/')) {
                // Videos stored as documents carry no preview; upload
                // them as videos so Telegram generates a thumbnail.
                $kind = 'video';
            }
            if (!in_array($kind, ['video', 'audio', 'document', 'gif'], true)) {
                $kind = 'document';
            }
            $meta = [
                'peer_id' => $sourcePeer,
                'message_id' => (int) $post['message_id'],
                'file_id' => (string) $post['file_id'],
                'name' => Util::safeFilename((string) ($post['name'] ?? 'media'), 'media'),
                'mime' => $mime,
                'size' => (int) $post['size'],
                'kind' => $kind,
            ];
            foreach (['duration', 'width', 'height', 'title', 'performer'] as $field) {
                if (isset($post[$field]) && $post[$field] !== '') {
                    $meta[$field] = $post[$field];
                }
            }

            $ids[] = $this->queue->enqueue([
                'source_type' => 'reupload',
                'source_ref' => (string) $post['file_id'],
                'source_meta' => $meta,
                'target_peer' => $sourcePeer,
                'caption' => mb_substr((string) ($post['caption'] ?? ''), 0, 1024),
                'kind' => $kind,
                'requested_by' => $this->requestedBy(),
                'user_id' => 0,
                'file_name' => $meta['name'],
                'file_size' => (int) $post['size'],
                'total_bytes' => (int) $post['size'],
                'mime' => $mime,
                'duration' => isset($meta['duration']) ? (int) $meta['duration'] : null,
                'width' => isset($meta['width']) ? (int) $meta['width'] : null,
                'height' => isset($meta['height']) ? (int) $meta['height'] : null,
                'available_at' => time() + 1 + $index,
            ]);
        }
        Util::json([
            'ok' => true,
            'id' => $ids[0],
            'ids' => $ids,
            'count' => count($ids),
            'job' => $this->queue->publicJob($this->queue->get($ids[0])),
        ], 202);
    }

    private function renderRepost(): void
    {
        $base = htmlspecialchars($this->config->basePath === '/' ? '' : $this->config->basePath, ENT_QUOTES);
        $csrf = htmlspecialchars((string) ($_SESSION['csrf'] ?? ''), ENT_QUOTES);
        $bot = $this->botApi->getMe();
        $botName = is_array($bot) && (string) ($bot['username'] ?? '') !== '' ? '@' . (string) $bot['username'] : 'the bot';
        $siteNav = $this->renderSiteNav('/channels');
        header('Content-Type: text/html; charset=utf-8');
        echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>TG Uploader · Channels</title>
<script src="{$base}/assets/theme.js"></script>
<link rel="stylesheet" href="{$base}/assets/app.css">
<link rel="icon" href="{$base}/assets/favicon.svg" type="image/svg+xml">
</head>
<body data-base="{$base}" data-csrf="{$csrf}">
{$siteNav}
<main class="login-card setup-card setup-wide repost-page">
  <div class="setup-head">
    <div>
      <h1>Channels</h1>
      <p class="muted">Pick a channel {$botName} can see and press <strong>Browse posts</strong> — a window opens with the channel list on the left and its recent media posts on the right. Tick posts and destination channels, then re-post. Files are copied inside Telegram by their stored file_id — nothing is downloaded or re-uploaded, so it is instant even for large files.</p>
    </div>
    <div class="repost-head-actions">
      <button type="button" id="duplicatesOpen" class="ghost">Duplicate files</button>
    </div>
  </div>

  <h2>Bot channels</h2>
  <div id="repostChannels" class="repost-channels">
    <p class="muted">Loading channels…</p>
  </div>
  <div id="toast" class="toast" hidden></div>
</main>

<div class="modal-backdrop" id="repostModal" hidden>
  <div class="modal-card" role="dialog" aria-modal="true" aria-label="Repost media">
    <div class="modal-head">
      <div>
        <h2 id="repostModalTitle">Repost media</h2>
        <p class="muted" id="repostSourceMeta"></p>
      </div>
      <button type="button" id="repostClose" class="ghost tiny">✕ Close</button>
    </div>

    <div class="repost-modal-body">
      <aside class="repost-modal-left">
        <h3>Re-post to</h3>
        <select id="repostTargets" class="repost-targets-select" multiple aria-label="Destination channels"></select>
        <p class="muted repost-targets-hint">Ctrl+click (⌘ on Mac) to select several channels.</p>
        <label class="repost-keep"><input type="checkbox" id="repostKeepCaption" checked> Keep the original caption</label>
      </aside>

      <section class="repost-modal-main">
        <div class="setup-head">
          <h3 id="repostSourceTitle">Posts</h3>
          <div class="repost-head-actions">
            <button type="button" id="repostSelectAll" class="ghost tiny">Select all</button>
            <button type="button" id="repostSelectNone" class="ghost tiny">Clear</button>
            <button type="button" id="repostRefresh" class="ghost tiny">Refresh posts</button>
          </div>
        </div>
        <p id="repostPostsStatus" class="muted" role="status"></p>
        <div id="repostPosts" class="repost-posts"></div>
        <button type="button" id="repostLoadMore" class="ghost repost-load-more" hidden>Load more</button>
      </section>
    </div>

    <div class="modal-foot">
      <span id="repostSummary" class="muted"></span>
      <button type="button" id="repostReupload" class="ghost" disabled>Re-upload</button>
      <button type="button" id="repostSubmit" disabled>Re-post selected posts</button>
    </div>
  </div>
</div>

<div class="modal-backdrop" id="duplicatesModal" hidden>
  <div class="modal-card duplicates-modal" role="dialog" aria-modal="true" aria-label="Duplicate files">
    <div class="modal-head">
      <div>
        <h2>Duplicate files</h2>
        <p class="muted">Same file found in more than one channel snapshot, grouped by its stable <code>file_unique_id</code>.</p>
      </div>
      <button type="button" id="duplicatesClose" class="ghost tiny">✕ Close</button>
    </div>
    <div class="duplicates-toolbar">
      <button type="button" id="duplicatesScan" class="button">Scan all channels</button>
      <button type="button" id="duplicatesRefresh" class="ghost">Refresh results</button>
      <span id="duplicatesStatus" class="muted" role="status"></span>
    </div>
    <div class="repost-modal-body duplicates-body">
      <aside class="repost-modal-left">
        <h3>Scan status</h3>
        <div id="duplicatesChannels" class="duplicates-channels"></div>
      </aside>
      <section class="repost-modal-main">
        <div class="setup-head">
          <h3>Grouped duplicates</h3>
          <span id="duplicatesSummary" class="muted"></span>
        </div>
        <div id="duplicatesGroups" class="repost-posts duplicates-groups"></div>
      </section>
    </div>
    <div class="modal-foot">
      <span class="muted">Copies are listed like channel posts; each group shares one file_unique_id.</span>
      <button type="button" id="duplicatesDone" class="ghost">Done</button>
    </div>
  </div>
</div>
<script src="{$base}/assets/repost.js" defer></script>
</body>
</html>
HTML;
        exit;
    }

    private function listJobs(): void
    {
        $limit = (int) ($_GET['limit'] ?? 50);
        $offset = max(0, (int) ($_GET['offset'] ?? 0));
        $status = isset($_GET['status']) ? trim((string) $_GET['status']) : null;
        if ($status === '') {
            $status = null;
        }
        $userId = $this->isOwner() ? null : $this->currentUserId();
        $total = $this->queue->count($status, $userId);
        $jobs = array_map(fn (array $job) => $this->queue->publicJob($job), $this->queue->list($limit, $status, $offset, $userId));
        $nextOffset = $offset + count($jobs);
        Util::json([
            'jobs' => $jobs,
            'stats' => $this->queue->stats($userId),
            'paging' => [
                'offset' => $offset,
                'limit' => max(1, min($limit, 200)),
                'total' => $total,
                'next_offset' => $nextOffset < $total ? $nextOffset : null,
                'prev_offset' => $offset > 0 ? max(0, $offset - max(1, min($limit, 200))) : null,
            ],
        ]);
    }

    private function listTargets(): void
    {
        if ($this->isOwner()) {
            Util::json([
                'targets' => $this->queue->listTargets(),
                'default_target' => $this->normalizeTargets($this->config->defaultTarget),
            ]);
        }
        $user = $this->currentUser();
        if ($user === null) {
            Util::json(['targets' => [], 'default_target' => '']);
        }
        Util::json([
            'targets' => $this->users->readyTargets((int) $user['id']),
            'default_target' => '',
        ]);
    }

    private function normalizeTargets(mixed $value): string
    {
        $items = is_array($value) ? $value : preg_split('/[\s,;]+/', (string) $value);
        $unique = [];
        foreach ($items ?: [] as $item) {
            if (!is_string($item) && !is_int($item)) {
                continue;
            }
            $item = trim((string) $item);
            if ($item === '') {
                continue;
            }
            $unique[strtolower($item)] ??= $item;
            if (count($unique) >= 20) {
                break;
            }
        }
        return implode(', ', array_values($unique));
    }

    private function stats(): void
    {
        $heartbeat = $this->queue->getMeta('daemon_heartbeat');
        $age = $heartbeat !== null ? time() - (int) $heartbeat : null;
        $userId = $this->isOwner() ? null : $this->currentUserId();
        $targets = $this->isOwner() ? $this->queue->listTargets() : $this->users->readyTargets((int) ($this->currentUserId() ?? 0));
        Util::json([
            'stats' => $this->queue->stats($userId),
            'daemon' => [
                'heartbeat' => $heartbeat !== null ? (int) $heartbeat : null,
                'age' => $age,
                'alive' => $age !== null && $age < 15,
            ],
            'config' => [
                'max_file_bytes' => $this->config->maxFileBytes,
                'chunk_size' => $this->config->chunkSize,
                'default_target' => $this->isOwner() ? $this->config->defaultTarget : '',
                'allow_ytdlp' => $this->config->allowYtdlp,
                'allow_youtube' => $this->config->allowYtdlp,
                'auto_remux' => $this->config->autoRemux,
                'auto_transcode' => $this->config->autoTranscode,
                'split_large' => $this->config->splitLarge,
                'owner' => $this->isOwner(),
                'has_targets' => $targets !== [],
            ],
        ]);
    }

    private function createUpload(bool $api): void
    {
        try {
            $body = Util::readJsonBody();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage(), 422);
        }
        $name = Util::safeFilename(trim((string) ($body['name'] ?? '')), 'upload.bin');
        $size = (int) ($body['size'] ?? 0);
        if ($name === '' || $size <= 0) {
            $this->error('name and size are required', 422);
        }
        $sourceLimit = $this->config->maxSourceBytes();
        if ($size > $sourceLimit) {
            $this->error('File exceeds the configured maximum of ' . Util::formatBytes($this->config->maxFileBytes), 413);
        }
        $scopeId = $api ? 0 : $this->currentUserId();
        if ($scopeId === null) {
            $this->error('unauthorized', 401);
        }
        $target = $this->normalizeTargets($body['target'] ?? '');
        if ($scopeId === 0) {
            if ($target === '') {
                $target = $this->normalizeTargets($this->config->defaultTarget);
            }
            if ($target === '') {
                $this->error('No target configured', 422);
            }
        } else {
            if ($target === '') {
                $this->error('Select one of your channels first', 422);
            }
            $target = $this->assertTargetsAllowed($target, $scopeId);
        }
        $caption = mb_substr(trim((string) ($body['caption'] ?? '')), 0, 1024);
        $kind = strtolower((string) ($body['kind'] ?? 'auto'));
        if (!in_array($kind, ['auto', 'video', 'audio', 'document', 'gif'], true)) {
            $this->error('kind must be auto, video, audio, document or gif', 422);
        }
        $parseMode = strtolower((string) ($body['parse_mode'] ?? 'text'));
        if (!in_array($parseMode, ['text', 'html', 'markdown'], true)) {
            $this->error('parse_mode must be text, html or markdown', 422);
        }
        $mime = trim((string) ($body['mime'] ?? ''));
        if ($mime === '') {
            $mime = Util::mimeForName($name);
        }

        $id = bin2hex(random_bytes(16));
        $dir = $this->config->chunkDir . '/' . $id;
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            $this->error('Cannot create upload directory', 500);
        }
        try {
            $this->queue->createUpload([
                'id' => $id,
                'name' => $name,
                'size' => $size,
                'mime' => $mime,
                'target' => $target,
                'caption' => $caption,
                'kind' => $kind,
                'parse_mode' => $parseMode,
                'chunk_size' => $this->config->chunkSize,
                'requested_by' => $api ? 'api' : $this->requestedBy(),
                'user_id' => $scopeId,
            ]);
        } catch (\Throwable $e) {
            @rmdir($dir);
            throw $e;
        }

        Util::json([
            'upload_id' => $id,
            'chunk_size' => $this->config->chunkSize,
            'chunks' => (int) ceil($size / $this->config->chunkSize),
            'max_file_bytes' => $this->config->maxFileBytes,
        ], 201);
    }

    private function putChunk(string $id, int $index): void
    {
        $upload = $this->queue->getUpload($id);
        if ($upload === null || !$this->ownsUpload($upload)) {
            $this->error('Upload not found', 404);
        }
        if ($this->isUploadExpired($upload)) {
            $this->discardUpload($id);
            $this->error('Upload expired', 410);
        }
        $chunkSize = (int) $upload['chunk_size'];
        $size = (int) $upload['size'];
        $chunks = (int) ceil($size / $chunkSize);
        if ($index < 0 || $index >= $chunks) {
            $this->error('Chunk index out of range', 422);
        }
        $expected = min($chunkSize, $size - $index * $chunkSize);
        $contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : -1;
        if ($contentLength >= 0 && $contentLength !== $expected) {
            $this->error("Expected {$expected} bytes for this chunk, got {$contentLength}", 422);
        }

        $dir = $this->config->chunkDir . '/' . $id;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            $this->error('Upload directory is missing', 500);
        }
        $tmp = $dir . '/' . $index . '.part.tmp';
        $part = $dir . '/' . $index . '.part';

        $in = @fopen('php://input', 'rb');
        $out = @fopen($tmp, 'wb');
        if ($in === false || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }
            $this->error('Cannot write chunk', 500);
        }
        $copied = stream_copy_to_stream($in, $out, $expected + 1);
        fclose($in);
        fclose($out);
        if ($copied === false || $copied !== $expected) {
            @unlink($tmp);
            $this->error("Chunk size mismatch (expected {$expected}, got " . ($copied === false ? '?' : $copied) . ')', 422);
        }
        $sha = strtolower(trim((string) ($_SERVER['HTTP_X_CHUNK_SHA256'] ?? '')));
        if ($sha !== '') {
            if (!preg_match('/^[a-f0-9]{64}$/', $sha) || !hash_equals($sha, hash_file('sha256', $tmp))) {
                @unlink($tmp);
                $this->error('Chunk checksum mismatch', 422);
            }
        }
        if (!@rename($tmp, $part)) {
            @unlink($tmp);
            $this->error('Cannot finalize chunk', 500);
        }
        @chmod($part, 0600);
        $this->queue->touchUpload($id);
        Util::json(['ok' => true, 'index' => $index, 'size' => $expected]);
    }

    private function completeUpload(string $id): void
    {
        $upload = $this->queue->getUpload($id);
        if ($upload === null || !$this->ownsUpload($upload)) {
            $this->error('Upload not found', 404);
        }
        if ($this->isUploadExpired($upload)) {
            $this->discardUpload($id);
            $this->error('Upload expired', 410);
        }
        $chunkSize = (int) $upload['chunk_size'];
        $size = (int) $upload['size'];
        $chunks = (int) ceil($size / $chunkSize);
        $dir = $this->config->chunkDir . '/' . $id;

        for ($i = 0; $i < $chunks; $i++) {
            $expected = min($chunkSize, $size - $i * $chunkSize);
            $part = $dir . '/' . $i . '.part';
            if (!is_file($part) || (int) filesize($part) !== $expected) {
                $this->error("Chunk {$i} is missing or incomplete", 422);
            }
        }

        $dest = $this->config->downloadDir . '/web-' . $id . '-' . Util::safeFilename((string) $upload['name'], 'upload.bin');
        $tmp = $dest . '.assembling';
        $out = @fopen($tmp, 'wb');
        if ($out === false) {
            $this->error('Cannot create assembled file', 500);
        }
        $written = 0;
        try {
            for ($i = 0; $i < $chunks; $i++) {
                $in = @fopen($dir . '/' . $i . '.part', 'rb');
                if ($in === false) {
                    throw new \RuntimeException("Cannot read chunk {$i}");
                }
                $n = stream_copy_to_stream($in, $out);
                fclose($in);
                if ($n === false) {
                    throw new \RuntimeException("Cannot copy chunk {$i}");
                }
                $written += $n;
            }
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($tmp);
            $this->error($e->getMessage(), 500);
        }
        fclose($out);
        if ($written !== $size) {
            @unlink($tmp);
            $this->error("Assembled size mismatch (expected {$size}, got {$written})", 422);
        }
        if (!@rename($tmp, $dest)) {
            @unlink($tmp);
            $this->error('Cannot finalize assembled file', 500);
        }
        @chmod($dest, 0600);

        $this->discardUpload($id);

        try {
            $jobId = $this->queue->enqueue([
                'source_type' => 'web',
                'source_ref' => $dest,
                'target_peer' => (string) $upload['target'],
                'caption' => (string) $upload['caption'],
                'kind' => (string) $upload['kind'],
                'parse_mode' => (string) $upload['parse_mode'],
                'requested_by' => (string) $upload['requested_by'],
                'user_id' => (int) ($upload['user_id'] ?? 0),
                'file_name' => (string) $upload['name'],
                'file_size' => $size,
                'total_bytes' => $size,
                'mime' => (string) $upload['mime'],
            ]);
        } catch (\Throwable $e) {
            @unlink($dest);
            throw $e;
        }

        $job = $this->queue->publicJob($this->queue->get($jobId));
        Util::json(['id' => $jobId, 'job' => $job], 201);
    }

    private function deleteUpload(string $id): void
    {
        $upload = $this->queue->getUpload($id);
        if ($upload === null || !$this->ownsUpload($upload)) {
            $this->error('Upload not found', 404);
        }
        $this->discardUpload($id);
        Util::json(['ok' => true]);
    }

    private function discardUpload(string $id): void
    {
        $dir = $this->config->chunkDir . '/' . $id;
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
        $this->queue->deleteUpload($id);
    }

    /** @param array<string,mixed> $upload */
    private function isUploadExpired(array $upload): bool
    {
        return (int) $upload['updated_at'] < time() - $this->config->uploadRetentionHours * 3600;
    }

    private function waitForJob(int $id): void
    {
        $timeout = max(1, min(55, (int) ($_GET['timeout'] ?? 50)));
        $deadline = microtime(true) + $timeout;
        do {
            $job = $this->queue->get($id);
            if ($job === null) {
                $this->error('Job not found', 404);
            }
            if (in_array($job['status'], Queue::TERMINAL_STATUSES, true)) {
                Util::json(['job' => $this->queue->publicJob($job)], 200);
            }
            usleep(1_000_000);
        } while (microtime(true) < $deadline);

        Util::json([
            'job' => $this->queue->publicJob($this->queue->get($id)),
            'retry_after' => 2,
            'timeout' => true,
        ], 202);
    }

    private function health(bool $detailed): void
    {
        $heartbeat = $this->queue->getMeta('daemon_heartbeat');
        $age = $heartbeat !== null ? time() - (int) $heartbeat : null;
        $data = [
            'ok' => true,
            'time' => time(),
            'daemon' => [
                'heartbeat' => $heartbeat !== null ? (int) $heartbeat : null,
                'age' => $age,
                'alive' => $age !== null && $age < 15,
            ],
        ];
        if ($detailed) {
            $data['ffmpeg'] = $this->probe->ffmpegAvailable();
            $data['ffprobe'] = $this->probe->ffprobeAvailable();
            $data['ytdlp'] = is_executable($this->config->ytdlpBin);
            $data['queue'] = $this->queue->stats();
            $data['config'] = [
                'max_file_bytes' => $this->config->maxFileBytes,
                'chunk_size' => $this->config->chunkSize,
                'allow_ytdlp' => $this->config->allowYtdlp,
                'allow_youtube' => $this->config->allowYtdlp,
                'split_large' => $this->config->splitLarge,
            ];
        }
        Util::json($data);
    }

    private function login(): void
    {
        $this->requireCsrf();
        if ($this->config->webPassword === '' && $this->config->webPasswordHash === '') {
            $this->renderLogin('No web password is configured yet. Use the setup page to create one.', 503);
            return;
        }
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $this->clearOldLoginAttempts();
        if ($this->loginAttempts($ip) >= 8) {
            $this->renderLogin('Too many failed attempts. Try again in 15 minutes.', 429);
            return;
        }
        $password = (string) ($_POST['password'] ?? '');
        $valid = false;
        if ($password !== '') {
            $valid = $this->config->webPassword !== ''
                ? hash_equals($this->config->webPassword, $password)
                : password_verify($password, $this->config->webPasswordHash);
        }
        if ($valid) {
            session_regenerate_id(true);
            $_SESSION['auth'] = true;
            $_SESSION['is_owner'] = true;
            unset($_SESSION['user_id']);
            $_SESSION['auth_time'] = time();
            $_SESSION['ua_hash'] = $this->uaHash();
            $_SESSION['csrf'] = Util::randomToken(24);
            unset($_SESSION['tg_login']);
            $this->clearLoginAttempts($ip);
            header('Location: ' . $this->url('/'), true, 303);
            exit;
        }
        $this->recordLoginAttempt($ip);
        $this->renderLogin('Invalid password.', 401);
    }

    private function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool) ($params['secure'] ?? false), (bool) ($params['httponly'] ?? true));
        }
        session_destroy();
        header('Location: ' . $this->url('/'), true, 303);
        exit;
    }

    private function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', '604800');
        session_name('tgapp_sid');
        session_save_path($this->config->webSessionDir);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $this->config->basePath === '/' ? '/' : $this->config->basePath,
            'domain' => '',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        $_SESSION['csrf'] ??= Util::randomToken(24);
    }

    private function isAuthed(): bool
    {
        if (($_SESSION['auth'] ?? false) !== true) {
            return false;
        }
        if ((int) ($_SESSION['auth_time'] ?? 0) < time() - 7 * 86400) {
            return false;
        }
        if (!hash_equals((string) ($_SESSION['ua_hash'] ?? ''), $this->uaHash())) {
            return false;
        }
        if (($_SESSION['is_owner'] ?? true) === false) {
            $user = $this->users->get((int) ($_SESSION['user_id'] ?? 0));
            if ($user === null || $user['status'] !== Users::STATUS_ACTIVE) {
                return false;
            }
        }
        return true;
    }

    /** The owner/admin account is user id 0. */
    private function isOwner(): bool
    {
        // The bearer-token API is an owner-level automation interface.
        if ($this->apiMode) {
            return true;
        }
        return $this->isAuthed() && ($_SESSION['is_owner'] ?? true) !== false;
    }

    /** @return array<string,mixed>|null */
    private function getOwnedJob(int $id): ?array
    {
        $job = $this->queue->get($id);
        if ($job === null) {
            return null;
        }
        if (!$this->isOwner()) {
            $userId = $this->currentUserId();
            if ($userId === null || (int) ($job['user_id'] ?? 0) !== $userId) {
                return null;
            }
        }
        return $job;
    }

    /** @param array<string,mixed> $upload */
    private function ownsUpload(array $upload): bool
    {
        if ($this->isOwner()) {
            return true;
        }
        $userId = $this->currentUserId();
        return $userId !== null && (int) ($upload['user_id'] ?? 0) === $userId;
    }

    /** @param array<string,mixed> $user */
    private function publicUser(array $user): array
    {
        return [
            'id' => (int) $user['id'],
            'telegram_id' => (int) $user['telegram_id'],
            'phone' => (string) $user['phone'],
            'name' => trim((string) $user['first_name'] . ' ' . (string) $user['last_name']),
            'username' => $user['username'],
            'status' => (string) $user['status'],
            'last_login_at' => $user['last_login_at'] !== null ? (int) $user['last_login_at'] : null,
        ];
    }
    private function currentUser(): ?array
    {
        if (!$this->isAuthed() || $this->isOwner()) {
            return null;
        }
        return $this->users->get((int) ($_SESSION['user_id'] ?? 0));
    }

    /** Returns 0 for the owner, the user id for Telegram accounts, or null. */
    private function currentUserId(): ?int
    {
        if ($this->apiMode) {
            return 0;
        }
        if (!$this->isAuthed()) {
            return null;
        }
        if ($this->isOwner()) {
            return 0;
        }
        $id = (int) ($_SESSION['user_id'] ?? 0);
        return $id > 0 ? $id : null;
    }

    /**
     * Drop the session if the account was deleted after login. Pending and
     * suspended Telegram accounts keep a valid session so they stay signed in;
     * confineLimitedSession() limits them to Profile until approval.
     */
    private function validatePrincipal(): void
    {
        if (($_SESSION['auth'] ?? false) !== true) {
            return;
        }
        if ($this->isAuthed()) {
            return;
        }
        if ($this->sessionTelegramUser() !== null) {
            return;
        }
        unset($_SESSION['auth'], $_SESSION['auth_time'], $_SESSION['ua_hash'], $_SESSION['is_owner'], $_SESSION['user_id']);
    }

    /**
     * Keep pending/suspended accounts signed in but out of the uploader.
     * They may only use Profile (Google link/unlink and account deletion),
     * Google's link flow, and Log out. API calls stay reachable so they get
     * a JSON 401 instead of an HTML redirect.
     */
    private function confineLimitedSession(string $path): void
    {
        if ($this->isAuthed() || str_starts_with($path, '/api/')) {
            return;
        }
        if ($this->sessionTelegramUser() === null) {
            return;
        }
        if (in_array($path, ['/profile', '/logout', '/google', '/google/callback', '/metamask/nonce', '/metamask/callback'], true)) {
            return;
        }
        header('Location: ' . $this->url('/profile'), true, 303);
        exit;
    }

    private function requireOwnerPage(): void
    {
        if (!$this->isAuthed()) {
            header('Location: ' . $this->url('/login'), true, 303);
            exit;
        }
        if (!$this->isOwner()) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo "Forbidden\n";
            exit;
        }
    }

    private function uaHash(): string
    {
        return hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    }

    private function requireWebAuth(): void
    {
        if (!$this->isAuthed()) {
            Util::json(['error' => 'unauthorized'], 401);
        }
    }

    private function requireOwnerApi(): void
    {
        $this->requireWebAuth();
        if (!$this->isOwner()) {
            Util::json(['error' => 'forbidden'], 403);
        }
    }

    private function requireApiAuth(): void
    {
        if ($this->config->apiToken === '') {
            Util::json(['error' => 'API_TOKEN is not configured'], 503);
        }
        $header = '';
        if (function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (strtolower((string) $name) === 'authorization') {
                    $header = (string) $value;
                    break;
                }
            }
        }
        if ($header === '') {
            $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        }
        $token = '';
        if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $m)) {
            $token = trim($m[1]);
        } elseif (isset($_SERVER['HTTP_X_API_TOKEN'])) {
            $token = trim((string) $_SERVER['HTTP_X_API_TOKEN']);
        }
        if ($token === '' || !hash_equals($this->config->apiToken, $token)) {
            Util::json(['error' => 'unauthorized'], 401);
        }
    }

    private function requireCsrf(): void
    {
        $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? ''));
        $expected = (string) ($_SESSION['csrf'] ?? '');
        if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
            if (str_starts_with($this->route, '/api/')) {
                Util::json(['error' => 'csrf_failed'], 419);
            }
            $this->renderLogin('Session expired. Please try again.', 419);
            exit;
        }
    }

    private function url(string $route): string
    {
        $base = $this->config->basePath === '/' ? '' : $this->config->basePath;
        if ($route === '/' || $route === '') {
            return $base . '/';
        }
        return $base . '/' . ltrim($route, '/');
    }

    private function requestedBy(): string
    {
        return 'web:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    }

    private function loginAttempts(string $ip): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND ts > ?');
        $stmt->execute([$ip, time() - 900]);
        return (int) $stmt->fetchColumn();
    }

    private function recordLoginAttempt(string $ip): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO login_attempts (ip, ts) VALUES (?, ?)');
        $stmt->execute([$ip, time()]);
    }

    private function clearLoginAttempts(string $ip): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM login_attempts WHERE ip = ?');
        $stmt->execute([$ip]);
    }

    private function clearOldLoginAttempts(): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM login_attempts WHERE ts < ?');
        $stmt->execute([time() - 86400]);
    }

    private function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    }

    private function telegramConfigured(): bool
    {
        return $this->config->apiId > 0 && $this->config->apiHash !== '' && $this->config->botToken !== '';
    }

    private function webPasswordConfigured(): bool
    {
        return $this->config->webPassword !== '' || $this->config->webPasswordHash !== '';
    }

    private function setupAccessAllowed(): bool
    {
        // Initial install: no web password configured yet, so allow first-run setup.
        if (!$this->webPasswordConfigured()) {
            return true;
        }
        // Otherwise setup edits require the owner account.
        return $this->isOwner();
    }

    private function handleSetup(string $method): void
    {
        if (!$this->setupAccessAllowed()) {
            if ($this->webPasswordConfigured() && $this->isAuthed() && !$this->isOwner()) {
                http_response_code(403);
                header('Content-Type: text/plain; charset=utf-8');
                echo "Forbidden\n";
                exit;
            }
            if ($method === 'GET') {
                $this->renderLogin('Sign in to continue setup.');
            }
            Util::json(['error' => 'unauthorized'], 401);
        }

        if ($method === 'POST') {
            $this->requireCsrf();
            $action = trim((string) ($_POST['action'] ?? 'save'));
            if ($action === 'restart_worker') {
                $this->requestWorkerRestart();
                return;
            }
            if ($action === 'upload_ytdlp_cookies') {
                $this->handleYtdlpCookiesUpload();
                return;
            }
            if ($action === 'remove_ytdlp_cookies') {
                $this->handleYtdlpCookiesRemove();
                return;
            }
            $this->saveSetup();
            return;
        }

        $this->renderSetup();
    }

    /** Fixed storage location for the Web-UI-managed yt-dlp cookies file. */
    private function ytdlpCookiesPath(): string
    {
        return $this->config->runtimeDir . '/yt-dlp-cookies.txt';
    }

    private function ytdlpCookiesEnvManaged(): bool
    {
        return trim((string) (getenv('YTDLP_COOKIES') ?: ($_ENV['YTDLP_COOKIES'] ?? $_SERVER['YTDLP_COOKIES'] ?? ''))) !== '';
    }

    /**
     * Save an uploaded Netscape cookies.txt for yt-dlp (owner only).
     * Stored in the runtime dir with 0600 perms and pointed to by
     * YTDLP_COOKIES in .env; the worker must restart to pick it up.
     */
    private function handleYtdlpCookiesUpload(): void
    {
        if (!$this->isOwner()) {
            $this->error('forbidden', 403);
        }
        $file = $_FILES['cookies_file'] ?? null;
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $this->renderSetup(['Choose a cookies.txt file to upload.'], [], 422);
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            $this->renderSetup(['Uploaded file could not be read.'], [], 422);
        }
        if ($size <= 0 || $size > 1024 * 1024) {
            $this->renderSetup(['Cookies file must be non-empty and no larger than 1 MB.'], [], 422);
        }
        $raw = file_get_contents($tmp);
        if ($raw === false || trim($raw) === '' || !$this->looksLikeCookiesTxt($raw)) {
            $this->renderSetup(['That file does not look like a Netscape cookies.txt export (expected tab-separated cookie lines, e.g. exported for youtube.com). Make sure you picked the downloaded cookies.txt file, not a browser profile copy.'], [], 422);
        }

        $path = $this->ytdlpCookiesPath();
        $tmpPath = $path . '.tmp';
        if (file_put_contents($tmpPath, $raw, LOCK_EX) === false) {
            $this->renderSetup(['Could not write the cookies file. Check the runtime directory permissions.'], [], 500);
        }
        @chmod($tmpPath, 0600);
        if (!@rename($tmpPath, $path)) {
            @unlink($tmpPath);
            $this->renderSetup(['Could not save the cookies file.'], [], 500);
        }
        @chmod($path, 0600);

        $this->writeEnvValues(['YTDLP_COOKIES' => $path]);
        $_ENV['YTDLP_COOKIES'] = $path;
        $_SERVER['YTDLP_COOKIES'] = $path;
        putenv('YTDLP_COOKIES=' . $path);
        Config::resetInstance();
        $this->config = Config::instance();

        $notice = 'Cookies file saved (0600). Restart the worker (button below) so yt-dlp picks it up.';
        if ($this->ytdlpCookiesEnvManaged() && $this->config->ytdlpCookies !== $path) {
            $notice .= ' Note: the YTDLP_COOKIES environment variable currently points elsewhere and takes precedence over the saved file.';
        }
        $this->renderSetup([], [], 200, false, false, $notice);
    }

    /** Remove the Web-UI-managed cookies file and clear YTDLP_COOKIES (owner only). */
    private function handleYtdlpCookiesRemove(): void
    {
        if (!$this->isOwner()) {
            $this->error('forbidden', 403);
        }
        $current = $this->config->ytdlpCookies;
        $managedPath = $this->ytdlpCookiesPath();
        $envManaged = $this->ytdlpCookiesEnvManaged() && $current !== '' && $current !== $managedPath;

        if ($current === $managedPath && is_file($managedPath)) {
            @unlink($managedPath);
        }
        $this->writeEnvValues(['YTDLP_COOKIES' => '']);
        $_ENV['YTDLP_COOKIES'] = '';
        $_SERVER['YTDLP_COOKIES'] = '';
        putenv('YTDLP_COOKIES=');
        Config::resetInstance();
        $this->config = Config::instance();

        $notice = 'Cookies file removed; yt-dlp will run without cookies. Restart the worker (button below) to apply.';
        if ($envManaged) {
            $notice = 'Cleared YTDLP_COOKIES from .env, but the environment variable still points to ' . $current . ' and takes precedence. Remove that variable to disable cookies.';
        }
        $this->renderSetup([], [], 200, false, false, $notice);
    }

    /** Lenient Netscape cookies.txt check: at least one tab-separated cookie line. */
    private function looksLikeCookiesTxt(string $raw): bool
    {
        if (str_contains($raw, "\0")) {
            return false;
        }
        foreach (preg_split('/\r\n|\n|\r/', $raw) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '#') && !str_starts_with($line, '#HttpOnly_')) {
                continue;
            }
            if (count(explode("\t", $line)) >= 7) {
                return true;
            }
        }
        return false;
    }

    private function requestWorkerRestart(): void
    {
        if (!$this->isOwner()) {
            $this->error('forbidden', 403);
        }
        $this->queue->setMeta('daemon_restart_requested', (string) time());
        $this->queue->setMeta('daemon_restart_requested_at', (string) time());
        $this->renderSetup([], [], 200, false, true);
    }

    /** @return array<string,string> */
    private function readEnvMap(): array
    {
        $path = $this->config->runtimeDir . '/.env';
        $map = [];
        if (!is_file($path)) {
            return $map;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return $map;
        }
        foreach ($lines as $line) {
            if (!preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=\s*(.*)\s*$/', $line, $m)) {
                continue;
            }
            $value = $m[2];
            if ($value !== '' && $value[0] === '"' && str_ends_with($value, '"')) {
                $value = stripcslashes(substr($value, 1, -1));
            } elseif ($value !== '' && $value[0] === "'" && str_ends_with($value, "'")) {
                $value = substr($value, 1, -1);
            }
            $map[$m[1]] = $value;
        }
        return $map;
    }

    private function writeEnvValues(array $values): void
    {
        $path = $this->config->runtimeDir . '/.env';
        $lines = is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : [];
        $seen = [];
        $out = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=/', $line, $m) && array_key_exists($m[1], $values)) {
                $key = $m[1];
                if (isset($seen[$key])) {
                    continue;
                }
                $out[] = $key . '=' . $this->envEncode($values[$key]);
                $seen[$key] = true;
                continue;
            }
            $out[] = $line;
        }
        foreach ($values as $key => $value) {
            if (!isset($seen[$key])) {
                $out[] = $key . '=' . $this->envEncode($value);
            }
        }
        $content = rtrim(implode("\n", $out)) . "\n";
        $tmp = $path . '.tmp';
        if (file_put_contents($tmp, $content, LOCK_EX) === false) {
            throw new \RuntimeException('Could not write ' . $tmp);
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('Could not replace ' . $path);
        }
        @chmod($path, 0600);
    }

    private function envEncode(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (preg_match('/^[A-Za-z0-9._:\/@,+=-]+$/', $value)) {
            return $value;
        }
        return '"' . str_replace(['\\', '"', '$', "\n", "\r"], ['\\\\', '\\"', '\\$', '\\n', '\\r'], $value) . '"';
    }

    private function saveSetup(): void
    {
        $env = $this->readEnvMap();
        // Empty fields fall back to the currently effective values, which
        // may come from Docker/CasaOS environment variables, so env-managed
        // installs can update ADMIN_IDS/targets without retyping secrets.
        $apiId = trim((string) ($_POST['api_id'] ?? '')) ?: ($this->config->apiId > 0 ? (string) $this->config->apiId : '');
        $apiHash = trim((string) ($_POST['api_hash'] ?? '')) ?: $this->config->apiHash;
        $botToken = trim((string) ($_POST['bot_token'] ?? '')) ?: $this->config->botToken;
        $adminIds = trim((string) ($_POST['admin_ids'] ?? ''));
        $defaultTarget = trim((string) ($_POST['default_target'] ?? ''));
        $targetChannels = trim((string) ($_POST['target_channels'] ?? ''));
        // Optional Google sign-in: both credentials or neither. Empty fields
        // keep the effective values (Docker/CasaOS env or .env) so an
        // env-managed install does not need to retype them here.
        $googleClientId = trim((string) ($_POST['google_client_id'] ?? '')) ?: $this->config->googleClientId;
        $googleClientSecret = trim((string) ($_POST['google_client_secret'] ?? '')) ?: $this->config->googleClientSecret;
        $webPassword = (string) ($_POST['web_password'] ?? '');

        $errors = [];
        if ($apiId === '' || !preg_match('/^\d+$/', $apiId) || (int) $apiId <= 0) {
            $errors[] = 'API_ID must be a positive number.';
        }
        if ($apiHash === '' || !preg_match('/^[a-f0-9]{16,64}$/i', $apiHash)) {
            $errors[] = 'API_HASH looks invalid (expected the hex value from my.telegram.org).';
        }
        if ($botToken === '' || !preg_match('/^\d+:[A-Za-z0-9_-]+$/', $botToken)) {
            $errors[] = 'BOT_TOKEN looks invalid (expected format 123456:ABC...).';
        }
        if ($adminIds !== '' && !preg_match('/^-?\d+(\s*,\s*-?\d+)*$/', $adminIds)) {
            $errors[] = 'ADMIN_IDS must be numeric Telegram user IDs, comma separated.';
        }
        if ($defaultTarget !== '' && strlen($defaultTarget) > 256) {
            $errors[] = 'DEFAULT_TARGET is too long.';
        }
        if ($targetChannels !== '' && strlen($targetChannels) > 2000) {
            $errors[] = 'TARGET_CHANNELS is too long.';
        }
        if (($googleClientId === '') !== ($googleClientSecret === '')) {
            $errors[] = 'Google sign-in needs both GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET, or neither (leave both empty to disable).';
        }

        $passwordEnvSet = trim((string) (getenv('WEB_PASSWORD') ?: ($_ENV['WEB_PASSWORD'] ?? $_SERVER['WEB_PASSWORD'] ?? ''))) !== '';
        $needsPassword = !$this->webPasswordConfigured();
        if ($needsPassword && !$passwordEnvSet) {
            if (strlen($webPassword) < 8) {
                $errors[] = 'Set a web panel password (at least 8 characters).';
            }
        }

        if ($errors !== []) {
            $this->renderSetup($errors, [
                'api_id' => $apiId,
                'api_hash' => $apiHash,
                'bot_token' => $botToken,
                'admin_ids' => $adminIds,
                'default_target' => $defaultTarget,
                'target_channels' => $targetChannels,
                'google_client_id' => $googleClientId,
                'google_client_secret' => $googleClientSecret,
            ], 422);
        }

        $values = [
            'API_ID' => $apiId,
            'API_HASH' => $apiHash,
            'BOT_TOKEN' => $botToken,
            'ADMIN_IDS' => $adminIds,
            'DEFAULT_TARGET' => $defaultTarget,
            'TARGET_CHANNELS' => $targetChannels,
            'GOOGLE_CLIENT_ID' => $googleClientId,
            'GOOGLE_CLIENT_SECRET' => $googleClientSecret,
        ];

        if ($needsPassword && !$passwordEnvSet && $webPassword !== '') {
            $values['WEB_PASSWORD_HASH'] = password_hash($webPassword, PASSWORD_DEFAULT);
            if (!isset($env['WEB_PASSWORD'])) {
                $values['WEB_PASSWORD'] = '';
            }
        }

        $this->writeEnvValues($values);

        foreach ($values as $key => $value) {
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv($key . '=' . $value);
        }
        Config::resetInstance();
        $this->config = Config::instance();

        // First-run convenience: if we just set a password and user is not logged in,
        // sign them in so they land in the app.
        if ($needsPassword && !$passwordEnvSet && $webPassword !== '' && !$this->isAuthed()) {
            session_regenerate_id(true);
            $_SESSION['auth'] = true;
            $_SESSION['auth_time'] = time();
            $_SESSION['ua_hash'] = $this->uaHash();
            $_SESSION['csrf'] = Util::randomToken(24);
        }

        $this->renderSetup([], [], 200, true);
    }

    /**
     * Shared, sticky top navigation rendered by every panel page so the menu
     * is always visible in the same place. The current section gets an
     * "active" class + aria-current. Owner and Telegram-user menus differ.
     *
     * @param string $active Route path of the current page (e.g. "/users").
     * @param bool $dashboardChrome Also show the daemon pill and current user
     *                              pill (only the dashboard polls the daemon).
     */
    private function renderSiteNav(string $active, bool $dashboardChrome = false): string
    {
        $base = htmlspecialchars($this->config->basePath === '/' ? '' : $this->config->basePath, ENT_QUOTES);
        $csrf = htmlspecialchars((string) ($_SESSION['csrf'] ?? ''), ENT_QUOTES);
        $authed = $this->isAuthed();
        $owner = $authed && $this->isOwner();
        // A pending/suspended Telegram user stays signed in but is confined
        // to /profile (Google linking and account deletion). Treat them as
        // signed in so the nav shows Profile + Log out, and flag the status.
        $limitedUser = !$authed ? $this->sessionTelegramUser() : null;
        $signedIn = $authed || $limitedUser !== null;

        $items = [];
        if ($authed) {
            $items[] = ['/', 'Dashboard'];
            if ($owner) {
                $items[] = ['/channels', 'Channels'];
                $items[] = ['/users', 'Users'];
                $items[] = ['/logs', 'Logs'];
                if ($this->setupAccessAllowed()) {
                    $items[] = ['/setup', 'Setup'];
                }
            } else {
                $items[] = ['/channels', 'My channels'];
                $items[] = ['/profile', 'Profile'];
            }
        } elseif ($limitedUser !== null) {
            $items[] = ['/profile', 'Profile'];
        } else {
            // First-run / signed-out setup: only that page is reachable.
            $items[] = ['/setup', 'Setup'];
        }

        $links = '';
        foreach ($items as [$route, $label]) {
            $href = htmlspecialchars($this->url($route), ENT_QUOTES);
            $isActive = $route === $active;
            $links .= '<a class="nav-link' . ($isActive ? ' active' : '') . '" href="' . $href . '"'
                . ($isActive ? ' aria-current="page"' : '') . '>' . Util::e($label) . '</a>';
        }

        $right = '';
        if ($dashboardChrome) {
            $right .= '<span id="daemonStatus" class="pill pill-muted">checking daemon…</span>';
            if ($owner) {
                $who = 'Owner';
            } else {
                $user = $this->currentUser();
                $who = Util::e(trim((string) ($user['first_name'] ?? '') . ' ' . (string) ($user['last_name'] ?? '')) ?: 'Telegram user');
            }
            $right .= '<span class="pill pill-muted">' . $who . '</span>';
        }
        $right .= '<button type="button" class="ghost btn-sm theme-toggle" data-theme-toggle'
            . ' aria-label="Switch to light mode" title="Switch to light mode">'
            . '<svg class="theme-icon" data-theme-icon="sun" viewBox="0 0 24 24" fill="none"'
            . ' stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . '<circle cx="12" cy="12" r="4"></circle>'
            . '<path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"></path>'
            . '</svg>'
            . '<svg class="theme-icon" data-theme-icon="moon" viewBox="0 0 24 24" fill="none"'
            . ' stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" hidden>'
            . '<path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path>'
            . '</svg>'
            . '<span data-theme-label>Light</span></button>';
        if ($signedIn) {
            $logoutUrl = htmlspecialchars($this->url('/logout'), ENT_QUOTES);
            $right .= '<form method="post" action="' . $logoutUrl . '" class="nav-logout">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<button type="submit" class="ghost btn-sm">Log out</button></form>';
        }

        $bot = $this->botApi->getMe();
        $botUsername = is_array($bot) ? (string) ($bot['username'] ?? '') : '';
        $botName = $botUsername !== '' ? '@' . $botUsername : 'the bot';

        $brandHref = htmlspecialchars($this->url($authed ? '/' : ($limitedUser !== null ? '/profile' : '/setup')), ENT_QUOTES);
        $brand = '<div><a class="nav-brand" href="' . $brandHref . '">'
            . '<img src="' . $base . '/assets/favicon.svg" alt="" width="22" height="22">'
            . '<span>TG Uploader</span></a>';
        if ($botUsername !== '') {
            $brand .= ' <a href="https://t.me/' . rawurlencode($botUsername) . '" class="nav-chan"><span>' . Util::e($botName) . '</span></a>';
        } else {
            $brand .= ' <span class="nav-chan"><span>' . Util::e($botName) . '</span></span>';
        }
        $brand .= '</div>';
        $banner = '';
        if ($limitedUser !== null) {
            $suspended = (string) ($limitedUser['status'] ?? '') === Users::STATUS_SUSPENDED;
            $banner = '<div class="status-banner ' . ($suspended ? 'suspended' : 'pending') . '" role="status">'
                . ($suspended
                    ? '<strong>Account suspended.</strong> Ask the administrator to restore access.'
                    : '<strong>Waiting for approval.</strong> An administrator must approve your account before you can use the uploader.')
                . '</div>';
        }

        return <<<HTML
<header class="site-nav">
  <div class="site-nav-inner">
    {$brand}
    <nav class="nav-links" aria-label="Main">{$links}</nav>
    <div class="nav-right">{$right}</div>
  </div>
</header>
{$banner}
HTML;
    }

    private function renderSetup(array $errors = [], array $values = [], int $status = 200, bool $saved = false, bool $restartRequested = false, ?string $notice = null): void
    {
        http_response_code($status);
        $base = htmlspecialchars($this->config->basePath === '/' ? '' : $this->config->basePath, ENT_QUOTES);
        $csrf = htmlspecialchars((string) ($_SESSION['csrf'] ?? ''), ENT_QUOTES);
        $setupUrl = htmlspecialchars($this->url('/setup'), ENT_QUOTES);
        $siteNav = $this->renderSiteNav('/setup');
        $env = $this->readEnvMap();

        // Prefer the effective (already loaded) value when the .env file
        // entry is empty, so credentials provided via Docker/CasaOS
        // environment variables are shown instead of blank fields.
        $effective = function (string $key, string $configValue) use ($values, $env): string {
            if (array_key_exists($key, $values)) {
                return (string) $values[$key];
            }
            $lowerKey = strtolower($key);
            if (array_key_exists($lowerKey, $values)) {
                return (string) $values[$lowerKey];
            }
            $fileValue = trim((string) ($env[$key] ?? ''));
            return $fileValue !== '' ? $fileValue : $configValue;
        };
        $apiId = Util::e($effective('API_ID', $this->config->apiId > 0 ? (string) $this->config->apiId : ''));
        $apiHash = Util::e($effective('API_HASH', $this->config->apiHash));
        $botToken = Util::e($effective('BOT_TOKEN', $this->config->botToken));
        $adminIds = Util::e($effective('ADMIN_IDS', implode(',', $this->config->adminIds)));
        $defaultTarget = Util::e($effective('DEFAULT_TARGET', $this->config->defaultTarget));
        $targetChannels = Util::e($effective('TARGET_CHANNELS', implode(',', $this->config->targetChannels)));
        $googleClientId = Util::e($effective('GOOGLE_CLIENT_ID', $this->config->googleClientId));
        $googleClientSecret = Util::e($effective('GOOGLE_CLIENT_SECRET', $this->config->googleClientSecret));
        $googleState = $this->config->googleConfigured()
            ? '<span class="pill pill-ok">Google sign-in enabled</span>'
            : '<span class="pill pill-muted">Google sign-in off</span>';
        $redirectUriText = Util::e($this->googleRedirectUri());

        // yt-dlp cookies (section 6): status line + owner-only upload/remove
        // forms. The file lives in the runtime dir (0600) and is referenced
        // by YTDLP_COOKIES in .env; a non-empty env var wins over .env.
        $cookiesPath = $this->config->ytdlpCookies;
        if ($cookiesPath === '') {
            $cookiesStatus = '<span class="pill pill-muted">No cookies configured</span> <span class="muted">yt-dlp runs without cookies. Some sites (notably YouTube bot checks and age-gated videos) fail or return reduced formats until cookies are provided.</span>';
        } elseif (is_file($cookiesPath)) {
            $cookiesSizeKb = max(1, (int) round(((int) @filesize($cookiesPath)) / 1024));
            $cookiesUpdated = @filemtime($cookiesPath) ? date('Y-m-d H:i', (int) @filemtime($cookiesPath)) : 'unknown';
            $cookiesStatus = '<span class="pill pill-ok">Cookies file in use</span> <span class="muted">' . Util::e($cookiesPath) . ' (' . $cookiesSizeKb . ' KB, updated ' . Util::e($cookiesUpdated) . ')</span>';
        } else {
            $cookiesStatus = '<span class="pill pill-bad">Cookies file missing</span> <span class="muted">YTDLP_COOKIES points to <code>' . Util::e($cookiesPath) . '</code>, but that file does not exist — yt-dlp jobs will fail. Upload a cookies.txt below or fix the path.</span>';
        }
        $cookiesSection = '';
        if ($this->isOwner()) {
            $cookiesSection = <<<HTML
    <p>{$cookiesStatus}</p>
    <form method="post" action="{$setupUrl}" enctype="multipart/form-data">
      <input type="hidden" name="_csrf" value="{$csrf}">
      <input type="hidden" name="action" value="upload_ytdlp_cookies">
      <label>cookies.txt file
        <input type="file" name="cookies_file" accept=".txt,text/plain" required>
      </label>
      <button type="submit">Upload cookies.txt</button>
    </form>
HTML;
            if ($cookiesPath !== '') {
                $cookiesSection .= <<<HTML
    <form method="post" action="{$setupUrl}" class="actions-form">
      <input type="hidden" name="_csrf" value="{$csrf}">
      <button type="submit" name="action" value="remove_ytdlp_cookies" class="ghost">Remove cookies file</button>
    </form>
HTML;
            }
        } else {
            $cookiesSection = '<p class="muted">Sign in as the owner to upload or remove the cookies file.</p>';
        }

        $passwordEnvSet = trim((string) (getenv('WEB_PASSWORD') ?: ($_ENV['WEB_PASSWORD'] ?? $_SERVER['WEB_PASSWORD'] ?? ''))) !== '';
        $credsEnvManaged = trim((string) (getenv('API_ID') ?: ($_ENV['API_ID'] ?? $_SERVER['API_ID'] ?? ''))) !== ''
            || trim((string) (getenv('API_HASH') ?: ($_ENV['API_HASH'] ?? $_SERVER['API_HASH'] ?? ''))) !== ''
            || trim((string) (getenv('BOT_TOKEN') ?: ($_ENV['BOT_TOKEN'] ?? $_SERVER['BOT_TOKEN'] ?? ''))) !== '';
        $credsManagedHtml = $credsEnvManaged
            ? '<p class="muted">Some Telegram credentials are provided as environment variables (Docker/CasaOS) and take precedence over the values saved here. If all three are set, this wizard can be skipped on first run.</p>'
            : '';
        $needsPassword = !$this->webPasswordConfigured() && !$passwordEnvSet;
        $passwordBlock = '';
        if ($needsPassword) {
            $passwordBlock = <<<HTML
  <label>Web panel password
    <input type="password" name="web_password" minlength="8" autocomplete="new-password" required>
  </label>
  <p class="muted">This password is used for the web panel login. You can also set <code>WEB_PASSWORD</code> as a Docker/CasaOS variable.</p>
HTML;
        } elseif ($passwordEnvSet) {
            $passwordBlock = '<p class="muted">Web password is managed by the <code>WEB_PASSWORD</code> environment variable.</p>';
        } else {
            $passwordBlock = '<p class="muted">Web password is already configured. To change it, use <code>WEB_PASSWORD</code> or <code>bin/hash-password.php</code>.</p>';
        }

        $errorHtml = '';
        if ($errors !== []) {
            $items = '';
            foreach ($errors as $err) {
                $items .= '<li>' . Util::e($err) . '</li>';
            }
            $errorHtml = '<div class="error"><strong>Please fix:</strong><ul>' . $items . '</ul></div>';
        }

        $savedHtml = '';
        if ($saved) {
            $savedHtml = '<p class="notice"><strong>Saved.</strong> Settings were written to <code>' . Util::e($this->config->runtimeDir . '/.env') . '</code>. The worker checks credentials automatically and should go online within about 10 seconds. If it does not, restart the worker/container and check logs.</p>';
        }
        if ($restartRequested) {
            $savedHtml .= '<p class="notice"><strong>Restart requested.</strong> The worker will exit after its current job/check (Docker/supervisor will restart it). If it runs as a bare process without a supervisor, start it manually.</p>';
        }
        if ($notice !== null && $notice !== '') {
            $savedHtml .= '<p class="notice">' . Util::e($notice) . '</p>';
        }

        $telegramState = $this->telegramConfigured()
            ? '<span class="pill pill-ok">Telegram configured</span>'
            : '<span class="pill pill-bad">Telegram setup required</span>';

        $authActions = '';
        if ($this->isAuthed()) {
            $authActions = <<<HTML
    <form method="post" action="{$setupUrl}">
      <input type="hidden" name="_csrf" value="{$csrf}">
      <input type="hidden" name="action" value="restart_worker">
      <button type="submit" class="ghost">Restart worker</button>
    </form>
HTML;
        }

        header('Content-Type: text/html; charset=utf-8');
        echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>TG Uploader · Setup</title>
<script src="{$base}/assets/theme.js"></script>
<link rel="stylesheet" href="{$base}/assets/app.css">
<link rel="icon" href="{$base}/assets/favicon.svg" type="image/svg+xml">
</head>
<body>
{$siteNav}
<main class="login-card setup-card">
  <div class="setup-head">
    <div>
      <h1>TG Uploader setup</h1>
      <p class="muted">Enter the Telegram values once. No manual <code>.env</code> editing needed.</p>
    </div>
    {$telegramState}
  </div>

  {$savedHtml}
  {$errorHtml}

  <form method="post" action="{$setupUrl}" autocomplete="off">
    <input type="hidden" name="_csrf" value="{$csrf}">

    <h2>1. Telegram app</h2>
    <p class="muted">Create an app at <a href="https://my.telegram.org/apps" target="_blank" rel="noopener noreferrer">my.telegram.org/apps</a> and copy the values.</p>
    {$credsManagedHtml}
    <label>API_ID
      <input type="text" name="api_id" inputmode="numeric" pattern="[0-9]+" required value="{$apiId}" placeholder="12345678">
    </label>
    <label>API_HASH
      <input type="text" name="api_hash" required value="{$apiHash}" placeholder="0123456789abcdef0123456789abcdef">
    </label>

    <h2>2. Bot</h2>
    <p class="muted">Create a bot with <a href="https://t.me/BotFather" target="_blank" rel="noopener noreferrer">@BotFather</a> and copy its token. Add the bot to your target channel as admin.</p>
    <label>BOT_TOKEN
      <input type="text" name="bot_token" required value="{$botToken}" placeholder="123456789:ABCdef...">
    </label>

    <h2>3. Access</h2>
    <p class="muted">Your Telegram numeric user ID. Send <code>/id</code> to the bot after it starts, or use @userinfobot. Use user IDs, not @usernames.</p>
    <label>ADMIN_IDS
      <input type="text" name="admin_ids" value="{$adminIds}" placeholder="123456789,987654321">
    </label>
    <label>DEFAULT_TARGET (optional)
      <input type="text" name="default_target" value="{$defaultTarget}" placeholder="@mychannel or -1001234567890">
    </label>
    <label>TARGET_CHANNELS (optional)
      <input type="text" name="target_channels" value="{$targetChannels}" placeholder="-1001234567890,-1009876543210">
    </label>

    <h2>4. Web panel password</h2>
    {$passwordBlock}

    <h2>5. Google sign-in (optional)</h2>
    <p class="muted">Telegram users can link a Google account and sign in with it later. Leave both fields empty to keep Google sign-in disabled (no Google button anywhere). Create an OAuth 2.0 <strong>Web application</strong> client in <a href="https://console.cloud.google.com/apis/credentials" target="blank">Google Cloud Console</a> and register this redirect URI: <code>{$redirectUriText}</code>. You can also provide <code>GOOGLE_CLIENT_ID</code> / <code>GOOGLE_CLIENT_SECRET</code> as Docker/CasaOS environment variables instead.</p>
    {$googleState}
    <label>GOOGLE_CLIENT_ID (optional)
      <input type="text" name="google_client_id" value="{$googleClientId}" placeholder="123456789012-abcdefghijklmnopqrstuvwxyz1234.apps.googleusercontent.com" autocomplete="off">
    </label>
    <label>GOOGLE_CLIENT_SECRET (optional)
      <input type="password" name="google_client_secret" value="{$googleClientSecret}" placeholder="GOCSPX-..." autocomplete="new-password">
    </label>

    <div class="row">
      <button type="submit">Save setup</button>
    </div>
  </form>

  <h2>6. yt-dlp cookies (optional)</h2>
  <p class="muted">Some yt-dlp downloads fail with bot checks or age gates (especially YouTube) unless cookies are supplied. Export a Netscape <code>cookies.txt</code> for the site from your browser (e.g. a "Get cookies.txt LOCALLY" extension while signed in to youtube.com) and upload it here. The file is stored privately on this server (mode 0600) and passed to yt-dlp via <code>--cookies</code>; treat it like a password — it contains your site session. After uploading or removing, restart the worker with the button below so yt-dlp picks up the change. You can also set <code>YTDLP_COOKIES</code> to a path yourself instead.</p>
  {$cookiesSection}

  <div class="setup-actions">
    {$authActions}
  </div>
</main>
</body>
</html>
HTML;
        exit;
    }

    private function assertTargetsAllowed(string $target, int $userId): string
    {
        $allowed = [];
        foreach (preg_split('/[\s,;]+/', $target) ?: [] as $item) {
            $item = trim((string) $item);
            if ($item === '') {
                continue;
            }
            $channel = $this->users->findReadyTarget($userId, $item);
            if ($channel === null) {
                $this->error('Channel "' . $item . '" is not connected for this account. Open Channels and refresh/add the bot first.', 403);
            }
            $peer = (string) $channel['peer_id'];
            $allowed[strtolower($peer)] = $peer;
        }
        if ($allowed === []) {
            $this->error('Select at least one channel', 422);
        }
        return implode(', ', array_values($allowed));
    }

    private function handleTelegramLogin(string $method): void
    {
        if (!$this->telegramConfigured()) {
            $this->renderLogin('Telegram is not configured yet. Ask the administrator to complete setup first.', 503);
        }
        $state = $_SESSION['tg_login'] ?? ['step' => 'phone'];
        if (!$this->config->allowTelegramSignup && ($state['step'] ?? 'phone') === 'phone' && $method !== 'POST') {
            $this->renderLogin('Telegram sign-in is disabled by the administrator.', 403);
        }
        if ($this->isAuthed() && !$this->isOwner()) {
            header('Location: ' . $this->url('/'), true, 303);
            exit;
        }

        $error = null;

        if ($method === 'POST') {
            $this->requireCsrf();
            $action = trim((string) ($_POST['action'] ?? 'phone'));
            try {
                if ($action === 'phone') {
                    if (!$this->config->allowTelegramSignup) {
                        throw new \RuntimeException('Telegram sign-in is disabled by the administrator.');
                    }
                    $phone = TelegramLogin::normalizePhone((string) ($_POST['phone'] ?? ''));
                    if ($phone === '') {
                        throw new \RuntimeException('Enter a phone number in international format, e.g. +37060000000.');
                    }
                    $session = is_string($state['session'] ?? null) ? $state['session'] : $this->telegram->newSessionName();
                    $this->telegram->sendCode($session, $phone);
                    $state = ['step' => 'code', 'session' => $session, 'phone' => $phone];
                } elseif ($action === 'code') {
                    $session = (string) ($state['session'] ?? '');
                    $code = preg_replace('/\s+/', '', trim((string) ($_POST['code'] ?? ''))) ?? '';
                    if ($session === '' || $code === '') {
                        throw new \RuntimeException('Enter the login code you received in Telegram.');
                    }
                    $result = $this->telegram->submitCode($session, $code);
                    $apiState = (int) ($result['state'] ?? $this->telegram->state($session));
                    if ($apiState === \danog\MadelineProto\API::WAITING_PASSWORD) {
                        $state['step'] = 'password';
                    } elseif ($apiState === \danog\MadelineProto\API::WAITING_SIGNUP) {
                        $state['step'] = 'signup';
                    } elseif ($apiState === \danog\MadelineProto\API::LOGGED_IN) {
                        $this->finishTelegramLogin($session);
                        return;
                    } else {
                        $state['step'] = 'code';
                        $error = 'Telegram needs another step. Please try again.';
                    }
                } elseif ($action === 'password') {
                    $session = (string) ($state['session'] ?? '');
                    $password = (string) ($_POST['password'] ?? '');
                    if ($session === '' || $password === '') {
                        throw new \RuntimeException('Enter your Telegram 2FA password.');
                    }
                    $result = $this->telegram->submitPassword($session, $password);
                    $apiState = (int) ($result['state'] ?? $this->telegram->state($session));
                    if ($apiState === \danog\MadelineProto\API::LOGGED_IN) {
                        $this->finishTelegramLogin($session);
                        return;
                    }
                    $state['step'] = 'password';
                    $error = 'Password was not accepted. Try again.';
                } elseif ($action === 'signup') {
                    $session = (string) ($state['session'] ?? '');
                    $first = trim((string) ($_POST['first_name'] ?? ''));
                    $last = trim((string) ($_POST['last_name'] ?? ''));
                    if ($session === '' || $first === '') {
                        throw new \RuntimeException('First name is required.');
                    }
                    $this->telegram->submitSignup($session, $first, $last);
                    $this->finishTelegramLogin($session);
                    return;
                } elseif ($action === 'cancel') {
                    unset($_SESSION['tg_login']);
                    header('Location: ' . $this->url('/login'), true, 303);
                    exit;
                }
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }

        $_SESSION['tg_login'] = $state;
        $this->renderTelegramLogin($state, $error);
    }

    /**
     * Start a web session for a Telegram account regardless of status.
     * Pending/suspended accounts are confined to Profile by
     * confineLimitedSession(); active accounts get the full panel.
     *
     * @param array<string,mixed> $user
     */
    private function startTelegramSession(array $user): void
    {
        session_regenerate_id(true);
        $_SESSION['auth'] = true;
        $_SESSION['is_owner'] = false;
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['auth_time'] = time();
        $_SESSION['ua_hash'] = $this->uaHash();
        $_SESSION['csrf'] = Util::randomToken(24);
    }

    private function finishTelegramLogin(string $session): void
    {
        $self = $this->telegram->self($session);
        $telegramId = (int) ($self['id'] ?? 0);
        if ($telegramId <= 0) {
            throw new \RuntimeException('Could not determine Telegram account ID.');
        }
        $sessionPath = $this->telegram->sessionPath($session);
        $user = $this->users->findByTelegramId($telegramId);
        if ($user === null) {
            $id = $this->users->create($telegramId, $self, $sessionPath);
            $user = $this->users->get($id);
        } else {
            $this->users->updateProfile((int) $user['id'], $self, $sessionPath);
            $user = $this->users->get((int) $user['id']);
        }
        if ($user === null) {
            throw new \RuntimeException('Could not create the web account.');
        }
        $this->users->touchLogin((int) $user['id']);

        unset($_SESSION['tg_login']);
        $this->startTelegramSession($user);
        $destination = (string) $user['status'] === Users::STATUS_ACTIVE ? '/channels' : '/profile';
        header('Location: ' . $this->url($destination), true, 303);
        exit;
    }

    /**
     * Absolute OAuth redirect URI registered in Google Cloud Console.
     * Path-based, matching the panel's normal pretty URLs.
     */
    private function googleRedirectUri(): string
    {
        return rtrim($this->config->appUrl, '/') . '/google/callback';
    }

    private function googleOAuth2(string $state = ''): OAuth2
    {
        return new OAuth2([
            'clientId' => $this->config->googleClientId,
            'clientSecret' => $this->config->googleClientSecret,
            'redirectUri' => $this->googleRedirectUri(),
            'authorizationUri' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'tokenCredentialUri' => 'https://oauth2.googleapis.com/token',
            'state' => $state,
            'scope' => 'openid email profile',
        ]);
    }

    /**
     * Entry point for both flows:
     *   /google            sign in with a linked Google account
     *   /google&mode=link  link Google to the signed-in Telegram user
     * Unavailable (503 / hidden UI) unless GOOGLE_CLIENT_ID and
     * GOOGLE_CLIENT_SECRET are both configured.
     */
    private function startGoogleFlow(): void
    {
        if (!$this->config->googleConfigured()) {
            $this->renderLogin('Google sign-in is not configured by the administrator.', 503);
        }
        $mode = (string) ($_GET['mode'] ?? 'login');
        if ($mode !== 'link') {
            $mode = 'login';
        }
        if ($mode === 'link') {
            $user = $this->sessionTelegramUser();
            if ($user === null) {
                $this->renderLogin('Sign in with Telegram first, then link your Google account from your Profile page.', 403);
            }
        }

        $state = bin2hex(random_bytes(32));
        $_SESSION['google_oauth'] = ['state' => $state, 'mode' => $mode, 'ts' => time()];
        try {
            $url = (string) $this->googleOAuth2($state)
                ->buildFullAuthorizationUri(['access_type' => 'online', 'prompt' => 'select_account']);
        } catch (\Throwable $e) {
            $this->renderLogin('Could not start Google sign-in: ' . $e->getMessage(), 503);
        }
        header('Location: ' . $url, true, 303);
        exit;
    }

    private function handleGoogleCallback(): void
    {
        $stored = $_SESSION['google_oauth'] ?? null;
        unset($_SESSION['google_oauth']);
        $mode = is_array($stored) && ($stored['mode'] ?? '') === 'link' ? 'link' : 'login';

        if (!$this->config->googleConfigured()) {
            $this->googleFail($mode, 'Google sign-in is not configured by the administrator.', 503);
        }
        $error = trim((string) ($_GET['error'] ?? ''));
        if ($error !== '') {
            $this->googleFail($mode, 'Google sign-in was cancelled or failed (' . $error . ').', 403);
        }
        $code = trim((string) ($_GET['code'] ?? ''));
        $state = trim((string) ($_GET['state'] ?? ''));
        if (!is_array($stored) || $code === '' || $state === '' || !hash_equals((string) ($stored['state'] ?? ''), $state)) {
            $this->googleFail($mode, 'Invalid or expired Google sign-in attempt. Please try again.', 403);
        }

        try {
            $oauth2 = $this->googleOAuth2();
            $oauth2->setGrantType('authorization_code');
            $oauth2->setCode($code);
            $tokens = $oauth2->fetchAuthToken();
            $accessToken = (string) ($oauth2->getAccessToken() ?? ($tokens['access_token'] ?? ''));
        } catch (\Throwable) {
            $accessToken = '';
        }
        if ($accessToken === '') {
            $this->googleFail($mode, 'Could not complete Google sign-in. Please try again.', 502);
        }

        $info = $this->googleUserInfo($accessToken);
        $sub = trim((string) ($info['sub'] ?? ''));
        $email = trim((string) ($info['email'] ?? ''));
        if ($sub === '') {
            $this->googleFail($mode, 'Google did not return an account identity. Please try again.', 502);
        }

        if ($mode === 'link') {
            $user = $this->sessionTelegramUser();
            if ($user === null) {
                $this->renderLogin('Sign in with Telegram first, then link your Google account from your Profile page.', 403);
            }
            try {
                $this->users->linkGoogle((int) $user['id'], $sub, $email);
            } catch (\Throwable $e) {
                $this->renderProfile($user, $e->getMessage());
            }
            $fresh = $this->users->get((int) $user['id']) ?? $user;
            $this->renderProfile($fresh, null, 'Google account linked' . ($email !== '' ? ": {$email}" : '') . '. You can now sign in with Google.');
        }

        $user = $this->users->findByGoogleSub($sub);
        if ($user === null) {
            $this->renderLogin('This Google account is not linked to any user. Sign in with Telegram and link it first from your Profile page.', 403);
        }
        // Keep the displayed email fresh; identity (sub) is unchanged.
        if ($email !== '' && $email !== (string) ($user['google_email'] ?? '')) {
            try {
                $this->users->linkGoogle((int) $user['id'], $sub, $email);
            } catch (\Throwable) {
                // Non-fatal: the link itself is already valid.
            }
        }
        $this->users->touchLogin((int) $user['id']);
        $this->startTelegramSession($user);
        $destination = (string) $user['status'] === Users::STATUS_ACTIVE ? '/' : '/profile';
        header('Location: ' . $this->url($destination), true, 303);
        exit;
    }

    /**
     * Return a fresh sign-in message (current date + random string) for the
     * wallet to sign. The challenge is kept in the session so the callback
     * can rebuild the exact same message and check it once.
     */
    private function metamaskNonce(): void
    {
        $mode = (string) ($_GET['mode'] ?? 'login') === 'link' ? 'link' : 'login';
        if ($mode === 'link' && $this->sessionTelegramUser() === null) {
            Util::json(['error' => 'Sign in with Telegram first, then link MetaMask from your Profile page.'], 403);
        }
        $address = EthereumSignature::normalizeAddress((string) ($_GET['address'] ?? ''));
        if ($address === null) {
            Util::json(['error' => 'MetaMask did not return a valid wallet address.'], 422);
        }
        $date = gmdate('Y-m-d\\TH:i:s\\Z');
        $nonce = bin2hex(random_bytes(16));
        $message = self::metamaskMessage($address, $date, $nonce);
        $_SESSION['metamask_challenge'] = [
            'address' => $address,
            'mode' => $mode,
            'date' => $date,
            'nonce' => $nonce,
            'ts' => time(),
        ];
        Util::json(['message' => $message]);
    }

    private static function metamaskMessage(string $address, string $date, string $nonce): string
    {
        return "TG Uploader wants you to sign in with your MetaMask wallet:\n"
            . $address . "\n\n"
            . 'Sign in request' . "\n"
            . 'Date: ' . $date . "\n"
            . 'Nonce: ' . $nonce;
    }

    /**
     * Verify the signed message and either link the wallet to the signed-in
     * Telegram user (mode=link) or start a session for the linked user.
     */
    private function handleMetamaskCallback(): void
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            $this->renderLogin('Invalid MetaMask request. Open the login page and try again.', 405);
        }
        $this->requireCsrf();
        $stored = $_SESSION['metamask_challenge'] ?? null;
        unset($_SESSION['metamask_challenge']);
        $mode = is_array($stored) && ($stored['mode'] ?? '') === 'link' ? 'link' : 'login';

        $fail = function (string $message, int $status = 403) use ($mode): void {
            if ($mode === 'link') {
                $user = $this->sessionTelegramUser();
                if ($user !== null) {
                    $this->renderProfile($user, $message);
                }
            }
            $this->renderLogin($message, $status);
        };

        if (!is_array($stored) || time() - (int) ($stored['ts'] ?? 0) > 600) {
            $fail('Invalid or expired MetaMask sign-in attempt. Please try again.');
        }
        $expectedAddress = EthereumSignature::normalizeAddress((string) ($stored['address'] ?? ''));
        $address = EthereumSignature::normalizeAddress((string) ($_POST['address'] ?? ''));
        $signature = (string) ($_POST['signature'] ?? '');
        $date = (string) ($stored['date'] ?? '');
        $nonce = (string) ($stored['nonce'] ?? '');
        if ($expectedAddress === null || $address === null || $date === '' || $nonce === '' || !hash_equals($expectedAddress, $address)) {
            $fail('Invalid MetaMask sign-in attempt. Please try again.');
        }
        $message = self::metamaskMessage($expectedAddress, $date, $nonce);
        if (!EthereumSignature::verify($message, $signature, $expectedAddress)) {
            $fail('MetaMask signature could not be verified. Please try again.');
        }

        if ($mode === 'link') {
            $user = $this->sessionTelegramUser();
            if ($user === null) {
                $this->renderLogin('Sign in with Telegram first, then link MetaMask from your Profile page.', 403);
            }
            try {
                $this->users->linkMetamask((int) $user['id'], $expectedAddress);
            } catch (\Throwable $e) {
                $this->renderProfile($user, $e->getMessage());
            }
            $fresh = $this->users->get((int) $user['id']) ?? $user;
            $this->renderProfile($fresh, null, 'MetaMask wallet linked (' . $expectedAddress . '). You can now sign in with MetaMask.');
        }

        $user = $this->users->findByMetamaskAddress($expectedAddress);
        if ($user === null) {
            $this->renderLogin('This MetaMask wallet is not linked to any user. Sign in with Telegram and link it first from your Profile page.', 403);
        }
        $this->users->touchLogin((int) $user['id']);
        $this->startTelegramSession($user);
        $destination = (string) $user['status'] === Users::STATUS_ACTIVE ? '/' : '/profile';
        header('Location: ' . $this->url($destination), true, 303);
        exit;
    }

    private function googleFail(string $mode, string $message, int $status = 403): never
    {
        if ($mode === 'link') {
            $user = $this->sessionTelegramUser();
            if ($user !== null) {
                $this->renderProfile($user, $message);
            }
        }
        $this->renderLogin($message, $status);
    }

    /** @return array<string,mixed> Google userinfo payload (empty on failure). */
    private function googleUserInfo(string $accessToken): array
    {
        $handle = curl_init('https://openidconnect.googleapis.com/v1/userinfo');
        if ($handle === false) {
            return [];
        }
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => 'tg-uploader/1.0',
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
        ]);
        $body = curl_exec($handle);
        $httpCode = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($httpCode !== 200 || !is_string($body) || $body === '') {
            return [];
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function renderTelegramLogin(array $state, ?string $error = null): void
    {
        http_response_code($error !== null ? 422 : 200);
        $base = htmlspecialchars($this->config->basePath === '/' ? '' : $this->config->basePath, ENT_QUOTES);
        $csrf = htmlspecialchars((string) ($_SESSION['csrf'] ?? ''), ENT_QUOTES);
        $actionUrl = htmlspecialchars($this->url('/telegram'), ENT_QUOTES);
        $loginUrl = htmlspecialchars($this->url('/login'), ENT_QUOTES);
        $step = (string) ($state['step'] ?? 'phone');
        $phone = Util::e((string) ($state['phone'] ?? ''));
        $errorHtml = $error ? '<p class="error">' . Util::e($error) . '</p>' : '';
        $body = '';
        if ($step === 'code') {
            $body = <<<HTML
  <p class="muted">We sent a login code to {$phone}. Enter it below.</p>
  <label>Login code
    <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" required autofocus>
  </label>
  <input type="hidden" name="action" value="code">
  <button type="submit">Verify code</button>
HTML;
        } elseif ($step === 'password') {
            $body = <<<HTML
  <p class="muted">This Telegram account has two-step verification enabled. Enter your Telegram password.</p>
  <label>2FA password
    <input type="password" name="password" autocomplete="current-password" required autofocus>
  </label>
  <input type="hidden" name="action" value="password">
  <button type="submit">Verify password</button>
HTML;
        } elseif ($step === 'signup') {
            $body = <<<HTML
  <p class="muted">This phone number is not registered on Telegram yet. Enter a name to create the account.</p>
  <label>First name
    <input type="text" name="first_name" required autofocus>
  </label>
  <label>Last name (optional)
    <input type="text" name="last_name">
  </label>
  <input type="hidden" name="action" value="signup">
  <button type="submit">Create account</button>
HTML;
        } else {
            $body = <<<HTML
  <p class="muted">Sign in with your Telegram phone number. After approval by the administrator, you'll be able to upload to channels where you are an admin.</p>
  <label>Phone number
    <input type="tel" name="phone" value="{$phone}" placeholder="+37060000000" autocomplete="tel" required autofocus>
  </label>
  <input type="hidden" name="action" value="phone">
  <button type="submit">Send code</button>
HTML;
        }
        header('Content-Type: text/html; charset=utf-8');
        echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>TG Uploader · Telegram sign-in</title>
<script src="{$base}/assets/theme.js"></script>
<link rel="stylesheet" href="{$base}/assets/app.css">
<link rel="icon" href="{$base}/assets/favicon.svg" type="image/svg+xml">
</head>
<body class="login-page">
<main class="login-card setup-card">
  <h1>Telegram sign-in</h1>
  {$errorHtml}
  <form method="post" action="{$actionUrl}" autocomplete="off">
    <input type="hidden" name="_csrf" value="{$csrf}">
    {$body}
  </form>
  <form method="post" action="{$actionUrl}" class="mt-12">
    <input type="hidden" name="_csrf" value="{$csrf}">
    <input type="hidden" name="action" value="cancel">
    <div class="row">
      <button type="submit" class="ghost">Start over</button>
      <a class="button ghost" href="{$loginUrl}">Back to login</a>
    </div>
  </form>
</main>
</body>
</html>
HTML;
        exit;
    }

    private function handleChannels(string $method): void
    {
        if ($this->isOwner()) {
            header('Location: ' . $this->url('/setup'), true, 303);
            exit;
        }
        $user = $this->currentUser();
        if ($user === null) {
            header('Location: ' . $this->url('/login'), true, 303);
            exit;
        }
        $error = null;
        $notice = null;
        if ($method === 'POST') {
            $this->requireCsrf();
            $action = (string) ($_POST['action'] ?? 'refresh');
            if ($action === 'refresh') {
                try {
                    $count = $this->refreshUserChannels($user);
                    if ($count === 0) {
                        $notice = 'No channels found where you are an admin.';
                    } else {
                        $notice = "Found {$count} channel(s) where you are an admin.";
                    }
                    $botId = $this->botApi->botId();
                    if ($botId === null) {
                        $notice .= ' Could not verify bot admin status: ' . ($this->botApi->lastError() ?? 'unknown error') . '. All channels are marked “add bot as admin” until the bot is configured.';
                    }
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                }
            }
        }
        $this->renderChannels($user, $error, $notice);
    }

    /** @param array<string,mixed> $user */
    /**
     * Re-sync the Telegram account's admin channels with the local database.
     * Returns the number of channels where the account is an admin (regardless
     * of whether the bot has been added as admin yet).
     *
     * @param array<string,mixed> $user
     */
    private function refreshUserChannels(array $user): int
    {
        $sessionPath = (string) $user['session_path'];
        $sessionName = basename($sessionPath);
        if (str_ends_with($sessionName, '.madeline')) {
            $sessionName = substr($sessionName, 0, -strlen('.madeline'));
        }
        // MadelineProto v8 stores sessions as directories (*.madeline), not single files.
        if ($sessionName === '' || (!is_dir($sessionPath) && !is_file($sessionPath))) {
            return 0;
        }

        try {
            $adminChannels = $this->telegram->listAdminChannels($sessionName);
        } catch (\Throwable $e) {
            $this->users->replaceChannels((int) $user['id'], []);
            throw $e;
        }

        $botId = $this->botApi->botId();
        $channels = [];
        foreach ($adminChannels as $channel) {
            $status = Users::CHANNEL_NEEDS_BOT;
            if ($botId !== null) {
                try {
                    $status = $this->botApi->isBotAdmin((string) $channel['peer_id'], $botId)
                        ? Users::CHANNEL_READY
                        : Users::CHANNEL_NEEDS_BOT;
                } catch (\Throwable) {
                    // Individual bot check failure shouldn't drop the channel.
                }
            }
            $channels[] = $channel + ['status' => $status];
        }
        $this->users->replaceChannels((int) $user['id'], $channels);
        return count($channels);
    }

    /** @param array<string,mixed> $user */
    private function renderChannels(array $user, ?string $error = null, ?string $notice = null): void
    {
        $base = htmlspecialchars($this->config->basePath === '/' ? '' : $this->config->basePath, ENT_QUOTES);
        $csrf = htmlspecialchars((string) ($_SESSION['csrf'] ?? ''), ENT_QUOTES);
        $url = htmlspecialchars($this->url('/channels'), ENT_QUOTES);
        $siteNav = $this->renderSiteNav('/channels');
        $channels = $this->users->listChannels((int) $user['id']);
        $bot = $this->botApi->getMe();
        $botName = is_array($bot) && (string) ($bot['username'] ?? '') !== '' ? '@' . (string) $bot['username'] : 'the bot';
        $rows = '';
        foreach ($channels as $ch) {
            $title = Util::e((string) $ch['title']);
            $username = Util::e((string) ($ch['username'] ?? ''));
            $peer = Util::e((string) $ch['peer_id']);
            $status = (string) $ch['status'] === Users::CHANNEL_READY
                ? '<span class="pill pill-ok">ready</span>'
                : '<span class="pill pill-bad">add bot as admin</span>';
            $rows .= "<tr><td>{$title}<div class=\"muted\">{$username}</div></td><td><code>{$peer}</code></td><td>{$status}</td></tr>";
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="3" class="muted">No channels found yet. Make sure you are an administrator (not just a member) in the channel, then click “Refresh channels”. If you just added the bot as admin, click Refresh again.</td></tr>';
        }
        $errorHtml = $error ? '<p class="error">' . Util::e($error) . '</p>' : '';
        $noticeHtml = $notice ? '<p class="notice">' . Util::e($notice) . '</p>' : '';
        $profileUrl = htmlspecialchars($this->url('/profile'), ENT_QUOTES);
        header('Content-Type: text/html; charset=utf-8');
        echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>TG Uploader · Channels</title>
<script src="{$base}/assets/theme.js"></script>
<link rel="stylesheet" href="{$base}/assets/app.css">
<link rel="icon" href="{$base}/assets/favicon.svg" type="image/svg+xml">
</head>
<body>
{$siteNav}
<main class="login-card setup-card setup-wide">
  <div class="setup-head">
    <div>
      <h1>Your channels</h1>
      <p class="muted">Channels where you are a Telegram admin. Add {$botName} as an admin to a channel, then refresh.</p>
    </div>
  </div>
  {$noticeHtml}{$errorHtml}
  <form method="post" action="{$url}">
    <input type="hidden" name="_csrf" value="{$csrf}">
    <input type="hidden" name="action" value="refresh">
    <div class="row">
      <button type="submit">Refresh channels</button>
    </div>
  </form>
  <div class="table-wrap mt-16">
    <table class="channels-table stack-table">
      <thead><tr><th>Channel</th><th>ID</th><th>Status</th></tr></thead>
      <tbody>{$rows}</tbody>
    </table>
  </div>
</main>
</body>
</html>
HTML;
        exit;
    }

    /**
     * Telegram account behind the current session, regardless of status.
     * Used by /profile, the status banner, Google linking and the route
     * confinement so pending/suspended users stay signed in but cannot use
     * the uploader (isAuthed() requires an active account).
     *
     * @return array<string,mixed>|null
     */
    private function sessionTelegramUser(): ?array
    {
        if (($_SESSION['auth'] ?? false) !== true || ($_SESSION['is_owner'] ?? true) !== false) {
            return null;
        }
        if ((int) ($_SESSION['auth_time'] ?? 0) < time() - 7 * 86400) {
            return null;
        }
        if (!hash_equals((string) ($_SESSION['ua_hash'] ?? ''), $this->uaHash())) {
            return null;
        }
        $id = (int) ($_SESSION['user_id'] ?? 0);
        return $id > 0 ? $this->users->get($id) : null;
    }

    private function handleProfile(string $method): void
    {
        if ($this->isOwner()) {
            // The owner password account has no user row/profile.
            header('Location: ' . $this->url('/'), true, 303);
            exit;
        }
        $user = $this->sessionTelegramUser() ?? $this->currentUser();
        if ($user === null) {
            if (($_SESSION['auth'] ?? false) === true) {
                // Session exists but the account is gone (e.g. deleted by
                // the owner); clear it instead of looping on the login page.
                $this->logout();
            }
            header('Location: ' . $this->url('/login'), true, 303);
            exit;
        }
        $error = null;
        $notice = null;
        if ($method === 'POST') {
            $this->requireCsrf();
            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'google_unlink') {
                $this->users->unlinkGoogle((int) $user['id']);
                $notice = 'Google account unlinked. You can link a Google account again any time below.';
                $user = $this->users->get((int) $user['id']) ?? $user;
            } elseif ($action === 'metamask_unlink') {
                $this->users->unlinkMetamask((int) $user['id']);
                $notice = 'MetaMask wallet unlinked. You can link a MetaMask wallet again any time below.';
                $user = $this->users->get((int) $user['id']) ?? $user;
            } elseif ($action === 'delete_account') {
                if ((string) ($_POST['confirm_delete'] ?? '') !== '1') {
                    $error = 'Tick the confirmation box to delete your account.';
                } else {
                    $purged = $this->users->delete((int) $user['id']);
                    $this->removeUserFiles($purged);
                    // Account is gone; end the session like a logout.
                    $this->logout();
                }
            }
        }
        $this->renderProfile($user, $error, $notice);
    }

    /**
     * Delete on-disk leftovers of a purged user: the per-user Telegram
     * session, chunk-upload directories and job temp files. Every path is
     * verified to stay inside its runtime directory first. Local source
     * files outside the runtime dirs are never touched.
     *
     * @param array{session_path:?string,job_ids:list<int>,upload_ids:list<string>} $purged
     */
    private function removeUserFiles(array $purged): void
    {
        $sessionPath = $purged['session_path'] ?? null;
        if (is_string($sessionPath) && $sessionPath !== '') {
            $this->removePathWithin($sessionPath, $this->config->userSessionDir);
        }
        foreach ($purged['upload_ids'] ?? [] as $uploadId) {
            $name = basename((string) $uploadId);
            if ($name !== '') {
                $this->removePathWithin($this->config->chunkDir . '/' . $name, $this->config->chunkDir);
            }
        }
        foreach ($purged['job_ids'] ?? [] as $jobId) {
            $jobId = (int) $jobId;
            if ($jobId > 0) {
                foreach (glob($this->config->tmpDir . '/job-' . $jobId . '-*') ?: [] as $file) {
                    $this->removePathWithin((string) $file, $this->config->tmpDir);
                }
                $staged = DownloadService::pathFor($this->config, $jobId);
                if (is_file($staged)) {
                    $this->removePathWithin($staged, $this->config->downloadDir);
                }
            }
        }
    }

    /** Recursively delete $path (file or directory) only when it is inside $baseDir. */
    private function removePathWithin(string $path, string $baseDir): void
    {
        $base = realpath($baseDir);
        $target = realpath($path);
        if ($base === false || $target === false) {
            return;
        }
        if ($target !== $base && !str_starts_with($target, $base . '/')) {
            return;
        }
        if (is_dir($target)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($target, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($target);
        } else {
            @unlink($target);
        }
    }

    /** @param array<string,mixed> $user */
    private function renderProfile(array $user, ?string $error = null, ?string $notice = null): void
    {
        $base = htmlspecialchars($this->config->basePath === '/' ? '' : $this->config->basePath, ENT_QUOTES);
        $csrf = htmlspecialchars((string) ($_SESSION['csrf'] ?? ''), ENT_QUOTES);
        $url = htmlspecialchars($this->url('/profile'), ENT_QUOTES);
        $siteNav = $this->renderSiteNav('/profile');
        $channelsUrl = htmlspecialchars($this->url('/channels'), ENT_QUOTES);

        $name = Util::e(trim((string) ($user['first_name'] ?? '') . ' ' . (string) ($user['last_name'] ?? '')) ?: 'Telegram user');
        $username = Util::e((string) ($user['username'] ?? '') ?: '—');
        $phone = Util::e((string) ($user['phone'] ?? '') ?: '—');
        $telegramId = Util::e((string) ($user['telegram_id'] ?? ''));
        $status = (string) ($user['status'] ?? '');
        $statusPill = $status === Users::STATUS_ACTIVE
            ? '<span class="pill pill-ok">active</span>'
            : ($status === Users::STATUS_SUSPENDED
                ? '<span class="pill pill-bad">suspended</span>'
                : '<span class="pill pill-muted">pending approval</span>');
        $memberSince = !empty($user['created_at']) ? Util::e(date('Y-m-d', (int) $user['created_at'])) : '—';
        $lastLogin = !empty($user['last_login_at']) ? Util::e(date('Y-m-d H:i', (int) $user['last_login_at'])) : 'never';

        // Optional Google linking: rendered only when the administrator has
        // configured GOOGLE_CLIENT_ID/GOOGLE_CLIENT_SECRET.
        $googleHtml = '';
        if ($this->config->googleConfigured()) {
            $googleLinkUrl = htmlspecialchars($this->url('/google') . '?mode=link', ENT_QUOTES);
            $redirectUri = Util::e($this->googleRedirectUri());
            if ((string) ($user['google_sub'] ?? '') !== '') {
                $linkedEmail = Util::e((string) ($user['google_email'] ?? '') ?: 'Google account');
                $googleHtml = <<<HTML
  <section class="panel">
    <h2>Google account</h2>
    <p class="muted">Linked to <strong>{$linkedEmail}</strong>. You can sign in with this Google account instead of Telegram phone login. Your user status and channels are unchanged.</p>
    <form method="post" action="{$url}" class="actions-form">
      <input type="hidden" name="_csrf" value="{$csrf}">
      <button type="submit" name="action" value="google_unlink" class="ghost">Unlink Google</button>
    </form>
  </section>
HTML;
            } else {
                $googleHtml = <<<HTML
  <section class="panel">
    <h2>Google account</h2>
    <p class="muted">Not linked. Linking a Google account lets you sign in with Google next time; your status and channels stay the same. (Administrator setup: register this redirect URI in Google Cloud Console: <code>{$redirectUri}</code>)</p>
    <p><a class="button" href="{$googleLinkUrl}">Link Google account</a></p>
  </section>
HTML;
            }
        }

        // Optional MetaMask linking. MetaMask needs no server configuration;
        // the button works whenever the browser has the MetaMask extension.
        $metamaskHtml = '';
        $metamaskNonceUrl = htmlspecialchars($this->url('/metamask/nonce'), ENT_QUOTES);
        $metamaskCallbackUrl = htmlspecialchars($this->url('/metamask/callback'), ENT_QUOTES);
        $linkedWallet = EthereumSignature::normalizeAddress((string) ($user['metamask_address'] ?? ''));
        if ($linkedWallet !== null) {
            $metamaskHtml = <<<HTML
  <section class="panel">
    <h2>MetaMask</h2>
    <p class="muted">Linked to <strong><code>{$linkedWallet}</code></strong>. You can sign in with MetaMask instead of Telegram phone login. Each sign-in asks you to sign a message with the current date and a random string. Your user status and channels are unchanged.</p>
    <form method="post" action="{$url}" class="actions-form">
      <input type="hidden" name="_csrf" value="{$csrf}">
      <button type="submit" name="action" value="metamask_unlink" class="ghost">Unlink MetaMask</button>
    </form>
  </section>
HTML;
        } else {
            $metamaskHtml = <<<HTML
  <section class="panel">
    <h2>MetaMask</h2>
    <p class="muted">Not linked. Linking a MetaMask wallet lets you sign in with MetaMask next time; your status and channels stay the same. You will be asked to sign a message with the current date and a random string.</p>
    <p><button type="button" class="ghost" data-metamask-button data-mode="link" data-nonce-url="{$metamaskNonceUrl}" data-callback-url="{$metamaskCallbackUrl}" data-csrf="{$csrf}">Link MetaMask</button> <span class="muted" data-metamask-error></span></p>
  </section>
HTML;
        }

        $errorHtml = $error ? '<p class="error">' . Util::e($error) . '</p>' : '';
        $noticeHtml = $notice ? '<p class="notice">' . Util::e($notice) . '</p>' : '';
        header('Content-Type: text/html; charset=utf-8');
        echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>TG Uploader · Profile</title>
<script src="{$base}/assets/theme.js"></script>
<script src="{$base}/assets/metamask.js" defer></script>
<link rel="stylesheet" href="{$base}/assets/app.css">
<link rel="icon" href="{$base}/assets/favicon.svg" type="image/svg+xml">
</head>
<body>
{$siteNav}
<main class="login-card setup-card setup-wide">
  <div class="setup-head">
    <div>
      <h1>Profile</h1>
      <p class="muted">Your Telegram account on this panel.</p>
    </div>
  </div>
  {$noticeHtml}{$errorHtml}
  <section class="panel">
    <h2>{$name}</h2>
    <div class="table-wrap">
      <table class="profile-table stack-table">
        <tbody>
          <tr><td class="muted">Username</td><td>{$username}</td></tr>
          <tr><td class="muted">Phone</td><td>{$phone}</td></tr>
          <tr><td class="muted">Telegram ID</td><td><code>{$telegramId}</code></td></tr>
          <tr><td class="muted">Status</td><td>{$statusPill}</td></tr>
          <tr><td class="muted">Member since</td><td>{$memberSince}</td></tr>
          <tr><td class="muted">Last login</td><td>{$lastLogin}</td></tr>
        </tbody>
      </table>
    </div>
  </section>
  {$googleHtml}
  {$metamaskHtml}
  <section class="panel danger-zone">
    <h2>Delete account</h2>
    <p class="muted">Permanently deletes your account and all data tied to it: your profile and phone number, linked Google and MetaMask accounts, channel list, job history (including queued and running jobs) and unfinished uploads, plus your saved Telegram session on this server. Files you uploaded from your own computer or folders are not touched — those live outside the panel. This cannot be undone: signing in again afterwards starts over as a new pending user who needs approval.</p>
    <form method="post" action="{$url}">
      <input type="hidden" name="_csrf" value="{$csrf}">
      <label class="checkbox-row">
        <input type="checkbox" name="confirm_delete" value="1">
        <span>I understand my account and all its data will be permanently deleted.</span>
      </label>
      <button type="submit" name="action" value="delete_account" class="danger">Delete my account permanently</button>
    </form>
  </section>
</main>
</body>
</html>
HTML;
        exit;
    }

    private function handleUsers(string $method): void
    {
        $error = null;
        $notice = null;
        if ($method === 'POST') {
            $this->requireCsrf();
            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'export') {
                $this->downloadUsersExport();
            }
            if ($action === 'import') {
                [$notice, $error] = $this->importUsersUpload();
                $this->renderUsers($error, $notice);
            }
            $id = (int) ($_POST['user_id'] ?? 0);
            $user = $id > 0 ? $this->users->get($id) : null;
            if ($user === null) {
                $error = 'User not found.';
            } else {
                try {
                    if ($action === 'approve') {
                        $this->users->setStatus($id, Users::STATUS_ACTIVE);
                        $notice = 'User approved.';
                    } elseif ($action === 'suspend') {
                        $this->users->setStatus($id, Users::STATUS_SUSPENDED);
                        $notice = 'User suspended.';
                    } elseif ($action === 'delete') {
                        $purged = $this->users->delete($id);
                        $this->removeUserFiles($purged);
                        $notice = 'User deleted (account, channels, jobs, uploads and saved session removed).';
                    }
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                }
            }
        }
        $this->renderUsers($error, $notice);
    }

    private function downloadUsersExport(): never
    {
        $json = json_encode($this->users->exportAll(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $this->renderUsers('Could not encode the users export as JSON.');
        }
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="tg-users-' . date('Ymd-His') . '.json"');
        header('Content-Length: ' . strlen($json));
        header('Cache-Control: no-store');
        echo $json;
        exit;
    }

    /** @return array{0:?string,1:?string} [notice, error] */
    private function importUsersUpload(): array
    {
        $file = $_FILES['import_file'] ?? null;
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return [null, 'Choose a users export .json file to import.'];
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return [null, 'Uploaded file could not be read.'];
        }
        if ($size <= 0 || $size > 5 * 1024 * 1024) {
            return [null, 'Import file must be non-empty and no larger than 5 MB.'];
        }
        $raw = file_get_contents($tmp);
        if ($raw === false || trim($raw) === '') {
            return [null, 'Import file is empty.'];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return [null, 'Import file is not valid JSON: ' . json_last_error_msg()];
        }
        $mode = strtolower(trim((string) ($_POST['import_mode'] ?? 'upsert'))) === 'skip' ? 'skip' : 'upsert';
        try {
            $result = $this->users->importAll($data, $mode);
        } catch (\Throwable $e) {
            return [null, 'Import failed: ' . $e->getMessage()];
        }
        $notice = "Import complete: {$result['created']} created, {$result['updated']} updated, "
            . "{$result['skipped']} skipped ({$result['channels']} channel(s) imported). "
            . 'Imported accounts keep their exported status — users sign in with Telegram '
            . '(phone/code) on this server without needing approval again. Telegram sessions '
            . 'are not transferred.';
        return [$notice, null];
    }


    /**
     * @return array<string,string> name => absolute path
     */
    private function logFiles(): array
    {
        $dir = rtrim($this->config->logDir, '/');
        $files = [
            'worker' => $dir . '/worker.log',
            'bot' => $dir . '/bot.log',
            'web' => $dir . '/web.log',
            'daemon' => $dir . '/daemon.log',
            'madeline' => $dir . '/MadelineProto.log',
        ];
        foreach (glob($dir . '/*.log') ?: [] as $path) {
            if (!is_file($path)) continue;
            $base = basename($path);
            $name = preg_replace('/\\.log$/', '', $base) ?: $base;
            $key = strtolower((string) $name);
            if (!isset($files[$key])) {
                $files[$key] = $path;
            }
        }
        return $files;
    }

    private function tailFile(string $path, int $lines = 200, int $maxBytes = 262144): string
    {
        if (!is_file($path) || !is_readable($path)) {
            return '';
        }
        $size = (int) @filesize($path);
        if ($size <= 0) {
            return '';
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return '';
        }
        $read = min($size, $maxBytes);
        if ($read < $size) {
            fseek($fh, -$read, SEEK_END);
        }
        $data = stream_get_contents($fh) ?: '';
        fclose($fh);
        if ($read < $size) {
            $pos = strpos($data, "\n");
            if ($pos !== false) {
                $data = substr($data, $pos + 1);
            }
            $data = "[... showing last " . Util::formatBytes(strlen($data)) . " of " . Util::formatBytes($size) . " ...]\n" . $data;
        }
        $parts = preg_split("/\\r?\\n/", rtrim($data, "\n"));
        if (!is_array($parts)) {
            return $data;
        }
        if (count($parts) > $lines) {
            $parts = array_slice($parts, -$lines);
        }
        return implode("\n", $parts);
    }

    private function handleLogs(string $method): void
    {
        $this->renderLogs();
    }

    private function clearLogApi(): void
    {
        try {
            $body = Util::readJsonBody();
        } catch (\Throwable) {
            $body = [];
        }
        $name = trim((string) ($body['file'] ?? ($_GET['file'] ?? '')));
        $files = $this->logFiles();
        if ($name === '' || !isset($files[$name])) {
            $lower = strtolower($name);
            if ($name !== '' && isset($files[$lower])) {
                $name = $lower;
            } else {
                $this->error('Unknown log file', 422);
            }
        }
        $path = $files[$name];
        $dir = realpath($this->config->logDir);
        $real = realpath($path);
        $target = $real !== false ? $real : $path;
        $dirPrefix = $dir !== false ? ($dir . DIRECTORY_SEPARATOR) : (rtrim($this->config->logDir, '/') . '/');
        if (!str_starts_with($target, $dirPrefix)) {
            $this->error('Invalid log path', 400);
        }
        if (!is_file($path)) {
            Util::json(['ok' => true, 'file' => $name, 'cleared' => false, 'missing' => true]);
        }
        $ok = @file_put_contents($path, '', LOCK_EX);
        if ($ok === false) {
            $this->error('Failed to clear log file', 500);
        }
        @chmod($path, 0600);
        clearstatcache(true, $path);
        Util::json(['ok' => true, 'file' => $name, 'cleared' => true, 'size' => 0]);
    }

    private function logsApi(): void
    {
        $files = $this->logFiles();
        $name = trim((string) ($_GET['file'] ?? ''));
        if ($name === '' || !isset($files[$name])) {
            $lower = strtolower($name);
            if ($name !== '' && isset($files[$lower])) {
                $name = $lower;
            } else {
                $name = '';
                foreach (['worker', 'bot', 'daemon', 'web', 'madeline', 'madelineproto'] as $candidate) {
                    if (isset($files[$candidate]) && is_file($files[$candidate]) && (int) @filesize($files[$candidate]) > 0) {
                        $name = $candidate;
                        break;
                    }
                }
                if ($name === '') {
                    foreach ($files as $candidate => $p) {
                        $name = $candidate;
                        break;
                    }
                }
                if ($name === '') {
                    $name = 'worker';
                }
            }
        }
        $lines = (int) ($_GET['lines'] ?? 200);
        $lines = max(20, min(2000, $lines));
        $q = trim((string) ($_GET['q'] ?? ''));
        $path = $files[$name] ?? '';
        $content = $path !== '' ? $this->tailFile($path, $q !== '' ? max($lines, 2000) : $lines) : '';
        if ($q !== '' && $content !== '') {
            $filtered = [];
            foreach (preg_split("/\\r?\\n/", $content) as $line) {
                if ($line !== '' && stripos($line, $q) !== false) {
                    $filtered[] = $line;
                }
            }
            $filtered = array_slice($filtered, -$lines);
            $content = implode("\n", $filtered);
        }
        $meta = [];
        foreach ($files as $key => $p) {
            $exists = is_file($p);
            $meta[] = [
                'name' => $key,
                'path' => basename($p),
                'full_path' => $p,
                'exists' => $exists,
                'readable' => $exists && is_readable($p),
                'size' => $exists ? (int) @filesize($p) : 0,
                'mtime' => $exists ? (int) @filemtime($p) : null,
            ];
        }
        $selected = null;
        foreach ($meta as $m) {
            if ($m['name'] === $name) { $selected = $m; break; }
        }
        Util::json([
            'file' => $name,
            'lines' => $lines,
            'query' => $q,
            'content' => $content,
            'files' => $meta,
            'selected' => $selected,
            'log_dir' => rtrim($this->config->logDir, '/'),
        ]);
    }

    private function renderLogs(): void
    {
        $base = htmlspecialchars($this->config->basePath === '/' ? '' : $this->config->basePath, ENT_QUOTES);
        $csrf = htmlspecialchars((string) ($_SESSION['csrf'] ?? ''), ENT_QUOTES);
        $siteNav = $this->renderSiteNav('/logs');
        header('Content-Type: text/html; charset=utf-8');
        echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>TG Uploader · Logs</title>
<script src="{$base}/assets/theme.js"></script>
<link rel="stylesheet" href="{$base}/assets/app.css">
<link rel="stylesheet" href="{$base}/assets/logs.css">
<link rel="icon" href="{$base}/assets/favicon.svg" type="image/svg+xml">
</head>
<body data-base="{$base}" data-csrf="{$csrf}">
{$siteNav}
<main class="login-card setup-card setup-wide-xl">
  <div class="setup-head">
    <div>
      <h1>Logs</h1>
      <p class="muted">View recent daemon/worker/web log output. Owner only.</p>
    </div>
  </div>
  <section class="panel">
    <div class="logs-toolbar">
      <label>File
        <select id="logFile"></select>
      </label>
      <label>Lines
        <select id="logLines">
          <option value="100">100</option>
          <option value="200" selected>200</option>
          <option value="500">500</option>
          <option value="1000">1000</option>
          <option value="2000">2000</option>
        </select>
      </label>
      <label class="logs-filter">Filter
        <input id="logQuery" type="text" placeholder="optional text filter">
      </label>
      <label><span>&nbsp;</span><button type="button" id="logRefresh" class="ghost">Refresh</button></label>
      <label><span>&nbsp;</span><button type="button" id="logAuto" class="ghost">Auto: off</button></label>
      <label><span>&nbsp;</span><button type="button" id="logBottom" class="ghost">Scroll bottom</button></label>
      <label><span>&nbsp;</span><button type="button" id="logClear" class="ghost danger">Clear log</button></label>
    </div>
    <div id="logMeta" class="logs-meta"></div>
    <pre id="logOutput" class="logs-output">Loading…</pre>
  </section>
</main>
<script src="{$base}/assets/logs.js" defer></script>
</body>
</html>
HTML;
        exit;
    }
    private function renderUsers(?string $error = null, ?string $notice = null): void
    {
        $base = htmlspecialchars($this->config->basePath === '/' ? '' : $this->config->basePath, ENT_QUOTES);
        $csrf = htmlspecialchars((string) ($_SESSION['csrf'] ?? ''), ENT_QUOTES);
        $url = htmlspecialchars($this->url('/users'), ENT_QUOTES);
        $siteNav = $this->renderSiteNav('/users');
        $rows = '';
        foreach ($this->users->list() as $u) {
            $id = (int) $u['id'];
            $name = Util::e(trim((string) $u['first_name'] . ' ' . (string) $u['last_name']) ?: ('#' . $u['telegram_id']));
            $uname = Util::e((string) ($u['username'] ?? ''));
            $phone = Util::e((string) $u['phone']);
            $status = Util::e((string) $u['status']);
            $statusPill = match ((string) $u['status']) {
                Users::STATUS_ACTIVE => '<span class="pill pill-ok">active</span>',
                Users::STATUS_PENDING => '<span class="pill pill-muted">pending</span>',
                default => '<span class="pill pill-bad">suspended</span>',
            };
            $actions = '';
            if ((string) $u['status'] !== Users::STATUS_ACTIVE) {
                $actions .= '<button type="submit" name="action" value="approve" class="btn-sm">Approve</button>';
            }
            if ((string) $u['status'] !== Users::STATUS_SUSPENDED) {
                $actions .= '<button type="submit" name="action" value="suspend" class="ghost btn-sm">Suspend</button>';
            }
            $actions .= '<button type="submit" name="action" value="delete" class="ghost btn-sm">Delete</button>';
            $rows .= "<tr><td>{$name}<div class=\"muted\">{$uname} {$phone}</div></td><td>{$statusPill}</td><td><form method=\"post\" action=\"{$url}\" class=\"actions-form\"><input type=\"hidden\" name=\"_csrf\" value=\"{$csrf}\"><input type=\"hidden\" name=\"user_id\" value=\"{$id}\">{$actions}</form></td></tr>";
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="3" class="muted">No Telegram users yet.</td></tr>';
        }
        $errorHtml = $error ? '<p class="error">' . Util::e($error) . '</p>' : '';
        $noticeHtml = $notice ? '<p class="notice">' . Util::e($notice) . '</p>' : '';
        $signup = $this->config->allowTelegramSignup ? 'enabled' : 'disabled';
        header('Content-Type: text/html; charset=utf-8');
        echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>TG Uploader · Users</title>
<script src="{$base}/assets/theme.js"></script>
<link rel="stylesheet" href="{$base}/assets/app.css">
<link rel="icon" href="{$base}/assets/favicon.svg" type="image/svg+xml">
</head>
<body>
{$siteNav}
<main class="login-card setup-card setup-wide-xl">
  <div class="setup-head">
    <div>
      <h1>User management</h1>
      <p class="muted">Telegram sign-in is {$signup}. New users are suspended until approved.</p>
    </div>
  </div>
  {$noticeHtml}{$errorHtml}
  <section class="panel">
    <h2>Export / import users</h2>
    <p class="muted">The export (.json) contains every account with its status (approved/pending/suspended)
    and channel list — no Telegram sessions. After moving to a new server, import it there first:
    users then sign in with Telegram (phone/code) and are already approved, no re-approval needed.
    Keep the file private; it contains phone numbers.</p>
    <form method="post" action="{$url}" class="actions-form">
      <input type="hidden" name="_csrf" value="{$csrf}">
      <button type="submit" name="action" value="export">Export users (.json)</button>
    </form>
    <form method="post" action="{$url}" enctype="multipart/form-data">
      <input type="hidden" name="_csrf" value="{$csrf}">
      <input type="hidden" name="action" value="import">
      <label>Users export file (.json)
        <input type="file" name="import_file" accept=".json,application/json" required>
      </label>
      <label>Existing accounts
        <select name="import_mode">
          <option value="upsert">Update from file</option>
          <option value="skip">Keep existing (skip)</option>
        </select>
      </label>
      <button type="submit">Import users</button>
    </form>
  </section>
  <div class="table-wrap">
    <table class="users-table">
      <thead><tr><th>User</th><th>Status</th><th>Actions</th></tr></thead>
      <tbody>{$rows}</tbody>
    </table>
  </div>
</main>
</body>
</html>
HTML;
        exit;
    }

    private function renderLogin(?string $error = null, int $status = 200): void
    {
        http_response_code($status);
        $base = htmlspecialchars($this->config->basePath === '/' ? '' : $this->config->basePath, ENT_QUOTES);
        $csrf = htmlspecialchars((string) ($_SESSION['csrf'] ?? ''), ENT_QUOTES);
        $loginUrl = htmlspecialchars($this->url('/login'), ENT_QUOTES);
        $setupUrl = htmlspecialchars($this->url('/setup'), ENT_QUOTES);
        $errorHtml = $error !== null ? '<p class="error">' . Util::e($error) . '</p>' : '';
        $setupHtml = '';
        if (!$this->webPasswordConfigured()) {
            $setupHtml = '<p class="muted"><a href="' . $setupUrl . '">First install? Open setup</a> to set a password and Telegram credentials.</p>';
        } elseif (!$this->telegramConfigured()) {
            $setupHtml = '<p class="muted">Telegram is not configured yet. Sign in, then complete <a href="' . $setupUrl . '">setup</a>.</p>';
        }
        $tgLoginUrl = htmlspecialchars($this->url('/telegram'), ENT_QUOTES);
        $tgLink = ($this->config->allowTelegramSignup && $this->telegramConfigured())
            ? '<p class="muted mt-14">Or <a href="' . $tgLoginUrl . '">sign in with Telegram</a> to upload to your own channels (requires admin approval).</p>'
            : '';
        // Google sign-in is optional: the button only appears when both
        // GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET are configured.
        $googleLoginUrl = htmlspecialchars($this->url('/google'), ENT_QUOTES);
        $googleIcon = '<svg class="signin-icon" viewBox="0 0 48 48" aria-hidden="true" focusable="false">'
            . '<path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/>'
            . '<path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/>'
            . '<path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/>'
            . '<path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/>'
            . '</svg> ';
        $googleLink = $this->config->googleConfigured()
            ? '<p class="muted mt-14"><a class="button ghost signin-btn" href="' . $googleLoginUrl . '">' . $googleIcon . 'Sign in with Google</a></p>'
            : '';
        // MetaMask sign-in needs no server configuration; the button works
        // when the browser has the MetaMask extension.
        $metamaskNonceUrl = htmlspecialchars($this->url('/metamask/nonce'), ENT_QUOTES);
        $metamaskCallbackUrl = htmlspecialchars($this->url('/metamask/callback'), ENT_QUOTES);
        $metamaskIcon = '<svg class="signin-icon" viewBox="0 0 318.6 318.6" aria-hidden="true" focusable="false">'
            . '<path fill="#e2761b" stroke="#e2761b" stroke-linecap="round" stroke-linejoin="round" d="m274.1 35.5-99.5 73.9L193 65.8z"/>'
            . '<path fill="#e4761b" stroke="#e4761b" stroke-linecap="round" stroke-linejoin="round" d="m44.4 35.5 98.7 74.6-17.5-44.3zm193.9 171.3-26.5 40.6 56.7 15.6 16.3-55.3zm-204.4.9L50.1 263l56.7-15.6-26.5-40.6z"/>'
            . '<path fill="#e4761b" stroke="#e4761b" stroke-linecap="round" stroke-linejoin="round" d="m103.6 138.2-15.8 23.9 56.3 2.5-2-60.5zm111.3 0-39-34.8-1.3 61.2 56.2-2.5zM106.8 247.4l33.8-16.5-29.2-22.8zm71.1-16.5 33.9 16.5-4.7-39.3z"/>'
            . '<path fill="#d7c1b3" stroke="#d7c1b3" stroke-linecap="round" stroke-linejoin="round" d="m211.8 247.4-33.9-16.5 2.7 22.1-.3 9.3zm-105 0 31.5 14.9-.2-9.3 2.5-22.1z"/>'
            . '<path fill="#233447" stroke="#233447" stroke-linecap="round" stroke-linejoin="round" d="m138.8 193.5-28.2-8.3 19.9-9.1zm40.9 0 8.3-17.4 20 9.1z"/>'
            . '<path fill="#cd6116" stroke="#cd6116" stroke-linecap="round" stroke-linejoin="round" d="m106.8 247.4 4.8-40.6-31.3.9zM207 206.8l4.8 40.6 26.5-39.7zm23.8-44.7-56.2 2.5 5.2 28.9 8.3-17.4 20 9.1zm-120.2 23.1 20-9.1 8.2 17.4 5.3-28.9-56.3-2.5z"/>'
            . '<path fill="#e4751f" stroke="#e4751f" stroke-linecap="round" stroke-linejoin="round" d="m87.8 162.1 23.6 46-.8-22.9zm120.3 23.1-1 22.9 23.7-46zm-64-20.6-5.3 28.9 6.6 34.1 1.5-44.9zm30.5 0-2.7 18 1.2 45 6.7-34.1z"/>'
            . '<path fill="#f6851b" stroke="#f6851b" stroke-linecap="round" stroke-linejoin="round" d="m179.8 193.5-6.7 34.1 4.8 3.3 29.2-22.8 1-22.9zm-69.2-8.3.8 22.9 29.2 22.8 4.8-3.3-6.6-34.1z"/>'
            . '<path fill="#c0ad9e" stroke="#c0ad9e" stroke-linecap="round" stroke-linejoin="round" d="m180.3 262.3.3-9.3-2.5-2.2h-37.7l-2.3 2.2.2 9.3-31.5-14.9 11 9 22.3 15.5h38.3l22.4-15.5 11-9z"/>'
            . '<path fill="#161616" stroke="#161616" stroke-linecap="round" stroke-linejoin="round" d="m177.9 230.9-4.8-3.3h-27.7l-4.8 3.3-2.5 22.1 2.3-2.2h37.7l2.5 2.2z"/>'
            . '<path fill="#763d16" stroke="#763d16" stroke-linecap="round" stroke-linejoin="round" d="m278.3 114.2 8.5-40.8-12.7-37.9-96.2 71.4 37 31.3 52.3 15.3 11.6-13.5-5-3.6 8-7.3-6.2-4.8 8-6.1zM31.8 73.4l8.5 40.8-5.4 4 8 6.1-6.1 4.8 8 7.3-5 3.6 11.5 13.5 52.3-15.3 37-31.3-96.2-71.4z"/>'
            . '<path fill="#f6851b" stroke="#f6851b" stroke-linecap="round" stroke-linejoin="round" d="m267.2 153.5-52.3-15.3 15.9 23.9-23.7 46 31.2-.4h46.5zm-163.6-15.3-52.3 15.3-17.4 54.2h46.4l31.1.4-23.6-46zm71 26.4 3.3-57.7 15.2-41.1h-67.5l15 41.1 3.5 57.7 1.2 18.2.1 44.8h27.7l.2-44.8z"/>'
            . '</svg> ';
        $metamaskLink = '<p class="muted mt-14"><button type="button" class="ghost signin-btn" data-metamask-button data-mode="login" data-nonce-url="' . $metamaskNonceUrl . '" data-callback-url="' . $metamaskCallbackUrl . '" data-csrf="' . $csrf . '">' . $metamaskIcon . 'Sign in with MetaMask</button> <span class="muted" data-metamask-error></span></p>';
        header('Content-Type: text/html; charset=utf-8');
        echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>TG Uploader · Login</title>
<script src="{$base}/assets/theme.js"></script>
<script src="{$base}/assets/metamask.js" defer></script>
<link rel="stylesheet" href="{$base}/assets/app.css">
<link rel="icon" href="{$base}/assets/favicon.svg" type="image/svg+xml">
</head>
<body class="login-page">
<main class="login-card">
  <h1>TG Uploader</h1>
  <p class="muted">Sign in to manage large Telegram uploads.</p>
  {$errorHtml}
  {$setupHtml}
  <form method="post" action="{$loginUrl}" autocomplete="current-password">
    <input type="hidden" name="_csrf" value="{$csrf}">
    <label>Password
      <input type="password" name="password" required autofocus>
    </label>
    <button type="submit">Sign in</button>
  </form>
  {$tgLink}
  {$googleLink}
  {$metamaskLink}
</main>
</body>
</html>
HTML;
        exit;
    }

    private function renderDashboard(): void
    {
        $base = htmlspecialchars($this->config->basePath === '/' ? '' : $this->config->basePath, ENT_QUOTES);
        $csrf = htmlspecialchars((string) ($_SESSION['csrf'] ?? ''), ENT_QUOTES);
        $isOwner = $this->isOwner();
        $siteNav = $this->renderSiteNav('/', true);
        $defaultTarget = htmlspecialchars($isOwner ? $this->config->defaultTarget : '', ENT_QUOTES);
        $maxBytes = $this->config->maxFileBytes;
        $chunkSize = $this->config->chunkSize;
        $splitLarge = $this->config->splitLarge ? 'true' : 'false';
        $splitHint = $this->config->splitLarge
            ? ' Videos larger than ' . Util::formatBytes($maxBytes) . ' are split into sequential parts.'
            : '';
        $targetHint = $isOwner
            ? 'This list shows the channels where the bot is an admin. Select one or more. Leave all unselected to use the configured default target.'
            : 'This list shows your approved channels where the bot is an admin. Select one or more.';
        $manualTarget = $isOwner
            ? '<label>Additional target(s)
      <input type="text" id="targetInput" placeholder="@channel, -100… (comma separated)" value="' . $defaultTarget . '">
    </label>'
            : '<input type="hidden" id="targetInput" value="">';
        header('Content-Type: text/html; charset=utf-8');
        echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>TG Uploader</title>
<script src="{$base}/assets/theme.js"></script>
<link rel="stylesheet" href="{$base}/assets/app.css">
<link rel="icon" href="{$base}/assets/favicon.svg" type="image/svg+xml">
</head>
<body
 data-base="{$base}"
 data-csrf="{$csrf}"
 data-default-target="{$defaultTarget}"
 data-max-file-bytes="{$maxBytes}"
 data-chunk-size="{$chunkSize}"
 data-split-large="{$splitLarge}">
{$siteNav}

<main>
  <section class="cards" id="stats">
    <div class="card"><span class="card-label">Queued</span><strong id="statQueued">–</strong></div>
    <div class="card"><span class="card-label">Downloading</span><strong id="statDownloading">–</strong></div>
    <div class="card"><span class="card-label">Uploading</span><strong id="statUploading">–</strong></div>
    <div class="card"><span class="card-label">Done</span><strong id="statDone">–</strong></div>
    <div class="card"><span class="card-label">Failed</span><strong id="statFailed">–</strong></div>
  </section>

  <div class="grid">
    <section class="panel destinations">
      <h2>Destinations</h2>
      <p class="muted">{$targetHint}</p>
      <label>Channels
        <select id="targetSelect" multiple size="6" hidden></select>
      </label>
      <p id="targetEmpty" class="muted" hidden>No channel found yet. Add the bot as an admin in Telegram.</p>
      {$manualTarget}
    </section>

    <section class="panel">
      <h2>Upload a file</h2>
      <p class="muted">Chunked upload, {$chunkSize} bytes per request. The file is assembled outside the web root.{$splitHint}</p>
      <form id="fileForm">
        <label class="dropzone" id="dropzone">
          <input type="file" id="fileInput" multiple>
          <span id="fileLabel">Choose videos, audio or documents, or drop them here</span>
        </label>
        <div class="row">
          <label>Kind
            <select id="kindInput">
              <option value="auto">Auto (video/audio when compatible)</option>
              <option value="video">Video</option>
              <option value="audio">Audio</option>
              <option value="document">Document</option>
              <option value="gif">GIF</option>
            </select>
          </label>
        </div>
        <label>Caption
          <textarea id="captionInput" maxlength="1024" rows="2" placeholder="Optional caption"></textarea>
        </label>
        <button type="submit" id="fileSubmit">Upload files</button>
      </form>
      <div id="uploadProgress" class="progress-wrap" hidden>
        <div class="progress"><div id="uploadBar"></div></div>
        <p id="uploadText" class="muted"></p>
      </div>
    </section>

    <section class="panel">
      <h2>Queue a URL</h2>
      <p class="muted">Direct media URL or any page supported by yt-dlp (YouTube, Vimeo, TikTok, X, and many other sites).</p>
      <form id="urlForm">
        <label>URL
          <input type="url" id="urlInput" placeholder="https://…" required>
        </label>
        <label>Caption
          <textarea id="urlCaption" maxlength="1024" rows="2" placeholder="Optional caption"></textarea>
        </label>
        <div class="row">
          <label>Type
            <select id="urlType">
              <option value="auto">Auto (direct file or yt-dlp)</option>
              <option value="url">Direct file URL</option>
              <option value="ytdlp">yt-dlp (YouTube, Vimeo, …)</option>
            </select>
          </label>
          <label>Kind
            <select id="urlKind">
              <option value="auto">Auto</option>
              <option value="video">Video</option>
              <option value="audio">Audio</option>
              <option value="document">Document</option>
            </select>
          </label>
        </div>
        <button type="submit">Queue URL</button>
      </form>
    </section>
  </div>

  <section class="panel">
    <div class="panel-head jobs-panel-head">
      <h2>Jobs</h2>
      <div class="jobs-toolbar">
        <button type="button" class="ghost" id="refreshBtn">Refresh</button>
        <select id="jobsStatusFilter" class="ghost">
          <option value="">All statuses</option>
          <option value="queued">Queued</option>
          <option value="starting">Starting</option>
          <option value="downloading">Downloading</option>
          <option value="probing">Probing</option>
          <option value="uploading">Uploading</option>
          <option value="done">Done</option>
          <option value="failed">Failed</option>
          <option value="canceled">Canceled</option>
        </select>
        <button type="button" class="ghost danger" id="jobsClearBtn" title="Delete finished jobs from the list">Clear list</button>
      </div>
    </div>
    <div class="table-wrap">
      <table class="jobs-table">
        <thead>
          <tr><th>#</th><th>Status</th><th>File</th><th>Target</th><th>Progress</th><th>Result</th><th></th></tr>
        </thead>
        <tbody id="jobsBody">
          <tr class="jobs-empty"><td colspan="7" class="muted">Loading…</td></tr>
        </tbody>
      </table>
    </div>
    <div class="jobs-pager">
      <span id="jobsPageInfo" class="muted"></span>
      <div class="jobs-pager-actions">
        <button id="jobsPrevBtn" class="ghost" type="button">← Newer</button>
        <button id="jobsNextBtn" class="ghost" type="button">Older →</button>
      </div>
    </div>
  </section>
</main>

<div id="toast" class="toast" hidden></div>
<script src="{$base}/assets/app.js"></script>
</body>
</html>
HTML;
        exit;
    }

    private function notFound(): void
    {
        if (str_starts_with($this->route, '/api/') || str_starts_with($this->route, '/api')) {
            Util::json(['error' => 'not_found'], 404);
        }
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Not found\n";
        exit;
    }

    private function error(string $message, int $status): never
    {
        Util::json(['error' => $message], $status);
    }

    private function handleException(\Throwable $e): void
    {
        $line = '[' . date('c') . '] ' . $e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . "\n";
        @file_put_contents($this->config->logDir . '/web.log', $line, FILE_APPEND | LOCK_EX);
        @chmod($this->config->logDir . '/web.log', 0600);
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['error' => $this->config->debug ? $e->getMessage() : 'internal_error']);
        exit;
    }
}
