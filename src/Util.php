<?php declare(strict_types=1);

namespace TgApp;

use Amp\ByteStream\ReadableStream;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Amp\Process\Process;

final class Util
{
    public const USER_AGENT = 'tgapp/1.0 (+https://yt.c4.lt/tg)';

    public static function e(string|int|float|null $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param array<string,mixed> $data */
    public static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /** @return array<string,mixed> */
    public static function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || $raw === '') {
            return [];
        }
        if (strlen($raw) > 1024 * 1024) {
            throw new \RuntimeException('JSON body too large');
        }
        try {
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Invalid JSON: ' . $e->getMessage());
        }
        if (!is_array($decoded)) {
            throw new \RuntimeException('JSON body must be an object');
        }
        return $decoded;
    }

    public static function randomToken(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }

    public static function safeFilename(string $name, string $fallback = 'file'): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^\pL\pN._ ()\[\]-]+/u', '_', $name) ?? '';
        $name = trim($name, " .\t\n\r\0\x0B");
        if ($name === '' || $name === '.' || $name === '..') {
            $name = $fallback;
        }
        if (strlen($name) > 180) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $base = pathinfo($name, PATHINFO_FILENAME);
            $base = substr($base, 0, 170);
            $name = $base . ($ext !== '' ? '.' . $ext : '');
        }
        return $name;
    }

    public static function mimeForName(string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return match ($ext) {
            'mp4', 'm4v' => 'video/mp4',
            'mov' => 'video/quicktime',
            'mkv' => 'video/x-matroska',
            'webm' => 'video/webm',
            'avi' => 'video/x-msvideo',
            'flv' => 'video/x-flv',
            'wmv' => 'video/x-ms-wmv',
            'ts' => 'video/mp2t',
            'mpeg', 'mpg' => 'video/mpeg',
            'm4a' => 'audio/mp4',
            'mp3' => 'audio/mpeg',
            'aac' => 'audio/aac',
            'ogg', 'opus' => 'audio/ogg',
            'flac' => 'audio/flac',
            'wav' => 'audio/wav',
            'gif' => 'image/gif',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'pdf' => 'application/pdf',
            'zip' => 'application/zip',
            default => 'application/octet-stream',
        };
    }

    public static function formatBytes(int|float $bytes): string
    {
        $bytes = max(0, $bytes);
        if ($bytes < 1024) {
            return number_format($bytes, 0) . ' B';
        }
        $units = ['KiB', 'MiB', 'GiB', 'TiB'];
        $value = $bytes;
        foreach ($units as $unit) {
            $value /= 1024;
            if ($value < 1024) {
                return number_format($value, $value >= 100 ? 0 : 1) . ' ' . $unit;
            }
        }
        return number_format($value, 1) . ' PiB';
    }

    public static function isYoutubeUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return $host === 'youtu.be'
            || $host === 'youtube.com'
            || $host === 'www.youtube.com'
            || $host === 'm.youtube.com'
            || $host === 'music.youtube.com';
    }

    /**
     * Validate an http(s) URL before the worker makes an outbound request.
     * Blocks private, loopback, link-local, CGNAT and otherwise reserved ranges.
     */
    public static function assertPublicUrl(string $url, bool $allowPrivate = false): void
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new \RuntimeException('Malformed URL');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \RuntimeException('Only http and https URLs are allowed');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \RuntimeException('URLs with credentials are not allowed');
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            throw new \RuntimeException('URL has no host');
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new \RuntimeException('Local hostnames are not allowed');
        }
        if ($allowPrivate) {
            return;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!self::isPublicIp($host)) {
                throw new \RuntimeException('Private or reserved IP addresses are not allowed');
            }
            return;
        }

        $ips = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }
        $v6 = @dns_get_record($host, DNS_AAAA);
        if (is_array($v6)) {
            foreach ($v6 as $record) {
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }
        $ips = array_values(array_unique($ips));
        if ($ips === []) {
            throw new \RuntimeException('Could not resolve URL host');
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new \RuntimeException('URL resolves to a private or reserved address');
            }
        }
    }

    public static function isPublicIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        if (str_contains($ip, ':') && str_contains($ip, '.')) {
            // IPv4-mapped/compatible IPv6 address: validate the embedded IPv4 part.
            $mapped = substr($ip, (int) strrpos($ip, ':') + 1);
            return self::isPublicIp($mapped);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        if (str_contains($ip, '.')) {
            $long = ip2long($ip);
            if ($long !== false) {
                $cgnatStart = ip2long('100.64.0.0');
                $cgnatEnd = ip2long('100.127.255.255');
                if ($cgnatStart !== false && $cgnatEnd !== false && $long >= $cgnatStart && $long <= $cgnatEnd) {
                    return false;
                }
            }
        }
        return true;
    }

    public static function resolveUrl(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location)) {
            return $location;
        }
        $parts = parse_url($base);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new \RuntimeException('Cannot resolve relative redirect');
        }
        $scheme = $parts['scheme'];
        $authority = $parts['host'];
        if (isset($parts['port'])) {
            $authority .= ':' . $parts['port'];
        }
        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $scheme . '://' . $authority . $location;
        }
        $path = $parts['path'] ?? '/';
        $dir = rtrim(str_contains($path, '/') ? substr($path, 0, (int) strrpos($path, '/')) : '', '/');
        return $scheme . '://' . $authority . ($dir !== '' ? $dir : '') . '/' . ltrim($location, '/');
    }

    /**
     * Asynchronous streaming HTTP(S) download using amphp/http-client.
     *
     * @param callable(int,int):void $onProgress downloaded, total (0 if unknown)
     * @param callable():bool $isCanceled
     * @return array{path:string,size:int,mime:?string,final_url:string}
     */
    public static function httpDownload(
        string $url,
        string $dest,
        int $maxBytes,
        callable $onProgress,
        callable $isCanceled,
        bool $allowPrivate = false,
    ): array {
        $part = $dest . '.part';
        $fp = null;
        $client = (new HttpClientBuilder())->followRedirects(0)->build();

        try {
            for ($redirect = 0; $redirect <= 5; $redirect++) {
                self::assertPublicUrl($url, $allowPrivate);

                $request = new Request($url);
                $request->setTransferTimeout(0);
                $request->setInactivityTimeout(120);
                $request->setTcpConnectTimeout(30);
                $request->setTlsHandshakeTimeout(30);
                $request->setHeader('user-agent', self::USER_AGENT);
                $request->setHeader('accept', '*/*');

                $response = $client->request($request);
                $status = $response->getStatus();

                if (in_array($status, [301, 302, 303, 307, 308], true)) {
                    $location = $response->getHeader('location');
                    $response->getBody()->close();
                    if ($location === null || $location === '') {
                        throw new \RuntimeException("HTTP {$status} without Location header");
                    }
                    $url = self::resolveUrl($url, $location);
                    continue;
                }

                if ($status !== 200) {
                    $response->getBody()->close();
                    throw new \RuntimeException("HTTP {$status} while downloading");
                }

                $total = (int) ($response->getHeader('content-length') ?? 0);
                if ($total > 0 && $total > $maxBytes) {
                    $response->getBody()->close();
                    throw new \RuntimeException('Remote file is larger than the configured limit');
                }

                $mime = $response->getHeader('content-type');
                if ($mime !== null) {
                    $mime = trim(explode(';', $mime, 2)[0]);
                }
                $fp = @fopen($part, 'wb');
                if ($fp === false) {
                    $response->getBody()->close();
                    throw new \RuntimeException("Cannot write download file: {$part}");
                }

                $done = 0;
                $lastNotify = 0.0;
                $body = $response->getBody();
                $onProgress(0, $total);
                while (($chunk = $body->read()) !== null) {
                    if ($isCanceled()) {
                        throw new \RuntimeException('Canceled');
                    }
                    $len = strlen($chunk);
                    $done += $len;
                    if ($done > $maxBytes) {
                        throw new \RuntimeException('Remote file is larger than the configured limit');
                    }
                    $written = 0;
                    while ($written < $len) {
                        $n = fwrite($fp, substr($chunk, $written));
                        if ($n === false || $n === 0) {
                            throw new \RuntimeException('Failed writing download file');
                        }
                        $written += $n;
                    }
                    $now = microtime(true);
                    if ($now - $lastNotify >= 0.5) {
                        $onProgress($done, $total);
                        $lastNotify = $now;
                    }
                }
                $onProgress($done, $total);
                fclose($fp);
                $fp = null;

                if (!@rename($part, $dest)) {
                    throw new \RuntimeException('Cannot finalize download file');
                }
                @chmod($dest, 0600);

                return ['path' => $dest, 'size' => $done, 'mime' => $mime, 'final_url' => $url];
            }
            throw new \RuntimeException('Too many redirects');
        } catch (\Throwable $e) {
            if (is_resource($fp)) {
                fclose($fp);
            }
            @unlink($part);
            throw $e;
        }
    }

    /**
     * Run a short-lived process synchronously (safe for ffprobe/ffmpeg metadata calls).
     *
     * @param list<string> $command
     * @return array{code:int,stdout:string,stderr:string,timed_out:bool}
     */
    public static function runProcess(array $command, int $timeoutSeconds = 60): array
    {
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('Failed to start process: ' . implode(' ', $command));
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $start = microtime(true);
        $timedOut = false;

        while (true) {
            $status = proc_get_status($process);
            $read = [];
            if (!feof($pipes[1])) {
                $read[] = $pipes[1];
            }
            if (!feof($pipes[2])) {
                $read[] = $pipes[2];
            }
            if ($read !== []) {
                $write = null;
                $except = null;
                @stream_select($read, $write, $except, 0, 200000);
                foreach ($read as $stream) {
                    $chunk = fread($stream, 65536);
                    if ($chunk !== false && $chunk !== '') {
                        if ($stream === $pipes[1]) {
                            $stdout .= $chunk;
                        } else {
                            $stderr .= $chunk;
                        }
                    }
                }
            } else {
                usleep(50000);
            }

            if (!$status['running']) {
                break;
            }
            if ($timeoutSeconds > 0 && microtime(true) - $start > $timeoutSeconds) {
                $timedOut = true;
                proc_terminate($process, 9);
                break;
            }
        }

        $stdout .= stream_get_contents($pipes[1]) ?: '';
        $stderr .= stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => $timedOut];
    }

    /**
     * Run a long-lived process asynchronously so the bot event loop stays responsive.
     *
     * @param list<string> $command
     * @param null|callable(string,bool):void $onLine line, isStderr
     * @return array{code:int,stdout:string,stderr:string}
     */
    public static function runProcessAsync(array $command, ?callable $onLine = null): array
    {
        $process = Process::start($command);
        $stdout = '';
        $stderr = '';
        $buffers = ['out' => '', 'err' => ''];

        $reader = static function (ReadableStream $stream, bool $isErr) use (&$stdout, &$stderr, &$buffers, $onLine): void {
            $key = $isErr ? 'err' : 'out';
            while (($chunk = $stream->read()) !== null) {
                if ($isErr) {
                    $stderr .= $chunk;
                } else {
                    $stdout .= $chunk;
                }
                if ($onLine !== null) {
                    $buffers[$key] .= $chunk;
                    while (($pos = strpos($buffers[$key], "\n")) !== false) {
                        $line = rtrim(substr($buffers[$key], 0, $pos), "\r");
                        $buffers[$key] = substr($buffers[$key], $pos + 1);
                        if ($line !== '') {
                            $onLine($line, $isErr);
                        }
                    }
                }
            }
            if ($onLine !== null && $buffers[$key] !== '') {
                $onLine($buffers[$key], $isErr);
                $buffers[$key] = '';
            }
        };

        $outFuture = \Amp\async(fn () => $reader($process->getStdout(), false));
        $errFuture = \Amp\async(fn () => $reader($process->getStderr(), true));

        try {
            $outFuture->await();
            $errFuture->await();
            $code = $process->join();
        } catch (\Throwable $e) {
            $process->kill();
            throw $e;
        }

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * Parse common yt-dlp progress lines into a 0-100 percentage.
     */
    public static function parsePercent(string $line): ?float
    {
        if (preg_match('/\[download\]\s+([0-9]+(?:\.[0-9]+)?)%/i', $line, $m)) {
            return min(100.0, max(0.0, (float) $m[1]));
        }
        return null;
    }
}
