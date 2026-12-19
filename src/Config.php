<?php declare(strict_types=1);

namespace TgApp;

use Dotenv\Dotenv;

/**
 * Runtime configuration, loaded from ~/.tgapp/.env (or TGAPP_RUNTIME).
 *
 * The .env file lives outside the document root and is chmod 0600.
 * Non-empty process environment variables (Docker/Compose/CasaOS/shell)
 * take precedence over .env values; empty ones do not shadow them.
 */
final class Config
{
    private static ?self $instance = null;

    /**
     * @param list<int> $adminIds
     * @param list<string> $targetChannels
     * @param list<string> $watchDirs
     * @param list<string> $watchExtensions
     */
    private function __construct(
        public readonly string $runtimeDir,
        public readonly int $apiId,
        public readonly string $apiHash,
        public readonly string $botToken,
        public readonly string $sessionPath,
        public readonly string $dbPath,
        public readonly string $logDir,
        public readonly string $tmpDir,
        public readonly string $chunkDir,
        public readonly string $downloadDir,
        public readonly string $thumbDir,
        public readonly string $webSessionDir,
        public readonly string $userSessionDir,
        public readonly string $defaultTarget,
        public readonly array $targetChannels,
        public readonly array $adminIds,
        public readonly string $webPassword,
        public readonly string $webPasswordHash,
        public readonly string $apiToken,
        public readonly bool $allowTelegramSignup,
        public readonly int $maxFileBytes,
        public readonly int $chunkSize,
        public readonly int $uploadParallelChunks,
        public readonly int $downloadParallelChunks,
        public readonly int $maxConcurrentJobs,
        public readonly int $maxQueue,
        public readonly array $watchDirs,
        public readonly string $watchTarget,
        public readonly int $watchIntervalSeconds,
        public readonly int $watchStableSeconds,
        public readonly bool $watchRecursive,
        public readonly array $watchExtensions,
        public readonly bool $autoRemux,
        public readonly bool $autoTranscode,
        public readonly bool $splitLarge,
        public readonly bool $keepSources,
        public readonly bool $allowYtdlp,
        public readonly bool $allowPrivateUrls,
        public readonly string $ytdlpBin,
        public readonly string $ytdlpCookies,
        public readonly string $ffmpegBin,
        public readonly string $ffprobeBin,
        public readonly int $jobRetentionDays,
        public readonly int $uploadRetentionHours,
        public readonly string $appUrl,
        public readonly string $basePath,
        public readonly string $googleClientId,
        public readonly string $googleClientSecret,
        public readonly bool $debug,
    ) {
    }

    /**
     * Largest source file the app will ingest. With SPLIT_LARGE enabled an
     * oversized video is accepted here and cut into uploadable parts by the
     * worker; the per-file ceiling is still MAX_FILE_BYTES for each part.
     */
    public function maxSourceBytes(): int
    {
        return $this->splitLarge ? PHP_INT_MAX : $this->maxFileBytes;
    }

    /**
     * Largest file part set that one Telegram upload can send. Telegram allows
     * at most 4000 parts of 512 KiB for a non-Premium account (2000 MiB), and
     * MadelineProto always uploads in 512 KiB parts. Keep a small margin so a
     * keyframe cut cannot push a split part over the limit.
     */
    public function maxUploadBytes(): int
    {
        return min($this->maxFileBytes, 3950 * 512 * 1024);
    }

