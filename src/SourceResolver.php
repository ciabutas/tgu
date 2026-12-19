<?php declare(strict_types=1);

namespace TgApp;

final class SourceResolver
{
    public function __construct(
        private readonly Config $config,
        private readonly MediaProbe $probe,
    ) {
    }

    /**
     * Resolve a queued job into a local file.
     *
     * @param array<string,mixed> $job
     * @param callable(int,int,float):void $onProgress bytes done, total, percentage
     * @param callable():bool $isCanceled
     * @return array{path:string,name:string,mime:string,cleanup:bool}
     */
    public function resolve(array $job, callable $onProgress, callable $isCanceled): array
    {
        $type = (string) $job['source_type'];
        $ref = (string) $job['source_ref'];

        return match ($type) {
            'local' => $this->resolveLocal($job, $ref),
            'web' => $this->resolveWeb($job, $ref),
            'url' => $this->resolveUrl($job, $ref, $onProgress, $isCanceled),
            'ytdlp', 'youtube' => $this->resolveYtdlp($job, $ref, $onProgress, $isCanceled),
            'telegram' => throw new \RuntimeException('Telegram file IDs are handled directly by the upload service'),
            default => throw new \RuntimeException("Unsupported source type: {$type}"),
        };
    }

    /** @return array{path:string,name:string,mime:string,cleanup:bool} */
    private function resolveLocal(array $job, string $path): array
    {
        if (!is_file($path)) {
            throw new \RuntimeException("Local source file not found: {$path}");
        }
        if (!$this->config->isAllowedLocalPath($path)) {
            throw new \RuntimeException('Local source is outside ALLOWED_LOCAL_ROOTS');
        }
        $size = (int) filesize($path);
        if ($size <= 0) {
            throw new \RuntimeException('Local source file is empty');
        }
        if ($size > $this->config->maxSourceBytes()) {
            throw new \RuntimeException('File exceeds the configured maximum of ' . Util::formatBytes($this->config->maxFileBytes));
        }
        $name = Util::safeFilename((string) ($job['file_name'] ?? ''), basename($path));
        return [
            'path' => $path,
            'name' => $name === 'file' ? basename($path) : $name,
            'mime' => $this->probe->detectMime($path),
            'cleanup' => false,
        ];
    }

    /** @return array{path:string,name:string,mime:string,cleanup:bool} */
    private function resolveWeb(array $job, string $path): array
    {
        $real = realpath($path);
        $base = realpath($this->config->downloadDir);
        if ($real === false || $base === false || !str_starts_with($real, $base . '/')) {
            throw new \RuntimeException('Web upload file is missing or outside the download directory');
        }
        $size = (int) filesize($real);
        if ($size <= 0) {
            throw new \RuntimeException('Web upload file is empty');
        }
        if ($size > $this->config->maxSourceBytes()) {
            throw new \RuntimeException('File exceeds the configured maximum of ' . Util::formatBytes($this->config->maxFileBytes));
        }
        $name = Util::safeFilename((string) ($job['file_name'] ?? basename($real)), basename($real));
        return [
            'path' => $real,
            'name' => $name,
            'mime' => $this->probe->detectMime($real),
            'cleanup' => !$this->config->keepSources,
        ];
    }

