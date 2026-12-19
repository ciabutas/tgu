<?php declare(strict_types=1);

namespace TgApp;

final class MediaProbe
{
    public function __construct(private readonly Config $config)
    {
    }

    public function ffprobeAvailable(): bool
    {
        return is_executable($this->config->ffprobeBin);
    }

    public function ffmpegAvailable(): bool
    {
        return is_executable($this->config->ffmpegBin);
    }

    /**
     * @return array<string,mixed>
     */
    public function probe(string $path): array
    {
        $size = is_file($path) ? (int) filesize($path) : 0;
        $mime = $this->detectMime($path);
        $base = [
            'ok' => false,
            'path' => $path,
            'size' => $size,
            'mime' => $mime,
            'format' => null,
            'format_long' => null,
            'duration' => 0.0,
            'width' => 0,
            'height' => 0,
            'video_codec' => null,
            'audio_codec' => null,
            'has_video' => false,
            'has_audio' => false,
            'compatible' => false,
            'can_remux' => false,
            'reason' => 'ffprobe is not available',
            'raw' => null,
        ];
        if (!is_file($path) || $size <= 0) {
            $base['reason'] = 'File is missing or empty';
            return $base;
        }
        if (!$this->ffprobeAvailable()) {
            return $base;
        }

        $result = Util::runProcess([
            $this->config->ffprobeBin,
            '-v', 'error',
            '-print_format', 'json',
            '-show_format',
            '-show_streams',
            $path,
        ], 120);

        if ($result['code'] !== 0 || trim($result['stdout']) === '') {
            $base['reason'] = 'ffprobe failed: ' . mb_substr(trim($result['stderr']), 0, 500);
            return $base;
        }

        $json = json_decode($result['stdout'], true);
        if (!is_array($json)) {
            $base['reason'] = 'ffprobe returned invalid JSON';
            return $base;
        }

        $format = is_array($json['format'] ?? null) ? $json['format'] : [];
        $streams = is_array($json['streams'] ?? null) ? $json['streams'] : [];
        $video = null;
        $audio = null;
        foreach ($streams as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            $type = $stream['codec_type'] ?? null;
            if ($type === 'video' && $video === null) {
                if ((int) ($stream['disposition']['attached_pic'] ?? 0) === 1) {
                    continue;
                }
                $video = $stream;
            } elseif ($type === 'audio' && $audio === null) {
                $audio = $stream;
            }
        }

        $duration = (float) ($format['duration'] ?? $video['duration'] ?? $audio['duration'] ?? 0);
        $width = (int) ($video['width'] ?? 0);
        $height = (int) ($video['height'] ?? 0);
        $videoCodec = isset($video['codec_name']) ? strtolower((string) $video['codec_name']) : null;
        $audioCodec = isset($audio['codec_name']) ? strtolower((string) $audio['codec_name']) : null;
        $formatName = strtolower((string) ($format['format_name'] ?? ''));

        $probe = $base;
        $probe['ok'] = true;
        $probe['format'] = $formatName !== '' ? $formatName : null;
        $probe['format_long'] = $format['format_long_name'] ?? null;
        $probe['duration'] = max(0.0, $duration);
        $probe['width'] = $width;
        $probe['height'] = $height;
        $probe['video_codec'] = $videoCodec;
        $probe['audio_codec'] = $audioCodec;
        $probe['has_video'] = $video !== null;
        $probe['has_audio'] = $audio !== null;
        $probe['raw'] = $json;

        if ($mime === 'application/octet-stream') {
            $mime = $video !== null ? 'video/mp4' : Util::mimeForName($path);
            $probe['mime'] = $mime;
        }

        [$compatible, $canRemux, $reason] = $this->compatibility($formatName, $videoCodec, $audioCodec, $video !== null);
        $probe['compatible'] = $compatible;
        $probe['can_remux'] = $canRemux;
        $probe['reason'] = $reason;

        return $probe;
    }