    public static function load(?string $runtimeDir = null): self
    {
        $runtimeDir ??= self::stringEnv('TGAPP_RUNTIME', self::homeDir() . '/.tgapp');
        $runtimeDir = self::normalizePath($runtimeDir);

        self::ensureDir($runtimeDir);

        $envFile = $runtimeDir . '/.env';
        if (is_file($envFile)) {
            // Precedence: a non-empty process environment variable (Docker /
            // Compose / CasaOS / shell export) wins over the .env file, while
            // an empty or unset one must not shadow values saved in .env by
            // the setup wizard. Snapshot non-empty values, load the file
            // mutably ( superglobals only, no putenv, so per-request web
            // reloads stay fresh), then restore the snapshot.
            $processEnv = self::processEnvSnapshot();
            Dotenv::createMutable($runtimeDir, '.env')->safeLoad();
            foreach ($processEnv as $key => $value) {
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }

        $sessionDir = self::stringEnv('SESSION_DIR', $runtimeDir . '/sessions');
        $logDir = self::stringEnv('LOG_DIR', $runtimeDir . '/logs');
        $tmpDir = self::stringEnv('TMP_DIR', $runtimeDir . '/tmp');
        $chunkDir = self::stringEnv('CHUNK_DIR', $runtimeDir . '/chunks');
        $downloadDir = self::stringEnv('DOWNLOAD_DIR', $runtimeDir . '/downloads');
        $thumbDir = self::stringEnv('THUMB_DIR', $runtimeDir . '/repost-thumbs');
        $webSessionDir = self::stringEnv('WEB_SESSION_DIR', $runtimeDir . '/web-sessions');
        $userSessionDir = self::stringEnv('USER_SESSION_DIR', $runtimeDir . '/user-sessions');

        foreach ([$sessionDir, $logDir, $tmpDir, $chunkDir, $downloadDir, $thumbDir, $webSessionDir, $userSessionDir] as $dir) {
            self::ensureDir($dir);
        }

        $appUrl = rtrim(self::stringEnv('APP_URL', 'http://localhost:8080'), '/');
        $basePath = (string) (parse_url($appUrl, PHP_URL_PATH) ?: '/');
        if ($basePath === '' || $basePath[0] !== '/') {
            $basePath = '/' . $basePath;
        }
        $basePath = rtrim($basePath, '/');
        if ($basePath === '') {
            $basePath = '/';
        }

        $maxFileBytes = self::intEnv('MAX_FILE_BYTES', 2 * 1024 * 1024 * 1024);
        $chunkSize = self::intEnv('WEB_CHUNK_SIZE', 1024 * 1024);
        $chunkSize = max(64 * 1024, min($chunkSize, 16 * 1024 * 1024));

        $adminIds = [];
        foreach (preg_split('/[\s,]+/', self::stringEnv('ADMIN_IDS', '')) ?: [] as $id) {
            if ($id !== '' && preg_match('/^-?\d+$/', $id)) {
                $adminIds[] = (int) $id;
            }
        }

        $roots = [];
        foreach (preg_split('/[\s,]+/', self::stringEnv('ALLOWED_LOCAL_ROOTS', self::homeDir())) ?: [] as $root) {
            if ($root !== '') {
                $roots[] = rtrim(self::normalizePath($root), '/');
            }
        }
        if ($roots === []) {
            $roots = [self::homeDir()];
        }

        $watchDirs = [];
        foreach (preg_split('/[\s,]+/', self::stringEnv('WATCH_DIRS', '')) ?: [] as $dir) {
            if ($dir !== '') {
                $watchDirs[] = rtrim(self::normalizePath($dir), '/');
            }
        }
        $watchDirs = array_values(array_unique($watchDirs));

        $targetChannels = [];
        foreach (preg_split('/[\s,;]+/', self::stringEnv('TARGET_CHANNELS', '')) ?: [] as $channel) {
            if ($channel !== '') {
                $targetChannels[] = $channel;
            }
        }
        $targetChannels = array_values(array_unique($targetChannels));

        // ALLOW_YTDLP is the current name; ALLOW_YOUTUBE is kept as a fallback
        // so existing .env files continue to work.
        $allowYtdlp = self::boolEnv('ALLOW_YTDLP', self::boolEnv('ALLOW_YOUTUBE', true));

        $defaultWatchExtensions = 'mp4,mkv,webm,mov,avi,m4v,ts,mpg,mpeg,gif,mp3,m4a,flac,ogg,opus,wav,jpg,jpeg,png,pdf,zip';
        $watchExtensions = [];
        foreach (preg_split('/[\s,]+/', strtolower(self::stringEnv('WATCH_EXTENSIONS', $defaultWatchExtensions))) ?: [] as $ext) {
            $ext = ltrim(trim($ext), '.');
            if ($ext !== '') {
                $watchExtensions[] = $ext;
            }
        }
        $watchExtensions = array_values(array_unique($watchExtensions));
        if ($watchExtensions === []) {
            $watchExtensions = ['*'];
        }

        return new self(
            runtimeDir: $runtimeDir,
            apiId: self::intEnv('API_ID', 0),
            apiHash: self::stringEnv('API_HASH', ''),
            botToken: self::stringEnv('BOT_TOKEN', ''),
            sessionPath: self::stringEnv('SESSION_PATH', $sessionDir . '/bot.madeline'),
            dbPath: self::stringEnv('DB_PATH', $runtimeDir . '/db/queue.sqlite'),
            logDir: $logDir,
            tmpDir: $tmpDir,
            chunkDir: $chunkDir,
            downloadDir: $downloadDir,
            thumbDir: $thumbDir,
            webSessionDir: $webSessionDir,
            userSessionDir: $userSessionDir,
            defaultTarget: self::stringEnv('DEFAULT_TARGET', ''),
            targetChannels: $targetChannels,
            adminIds: $adminIds,
            webPassword: self::stringEnv('WEB_PASSWORD', ''),
            webPasswordHash: self::stringEnv('WEB_PASSWORD_HASH', ''),
            apiToken: self::stringEnv('API_TOKEN', ''),
            allowTelegramSignup: self::boolEnv('ALLOW_TELEGRAM_SIGNUP', true),
            maxFileBytes: $maxFileBytes,
            chunkSize: $chunkSize,
            uploadParallelChunks: max(1, min(self::intEnv('UPLOAD_PARALLEL_CHUNKS', 8), 32)),
            downloadParallelChunks: max(1, min(self::intEnv('DOWNLOAD_PARALLEL_CHUNKS', 4), 16)),
            maxConcurrentJobs: max(1, min(self::intEnv('MAX_CONCURRENT_JOBS', 1), 4)),
            maxQueue: max(1, self::intEnv('MAX_QUEUE', 500)),
            watchDirs: $watchDirs,
            watchTarget: self::stringEnv('WATCH_TARGET', ''),
            watchIntervalSeconds: max(10, self::intEnv('WATCH_INTERVAL_SECONDS', 60)),
            watchStableSeconds: max(0, self::intEnv('WATCH_STABLE_SECONDS', 30)),
            watchRecursive: self::boolEnv('WATCH_RECURSIVE', false),
            watchExtensions: $watchExtensions,
            autoRemux: self::boolEnv('AUTO_REMUX', true),
            autoTranscode: self::boolEnv('AUTO_TRANSCODE', true),
            splitLarge: self::boolEnv('SPLIT_LARGE', true),
            keepSources: self::boolEnv('KEEP_SOURCES', false),
            allowYtdlp: $allowYtdlp,
            allowPrivateUrls: self::boolEnv('ALLOW_PRIVATE_URLS', false),
            ytdlpBin: self::stringEnv('YTDLP_BIN', '/usr/bin/yt-dlp'),
            ytdlpCookies: self::stringEnv('YTDLP_COOKIES', ''),
            ffmpegBin: self::stringEnv('FFMPEG_BIN', '/usr/bin/ffmpeg'),
            ffprobeBin: self::stringEnv('FFPROBE_BIN', '/usr/bin/ffprobe'),
            jobRetentionDays: max(1, self::intEnv('JOB_RETENTION_DAYS', 30)),
            uploadRetentionHours: max(1, self::intEnv('UPLOAD_RETENTION_HOURS', 24)),
            appUrl: $appUrl,
            basePath: $basePath,
            // Optional Google sign-in credentials (Docker/CasaOS env vars or
            // .env). Empty by default; Google login/linking stays hidden
            // until both are set.
            googleClientId: self::stringEnv('GOOGLE_CLIENT_ID', ''),
            googleClientSecret: self::stringEnv('GOOGLE_CLIENT_SECRET', ''),
            debug: self::boolEnv('DEBUG', false),
        );
    }

    public static function instance(): self
    {
        return self::$instance ??= self::load();
    }

    /** Reset cached config so the next instance() reloads from env/files. */
    public static function resetInstance(): void
    {
        self::$instance = null;
    }

    public function requireTelegram(): void
    {
        $missing = [];
        if ($this->apiId <= 0) {
            $missing[] = 'API_ID';
        }
        if ($this->apiHash === '') {
            $missing[] = 'API_HASH';
        }
        if ($this->botToken === '') {
            $missing[] = 'BOT_TOKEN';
        }
        if ($missing !== []) {
            throw new \RuntimeException(
                'Missing Telegram credentials (' . implode(', ', $missing)
                . '): set them in ' . $this->runtimeDir . '/.env or as environment variables'
            );
        }
    }

    /** Google sign-in is available only when both OAuth credentials are set. */
    public function googleConfigured(): bool
    {
        return $this->googleClientId !== '' && $this->googleClientSecret !== '';
    }

    public function appPath(): string
    {
        return dirname(__DIR__);
    }

    public function isAdmin(int|string $userId): bool
    {
        return in_array((int) $userId, $this->adminIds, true);
    }

    public function isAllowedLocalPath(string $path): bool
    {
        $real = realpath($path);
        if ($real === false) {
            return false;
        }
        foreach ($this->allowedLocalRoots() as $root) {
            $rootReal = realpath($root);
            if ($rootReal === false) {
                continue;
            }
            if ($real === $rootReal || str_starts_with($real, $rootReal . '/')) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    public function allowedLocalRoots(): array
    {
        // Re-parse from env on demand so the constructor signature stays readable.
        $roots = [];
        foreach (preg_split('/[\s,]+/', self::stringEnv('ALLOWED_LOCAL_ROOTS', self::homeDir())) ?: [] as $root) {
            if ($root !== '') {
                $roots[] = rtrim(self::normalizePath($root), '/');
            }
        }
        return $roots === [] ? [self::homeDir()] : $roots;
    }

    /**
     * Non-empty values already present in the process environment
     * ($_ENV/$_SERVER/getenv), keyed by variable name. Empty strings are
     * excluded on purpose: Compose files pass e.g. API_ID=${API_ID:-} by
     * default, and that empty value must not hide .env settings.
     *
     * @return array<string,string>
     */
    private static function processEnvSnapshot(): array
    {
        $keys = [];
        foreach (array_keys($_ENV) as $key) {
            $keys[(string) $key] = true;
        }
        foreach (array_keys($_SERVER) as $key) {
            $keys[(string) $key] = true;
        }
        $all = getenv();
        if (is_array($all)) {
            foreach (array_keys($all) as $key) {
                $keys[(string) $key] = true;
            }
        }

        $snapshot = [];
        foreach (array_keys($keys) as $key) {
            if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $key)) {
                continue;
            }
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
            if ($value === false || $value === null || !is_scalar($value)) {
                continue;
            }
            $value = (string) $value;
            if (trim($value) === '') {
                continue;
            }
            $snapshot[$key] = $value;
        }
        return $snapshot;
    }

    private static function stringEnv(string $key, string $default): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if ($value === false || $value === null) {
            return $default;
        }
        return trim((string) $value);
    }