    /**
     * @param callable(int,int,float):void $onProgress
     * @param callable():bool $isCanceled
     * @return array{path:string,name:string,mime:string,cleanup:bool}
     */
    private function resolveUrl(array $job, string $url, callable $onProgress, callable $isCanceled): array
    {
        Util::assertPublicUrl($url, $this->config->allowPrivateUrls);
        $name = $this->nameFromUrl($url);
        $dest = $this->config->downloadDir . '/job-' . (int) $job['id'] . '-' . bin2hex(random_bytes(6)) . '-' . $name;
        $auto = $this->isAutoJob($job);

        try {
            $result = Util::httpDownload(
                $url,
                $dest,
                $this->config->maxSourceBytes(),
                function (int $done, int $total) use ($onProgress): void {
                    $progress = $total > 0 ? ($done / $total) * 100 : 0.0;
                    $onProgress($done, $total, $progress);
                },
                $isCanceled,
                $this->config->allowPrivateUrls,
            );
        } catch (\Throwable $e) {
            if ($auto && !$isCanceled() && $this->canUseYtdlp() && $this->shouldRetryWithYtdlp($e)) {
                return $this->resolveYtdlpWithContext($job, $url, $onProgress, $isCanceled, $e);
            }
            throw $e;
        }

        if ($result['size'] <= 0) {
            @unlink($result['path']);
            throw new \RuntimeException('Downloaded file is empty');
        }
        if ($result['size'] > $this->config->maxSourceBytes()) {
            @unlink($result['path']);
            throw new \RuntimeException('Downloaded file exceeds the configured maximum');
        }

        $mime = is_string($result['mime']) ? trim(explode(';', $result['mime'], 2)[0]) : '';
        $detected = $this->probe->detectMime($result['path']);
        if ($mime === '' || $mime === 'application/octet-stream') {
            $mime = $detected;
        }

        if ($this->isHtmlMime($mime) || $this->isHtmlMime($detected)) {
            @unlink($result['path']);
            if ($auto && $this->canUseYtdlp()) {
                return $this->resolveYtdlpWithContext($job, $url, $onProgress, $isCanceled, null);
            }
            $hint = !$this->config->allowYtdlp
                ? 'ALLOW_YTDLP is false'
                : 'yt-dlp is not installed at ' . $this->config->ytdlpBin;
            throw new \RuntimeException('URL returned an HTML page, not a media file; ' . $hint . '.');
        }

        $name = $this->ensureExtension($name, $mime);

        return [
            'path' => $result['path'],
            'name' => $name,
            'mime' => $mime,
            'cleanup' => !$this->config->keepSources,
        ];
    }

    /**
     * @param callable(int,int,float):void $onProgress
     * @param callable():bool $isCanceled
     * @return array{path:string,name:string,mime:string,cleanup:bool}
     */
    private function resolveYtdlpWithContext(
        array $job,
        string $url,
        callable $onProgress,
        callable $isCanceled,
        ?\Throwable $directError,
    ): array {
        try {
            return $this->resolveYtdlp($job, $url, $onProgress, $isCanceled);
        } catch (\Throwable $e) {
            if ($directError === null) {
                // The HTML-page fallback has no direct-download error to prepend.
                // resolveYtdlp() already prefixes its message with "yt-dlp failed:".
                throw $e;
            }
            $detail = preg_replace('/^yt-dlp failed:\s*/i', '', $e->getMessage()) ?? $e->getMessage();
            throw new \RuntimeException(
                'Direct download failed: ' . $directError->getMessage() . '; yt-dlp failed: ' . $detail,
                0,
                $e
            );
        }
    }

    /** @param array<string,mixed> $job */
    private function isAutoJob(array $job): bool
    {
        $meta = $job['source_meta'] ?? [];
        if (is_string($meta) && $meta !== '') {
            $decoded = json_decode($meta, true);
            $meta = is_array($decoded) ? $decoded : [];
        }
        return is_array($meta) && !empty($meta['auto']);
    }

    private function canUseYtdlp(): bool
    {
        return $this->config->allowYtdlp && is_executable($this->config->ytdlpBin);
    }

    private function shouldRetryWithYtdlp(\Throwable $e): bool
    {
        $message = $e->getMessage();
        foreach ([
            'Malformed URL',
            'Only http and https URLs',
            'URLs with credentials',
            'URL has no host',
            'Local hostnames',
            'Private or reserved',
            'Could not resolve URL host',
        ] as $skip) {
            if (str_contains($message, $skip)) {
                return false;
            }
        }
        return true;
    }

