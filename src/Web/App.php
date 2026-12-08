<?php declare(strict_types=1);

namespace TgApp\Web;

use PDO;
use TgApp\Config;
use TgApp\Database;
use TgApp\MediaProbe;
use TgApp\Queue;
use TgApp\Util;

final class App
{
    private PDO $pdo;
    private Queue $queue;
    private MediaProbe $probe;
    private string $route = '/';

    public function __construct(private readonly Config $config, Database $db)
    {
        $this->pdo = $db->pdo();
        $this->queue = new Queue($db);
        $this->probe = new MediaProbe($config);
    }

    public function run(): void
    {
        $this->securityHeaders();

        $rawPath = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

        // The site's nginx config does not rewrite /tg/<route> to this front controller.
        // Use a self-contained route parameter so every URL works without server changes:
        //   /tg/index.php?r=%2Flogin  and  /tg/index.php?r=%2Fapi%2Fjobs
        $routeParam = $_GET['r'] ?? null;
        if (is_string($routeParam) && $routeParam !== '') {
            $parts = parse_url($routeParam);
            $rawPath = is_array($parts) && isset($parts['path']) ? (string) $parts['path'] : $routeParam;
            if (is_array($parts) && isset($parts['query'])) {
                parse_str((string) $parts['query'], $extraQuery);
                $_GET = array_merge($_GET, $extraQuery);
            }
        }

        // Also support /tg/index.php/login style PATH_INFO when nginx forwards it.
        if (str_starts_with($rawPath, '/index.php')) {
            $rawPath = substr($rawPath, strlen('/index.php')) ?: '/';
        }

        $base = $this->config->basePath;
        if ($base !== '/' && ($rawPath === $base || $rawPath === $base . '/index.php')) {
            header('Location: ' . $this->url('/'), true, 303);
            exit;
        }
        $path = $rawPath;
        if ($base !== '/' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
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

            if ($path === '/') {
                if ($this->isAuthed()) {
                    $this->renderDashboard();
                } else {
                    $this->renderLogin();
                }
                return;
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
            Util::json([
                'authenticated' => true,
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
            $job = $this->queue->publicJob($this->queue->get((int) $m[1]));
            $job === null ? $this->error('Job not found', 404) : Util::json(['job' => $job]);
        }
        if (preg_match('#^/jobs/(\d+)/cancel$#', $path, $m) && $method === 'POST') {
            $ok = $this->queue->cancel((int) $m[1]);
            Util::json(['ok' => $ok], $ok ? 200 : 409);
        }
        if (preg_match('#^/jobs/(\d+)/retry$#', $path, $m) && $method === 'POST') {
            $ok = $this->queue->retry((int) $m[1]);
            Util::json(['ok' => $ok], $ok ? 200 : 409);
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
            $ok = $this->queue->cancel((int) $m[1]);
            Util::json(['ok' => $ok], $ok ? 200 : 409);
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
        if (!in_array($type, ['auto', 'url', 'youtube'], true)) {
            $this->error('type must be auto, url or youtube', 422);
        }
        if ($type === 'auto') {
            $type = Util::isYoutubeUrl($url) ? 'youtube' : 'url';
        }
        if ($type === 'youtube' && (!Util::isYoutubeUrl($url) || !$this->config->allowYoutube)) {
            $this->error('YouTube mode requires a YouTube URL and ALLOW_YOUTUBE=true', 422);
        }

        $target = $this->normalizeTargets($body['target'] ?? '');
        if ($target === '') {
            $target = $this->normalizeTargets($this->config->defaultTarget);
        }
        if ($target === '') {
            $this->error('No target configured', 422);
        }
        if ($this->queue->activeCount() >= $this->config->maxQueue) {
            $this->error('Queue is full', 429);
        }

        $caption = mb_substr(trim((string) ($body['caption'] ?? '')), 0, 1024);
        $kind = strtolower((string) ($body['kind'] ?? 'auto'));
        if (!in_array($kind, ['auto', 'video', 'document', 'gif'], true)) {
            $this->error('kind must be auto, video, document or gif', 422);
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
            'target_peer' => $target,
            'caption' => $caption,
            'kind' => $kind,
            'parse_mode' => $parseMode,
            'requested_by' => $api ? 'api' : $this->requestedBy(),
            'idempotency_key' => $idempotencyKey,
        ]);
        $job = $this->queue->publicJob($this->queue->get($id));
        Util::json(['id' => $id, 'job' => $job], 202);
    }

    private function listJobs(): void
    {
        $limit = (int) ($_GET['limit'] ?? 50);
        $offset = (int) ($_GET['offset'] ?? 0);
        $status = isset($_GET['status']) ? trim((string) $_GET['status']) : null;
        if ($status === '') {
            $status = null;
        }
        $jobs = array_map(fn (array $job) => $this->queue->publicJob($job), $this->queue->list($limit, $status, $offset));
        Util::json(['jobs' => $jobs, 'stats' => $this->queue->stats()]);
    }

    private function listTargets(): void
    {
        Util::json([
            'targets' => $this->queue->listTargets(),
            'default_target' => $this->normalizeTargets($this->config->defaultTarget),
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
        Util::json([
            'stats' => $this->queue->stats(),
            'daemon' => [
                'heartbeat' => $heartbeat !== null ? (int) $heartbeat : null,
                'age' => $age,
                'alive' => $age !== null && $age < 15,
            ],
            'config' => [
                'max_file_bytes' => $this->config->maxFileBytes,
                'chunk_size' => $this->config->chunkSize,
                'default_target' => $this->config->defaultTarget,
                'allow_youtube' => $this->config->allowYoutube,
                'auto_remux' => $this->config->autoRemux,
                'auto_transcode' => $this->config->autoTranscode,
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
        if ($size > $this->config->maxFileBytes) {
            $this->error('File exceeds the configured maximum of ' . Util::formatBytes($this->config->maxFileBytes), 413);
        }
        $target = $this->normalizeTargets($body['target'] ?? '');
        if ($target === '') {
            $target = $this->normalizeTargets($this->config->defaultTarget);
        }
        if ($target === '') {
            $this->error('No target configured', 422);
        }
        $caption = mb_substr(trim((string) ($body['caption'] ?? '')), 0, 1024);
        $kind = strtolower((string) ($body['kind'] ?? 'auto'));
        if (!in_array($kind, ['auto', 'video', 'document', 'gif'], true)) {
            $this->error('kind must be auto, video, document or gif', 422);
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
        if ($upload === null) {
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
        if ($upload === null) {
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
        if ($upload === null) {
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
                'allow_youtube' => $this->config->allowYoutube,
            ];
        }
        Util::json($data);
    }

    private function login(): void
    {
        $this->requireCsrf();
        if ($this->config->webPassword === '' && $this->config->webPasswordHash === '') {
            $this->renderLogin('Set WEB_PASSWORD (or WEB_PASSWORD_HASH) in the environment or .env.', 503);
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
            $_SESSION['auth_time'] = time();
            $_SESSION['ua_hash'] = $this->uaHash();
            $_SESSION['csrf'] = Util::randomToken(24);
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
        return hash_equals((string) ($_SESSION['ua_hash'] ?? ''), $this->uaHash());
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
            return ($base !== '' ? $base : '') . '/';
        }
        return ($base !== '' ? $base : '') . '/index.php?r=' . rawurlencode($route);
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

    private function renderLogin(?string $error = null, int $status = 200): void
    {
        http_response_code($status);
        $base = htmlspecialchars($this->config->basePath === '/' ? '' : $this->config->basePath, ENT_QUOTES);
        $csrf = htmlspecialchars((string) ($_SESSION['csrf'] ?? ''), ENT_QUOTES);
        $loginUrl = htmlspecialchars($this->url('/login'), ENT_QUOTES);
        $errorHtml = $error !== null ? '<p class="error">' . Util::e($error) . '</p>' : '';
        header('Content-Type: text/html; charset=utf-8');
        echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>TG Uploader · Login</title>
<link rel="stylesheet" href="{$base}/assets/app.css">
<link rel="icon" href="{$base}/assets/favicon.svg" type="image/svg+xml">
</head>
<body class="login-page">
<main class="login-card">
  <h1>TG Uploader</h1>
  <p class="muted">Sign in to manage large Telegram uploads.</p>
  {$errorHtml}
  <form method="post" action="{$loginUrl}" autocomplete="current-password">
    <input type="hidden" name="_csrf" value="{$csrf}">
    <label>Password
      <input type="password" name="password" required autofocus>
    </label>
    <button type="submit">Sign in</button>
  </form>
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
        $logoutUrl = htmlspecialchars($this->url('/logout'), ENT_QUOTES);
        $defaultTarget = htmlspecialchars($this->config->defaultTarget, ENT_QUOTES);
        $maxBytes = $this->config->maxFileBytes;
        $chunkSize = $this->config->chunkSize;
        header('Content-Type: text/html; charset=utf-8');
        echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>TG Uploader</title>
<link rel="stylesheet" href="{$base}/assets/app.css">
<link rel="icon" href="{$base}/assets/favicon.svg" type="image/svg+xml">
</head>
<body
 data-base="{$base}"
 data-csrf="{$csrf}"
 data-default-target="{$defaultTarget}"
 data-max-file-bytes="{$maxBytes}"
 data-chunk-size="{$chunkSize}">
<header class="topbar">
  <div>
    <h1>TG Uploader</h1>
    <p class="muted">MadelineProto · MTProto · up to 2 GB per file</p>
  </div>
  <div class="topbar-right">
    <span id="daemonStatus" class="pill pill-muted">checking daemon…</span>
    <form method="post" action="{$logoutUrl}">
      <input type="hidden" name="_csrf" value="{$csrf}">
      <button type="submit" class="ghost">Log out</button>
    </form>
  </div>
</header>

<main>
  <section class="cards" id="stats">
    <div class="card"><span class="card-label">Queued</span><strong id="statQueued">–</strong></div>
    <div class="card"><span class="card-label">Downloading</span><strong id="statDownloading">–</strong></div>
    <div class="card"><span class="card-label">Uploading</span><strong id="statUploading">–</strong></div>
    <div class="card"><span class="card-label">Done</span><strong id="statDone">–</strong></div>
    <div class="card"><span class="card-label">Failed</span><strong id="statFailed">–</strong></div>
  </section>

  <section class="panel destinations">
    <h2>Destinations</h2>
    <p class="muted">Select one or more channels. Leave all unchecked to use the configured default target.</p>
    <div id="targetPicker" class="target-options" hidden></div>
    <label>Additional target(s)
      <input type="text" id="targetInput" placeholder="@channel, -100… (comma separated)" value="{$defaultTarget}">
    </label>
  </section>

  <div class="grid">
    <section class="panel">
      <h2>Upload a file</h2>
      <p class="muted">Chunked upload, {$chunkSize} bytes per request. The file is assembled outside the web root.</p>
      <form id="fileForm">
        <label class="dropzone" id="dropzone">
          <input type="file" id="fileInput" multiple>
          <span id="fileLabel">Choose videos or documents, or drop them here</span>
        </label>
        <div class="row">
          <label>Kind
            <select id="kindInput">
              <option value="auto">Auto (video when compatible)</option>
              <option value="video">Video</option>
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
      <p class="muted">Direct HTTP video or YouTube link. YouTube uses yt-dlp on the server.</p>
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
              <option value="auto">Auto</option>
              <option value="url">Direct URL</option>
              <option value="youtube">YouTube (yt-dlp)</option>
            </select>
          </label>
          <label>Kind
            <select id="urlKind">
              <option value="auto">Auto</option>
              <option value="video">Video</option>
              <option value="document">Document</option>
            </select>
          </label>
        </div>
        <button type="submit">Queue URL</button>
      </form>
    </section>
  </div>

  <section class="panel">
    <div class="panel-head">
      <h2>Jobs</h2>
      <button type="button" class="ghost" id="refreshBtn">Refresh</button>
    </div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr><th>#</th><th>Status</th><th>File</th><th>Target</th><th>Progress</th><th>Result</th><th></th></tr>
        </thead>
        <tbody id="jobsBody">
          <tr><td colspan="7" class="muted">Loading…</td></tr>
        </tbody>
      </table>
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