    private static function intEnv(string $key, int $default): int
    {
        $value = self::stringEnv($key, (string) $default);
        if ($value === '' || !preg_match('/^-?\d+$/', $value)) {
            return $default;
        }
        return (int) $value;
    }

    private static function boolEnv(string $key, bool $default): bool
    {
        $value = strtolower(self::stringEnv($key, $default ? 'true' : 'false'));
        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Resolve the current user's home directory without assuming a username.
     * HOME is set for CLI processes; PHP-FPM may need the passwd database.
     */
    public static function homeDir(): string
    {
        $home = getenv('HOME');
        if (($home === false || $home === '') && isset($_SERVER['HOME'])) {
            $home = (string) $_SERVER['HOME'];
        }

        if (!is_string($home) || $home === '' || $home[0] !== '/') {
            $home = '';
            if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
                $pw = posix_getpwuid(posix_geteuid());
                if (is_array($pw) && isset($pw['dir']) && is_string($pw['dir'])) {
                    $home = $pw['dir'];
                }
            }
        }

        if (!is_string($home) || $home === '') {
            $home = '/home/' . (get_current_user() ?: 'www-data');
        }

        return rtrim($home, '/') ?: '/';
    }

    private static function normalizePath(string $path): string
    {
        if ($path === '~') {
            return self::homeDir();
        }
        if (str_starts_with($path, '~/')) {
            return self::homeDir() . substr($path, 1);
        }
        return rtrim($path, '/') ?: '/';
    }

    private static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create runtime directory: {$dir}");
        }
        @chmod($dir, 0700);
    }
}