    private function isHtmlMime(string $mime): bool
    {
        $mime = strtolower(trim(explode(';', $mime, 2)[0]));
        return $mime === 'text/html' || $mime === 'application/xhtml+xml';
    }

    /**
     * @param callable(int,int,float):void $onProgress
     * @param callable():bool $isCanceled
     * @return array{path:string,name:string,mime:string,cleanup:bool}
     */
    private function resolveYtdlp(array $job, string $url, callable $onProgress, callable $isCanceled, int $depth = 0): array
    {
        if (!$this->config->allowYtdlp) {
            throw new \RuntimeException('yt-dlp downloads are disabled (ALLOW_YTDLP=false)');
        }
        Util::assertPublicUrl($url, $this->config->allowPrivateUrls);
        $bin = $this->config->ytdlpBin;
        if (!is_executable($bin)) {
            throw new \RuntimeException('yt-dlp is not installed at ' . $bin);
        }

        $dir = $this->config->downloadDir . '/yt-' . (int) $job['id'] . '-' . bin2hex(random_bytes(6));
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create yt-dlp working directory');
        }
        $pathFile = $dir . '/result-path.txt';

        // With splitting enabled the source may exceed the per-file ceiling;
        // let the worker cut it into parts instead of refusing the download.
        $sizeLimit = $this->config->splitLarge
            ? []
            : ['--max-filesize', max(1, (int) floor($this->config->maxFileBytes / 1024 / 1024)) . 'M'];
        $command = [
            $bin,
            '--no-playlist',
            '--restrict-filenames',
            '--no-warnings',
            '--newline',
            '--progress',
            '--no-simulate',
            '--merge-output-format', 'mp4',
            // Prefer H.264/AAC so Telegram can stream the result without a
            // slow transcode. Fall back to whatever is available.
            '-f', 'bv*[vcodec^=avc1]+ba[acodec^=mp4a]/b[ext=mp4]/bv*+ba/b',
            ...$sizeLimit,
            '--socket-timeout', '30',
            '--retries', '3',
            '--no-write-info-json',
            '--print-to-file', 'after_move:filepath', $pathFile,
            '-o', $dir . '/%(title).120B-%(id)s.%(ext)s',
        ];
        if ($this->config->ytdlpCookies !== '') {
            $command[] = '--cookies';
            $command[] = $this->config->ytdlpCookies;
        }
        $command[] = '--';
        $command[] = $url;

        $lastPercent = -1.0;
        $result = Util::runProcessAsync($command, function (string $line, bool $isStderr) use ($onProgress, $isCanceled, &$lastPercent): void {
            if ($isCanceled()) {
                throw new \RuntimeException('Canceled');
            }
            if ($isStderr) {
                return;
            }
            $percent = Util::parsePercent($line);
            if ($percent !== null && $percent !== $lastPercent) {
                $lastPercent = $percent;
                $onProgress(0, 0, $percent);
            }
        });

        if ($result['code'] !== 0) {
            $output = $result['stderr'] . "\n" . $result['stdout'];
            $this->removeDir($dir);

            // Some wrapper pages embed a real video (for example a YouTube
            // watch URL in <source type="video/youtube">). yt-dlp's generic
            // extractor then selects a bogus format with extension "youtube"
            // and refuses it for safety. Extract the embedded URL yt-dlp
            // found and retry against that page instead.
            if ($depth < 2 && $this->isUnsafeExtensionError($output)) {
                $embedded = $this->findEmbeddedYtdlpUrl($url);
                if ($embedded !== null && !$this->sameUrl($embedded, $url)) {
                    return $this->resolveYtdlp($job, $embedded, $onProgress, $isCanceled, $depth + 1);
                }
            }

            $tail = mb_substr(trim($result['stderr'] !== '' ? $result['stderr'] : $result['stdout']), -1000);
            throw new \RuntimeException('yt-dlp failed: ' . ($tail !== '' ? $tail : 'exit code ' . $result['code']));
        }