    /** @return array{0:bool,1:bool,2:string} */
    private function compatibility(string $format, ?string $videoCodec, ?string $audioCodec, bool $hasVideo): array
    {
        if (!$hasVideo) {
            return [false, false, 'No video stream found'];
        }
        $videoOk = in_array($videoCodec, ['h264', 'hevc'], true);
        $audioOk = $audioCodec === null || in_array($audioCodec, ['aac', 'mp3'], true);
        $mp4 = str_contains($format, 'mp4') || str_contains($format, 'mov') || str_contains($format, 'm4v');
        if ($videoOk && $audioOk && $mp4) {
            return [true, true, 'Telegram-compatible MP4'];
        }
        if ($videoOk && $audioOk) {
            return [false, true, "Container {$format} can be remuxed to MP4 without re-encoding"];
        }
        $parts = [];
        if (!$videoOk) {
            $parts[] = 'video codec ' . ($videoCodec ?? 'unknown');
        }
        if (!$audioOk) {
            $parts[] = 'audio codec ' . ($audioCodec ?? 'unknown');
        }
        return [false, false, 'Needs transcoding: ' . implode(', ', $parts)];
    }

    public function thumbnail(string $path, string $outDir, float $duration = 0.0): ?string
    {
        if (!$this->ffmpegAvailable() || !is_file($path)) {
            return null;
        }
        if (!is_dir($outDir) && !@mkdir($outDir, 0700, true) && !is_dir($outDir)) {
            return null;
        }
        $out = $outDir . '/thumb-' . substr(hash('sha256', $path . microtime(true)), 0, 16) . '.jpg';
        $seek = $duration > 2 ? min(10.0, $duration / 3) : 0.0;
        $attempts = $seek > 0 ? [$seek, 0.0] : [0.0];
        foreach ($attempts as $at) {
            $cmd = [
                $this->config->ffmpegBin,
                '-hide_banner', '-loglevel', 'error', '-y',
                '-ss', number_format($at, 3, '.', ''),
                '-i', $path,
                '-frames:v', '1',
                '-vf', 'scale=320:-2:force_original_aspect_ratio=decrease',
                '-q:v', '3',
                $out,
            ];
            $result = Util::runProcess($cmd, 120);
            if ($result['code'] === 0 && is_file($out) && filesize($out) > 0) {
                @chmod($out, 0600);
                return $out;
            }
            @unlink($out);
        }
        return null;
    }

    public function remux(string $path, string $out): bool
    {
        if (!$this->ffmpegAvailable()) {
            return false;
        }
        // Called from the worker coroutine. Use the async process runner so the
        // bot keeps responding while ffmpeg runs.
        $result = Util::runProcessAsync([
            $this->config->ffmpegBin,
            '-hide_banner', '-loglevel', 'error', '-y',
            '-i', $path,
            '-map', '0:v:0',
            '-map', '0:a?',
            '-c', 'copy',
            '-movflags', '+faststart',
            $out,
        ]);
        return $result['code'] === 0 && is_file($out) && filesize($out) > 0;
    }

    public function transcode(string $path, string $out): bool
    {
        if (!$this->ffmpegAvailable()) {
            return false;
        }
        // Called from the worker coroutine. Use the async process runner so the
        // bot keeps responding while a long transcode is in progress.
        $result = Util::runProcessAsync([
            $this->config->ffmpegBin,
            '-hide_banner', '-loglevel', 'error', '-y',
            '-i', $path,
            '-map', '0:v:0',
            '-map', '0:a?',
            '-vf', 'scale=trunc(iw/2)*2:trunc(ih/2)*2',
            '-c:v', 'libx264',
            '-preset', 'veryfast',
            '-crf', '23',
            '-pix_fmt', 'yuv420p',
            '-profile:v', 'high',
            '-level', '4.1',
            '-c:a', 'aac',
            '-b:a', '160k',
            '-movflags', '+faststart',
            $out,
        ]);
        return $result['code'] === 0 && is_file($out) && filesize($out) > 0;
    }

    public function detectMime(string $path): string
    {
        $mime = '';
        if (is_file($path)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detected = $finfo->file($path);
            if (is_string($detected)) {
                $mime = $detected;
            }
        }
        if ($mime === '' || $mime === 'application/octet-stream' || $mime === 'inode/x-empty') {
            $byName = Util::mimeForName($path);
            if ($byName !== 'application/octet-stream') {
                return $byName;
            }
        }
        return $mime !== '' ? $mime : 'application/octet-stream';
    }
}
