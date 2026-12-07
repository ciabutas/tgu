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
            'youtube' => $this->resolveYoutube($job, $ref, $onProgress, $isCanceled),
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
        if ($size > $this->config->maxFileBytes) {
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
        if ($size > $this->config->maxFileBytes) {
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

        $result = Util::httpDownload(
            $url,
            $dest,
            $this->config->maxFileBytes,
            function (int $done, int $total) use ($onProgress): void {
                $progress = $total > 0 ? ($done / $total) * 100 : 0.0;
                $onProgress($done, $total, $progress);
            },
            $isCanceled,
            $this->config->allowPrivateUrls,
        );

        if ($result['size'] <= 0) {
            throw new \RuntimeException('Downloaded file is empty');
        }
        if ($result['size'] > $this->config->maxFileBytes) {
            @unlink($result['path']);
            throw new \RuntimeException('Downloaded file exceeds the configured maximum');
        }

        $mime = is_string($result['mime']) && $result['mime'] !== '' ? $result['mime'] : $this->probe->detectMime($result['path']);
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
    private function resolveYoutube(array $job, string $url, callable $onProgress, callable $isCanceled): array
    {
        if (!$this->config->allowYoutube) {
            throw new \RuntimeException('YouTube downloads are disabled');
        }
        Util::assertPublicUrl($url, $this->config->allowPrivateUrls);
        if (!Util::isYoutubeUrl($url)) {
            throw new \RuntimeException('yt-dlp mode is limited to YouTube URLs; use URL mode for direct files');
        }
        $bin = $this->config->ytdlpBin;
        if (!is_executable($bin)) {
            throw new \RuntimeException('yt-dlp is not installed at ' . $bin);
        }

        $dir = $this->config->downloadDir . '/yt-' . (int) $job['id'] . '-' . bin2hex(random_bytes(6));
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create yt-dlp working directory');
        }
        $pathFile = $dir . '/result-path.txt';

        $maxMb = max(1, (int) floor($this->config->maxFileBytes / 1024 / 1024));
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
            '--max-filesize', $maxMb . 'M',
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
            $this->removeDir($dir);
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
        if ($size > $this->config->maxFileBytes) {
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