        $path = is_file($pathFile) ? trim((string) file_get_contents($pathFile)) : '';
        if ($path === '' || !is_file($path)) {
            $path = $this->findNewestFile($dir);
        }
        if ($path === null || !is_file($path)) {
            $this->removeDir($dir);
            throw new \RuntimeException('yt-dlp did not produce a file');
        }
        $size = (int) filesize($path);
        if ($size <= 0) {
            $this->removeDir($dir);
            throw new \RuntimeException('yt-dlp produced an empty file');
        }
        if ($size > $this->config->maxSourceBytes()) {
            $this->removeDir($dir);
            throw new \RuntimeException('Downloaded video exceeds the configured maximum of ' . Util::formatBytes($this->config->maxFileBytes));
        }

        $name = Util::safeFilename(basename($path));
        $mime = $this->probe->detectMime($path);
        @unlink($pathFile);

        return [
            'path' => $path,
            'name' => $name,
            'mime' => $mime,
            'cleanup' => !$this->config->keepSources,
        ];
    }

    private function isUnsafeExtensionError(string $output): bool
    {
        return stripos($output, 'extracted extension') !== false
            && stripos($output, 'is unusual') !== false;
    }

    /**
     * Ask yt-dlp which URL it selected for this page, without downloading.
     * Used only after an unsafe-extension failure, e.g. a wrapper page whose
     * best format URL is the embedded YouTube watch page.
     */
    private function findEmbeddedYtdlpUrl(string $url): ?string
    {
        if (!$this->config->allowYtdlp || !is_executable($this->config->ytdlpBin)) {
            return null;
        }

        $command = [
            $this->config->ytdlpBin,
            '--simulate',
            '--no-playlist',
            '--no-warnings',
            '--socket-timeout', '30',
            '--retries', '2',
            '--print', '%(url)s',
        ];
        if ($this->config->ytdlpCookies !== '') {
            $command[] = '--cookies';
            $command[] = $this->config->ytdlpCookies;
        }
        $command[] = '--';
        $command[] = $url;

        try {
            $result = Util::runProcessAsync($command);
        } catch (\Throwable) {
            return null;
        }
        if ($result['code'] !== 0) {
            return null;
        }

        foreach (preg_split('/\s+/', trim($result['stdout'])) ?: [] as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '' || !preg_match('#^https?://#i', $candidate) || $this->sameUrl($candidate, $url)) {
                continue;
            }
            try {
                Util::assertPublicUrl($candidate, $this->config->allowPrivateUrls);
            } catch (\Throwable) {
                continue;
            }
            return $candidate;
        }

        return null;
    }

    private function sameUrl(string $a, string $b): bool
    {
        return rtrim($a, '/') === rtrim($b, '/');
    }

    private function nameFromUrl(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $name = Util::safeFilename(rawurldecode(basename($path)), 'download');
        if (pathinfo($name, PATHINFO_EXTENSION) === '') {
            $name .= '.bin';
        }
        return $name;
    }

    private function ensureExtension(string $name, string $mime): string
    {
        if (pathinfo($name, PATHINFO_EXTENSION) !== '' && pathinfo($name, PATHINFO_EXTENSION) !== 'bin') {
            return $name;
        }
        $ext = match ($mime) {
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            'video/x-matroska' => 'mkv',
            'video/webm' => 'webm',
            'video/x-msvideo' => 'avi',
            default => null,
        };
        if ($ext === null) {
            return $name;
        }
        return preg_replace('/\.bin$/i', '', $name) . '.' . $ext;
    }

    private function findNewestFile(string $dir): ?string
    {
        $best = null;
        $bestTime = -1;
        foreach (glob($dir . '/*') ?: [] as $file) {
            if (!is_file($file) || str_ends_with($file, '.txt')) {
                continue;
            }
            $mtime = (int) filemtime($file);
            if ($mtime > $bestTime) {
                $best = $file;
                $bestTime = $mtime;
            }
        }
        return $best;
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
}
