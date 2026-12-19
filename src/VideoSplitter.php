<?php declare(strict_types=1);

namespace TgApp;

/**
 * Cuts an oversized video into sequential parts that each fit the per-file
 * upload ceiling. The cut is a stream copy (no re-encode), so it is fast and
 * lossless; boundaries land on the nearest keyframe after the target time.
 */
final class VideoSplitter
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * Split `total` bytes into pieces no larger than `max`. All but the last
     * two pieces are filled completely and the remainder is divided evenly:
     * 7 GiB -> 2 + 2 + 1.5 + 1.5, not 2 + 2 + 2 + 1.
     *
     * @return list<int>
     */
    public static function plan(int $total, int $max): array
    {
        if ($total <= 0 || $max <= 0) {
            return [];
        }
        $count = (int) ceil($total / $max);
        if ($count <= 1) {
            return [$total];
        }
        if ($count === 2) {
            $first = intdiv($total, 2);
            return [$first, $total - $first];
        }
        $front = $max * ($count - 2);
        $remainder = $total - $front;
        $first = intdiv($remainder, 2);
        return array_merge(array_fill(0, $count - 2, $max), [$first, $remainder - $first]);
    }

    /**
     * @param list<string> $cleanup paths of generated parts (and intermediates)
     * @param callable():bool $isCanceled
     * @param callable(int,int):void|null $onProgress done parts, total parts
     * @return list<array{path:string,size:int,duration:float}>
     */
    public function split(
        string $path,
        float $duration,
        array &$cleanup,
        callable $isCanceled,
        ?callable $onProgress = null,
        int $maxBytes = 0,
        int $depth = 0,
    ): array {
        $maxBytes = $maxBytes > 0 ? $maxBytes : $this->config->maxUploadBytes();
        $size = (int) filesize($path);
        if ($size <= 0) {
            throw new \RuntimeException('Cannot split an empty video');
        }
        if ($size <= $maxBytes) {
            return [['path' => $path, 'size' => $size, 'duration' => $duration]];
        }
        if ($duration <= 0) {
            throw new \RuntimeException('Cannot split video: duration is unknown');
        }
        if (!is_executable($this->config->ffmpegBin)) {
            throw new \RuntimeException('Cannot split video: ffmpeg is not available at ' . $this->config->ffmpegBin);
        }

        $sizes = self::plan($size, $maxBytes);
        $count = count($sizes);
        $cumulative = 0;
        $timePoints = [0.0];
        $times = [];
        for ($i = 0; $i < $count - 1; $i++) {
            $cumulative += $sizes[$i];
            $at = $duration * $cumulative / $size;
            $timePoints[] = $at;
            $times[] = number_format($at, 3, '.', '');
        }
        $timePoints[] = $duration;

        if (!is_dir($this->config->tmpDir)
            && !@mkdir($this->config->tmpDir, 0700, true)
            && !is_dir($this->config->tmpDir)) {
            throw new \RuntimeException('Cannot create temporary directory for video split');
        }
        $token = substr(hash('sha256', $path . microtime(true) . bin2hex(random_bytes(8))), 0, 16);
        $pattern = $this->config->tmpDir . '/split-' . $token . '-part-%03d.mp4';
        $command = [
            $this->config->ffmpegBin,
            '-hide_banner', '-loglevel', 'error', '-y',
            '-i', $path,
            '-map', '0:v:0', '-map', '0:a?',
            '-c', 'copy',
            '-f', 'segment',
            '-segment_format', 'mp4',
            '-segment_times', implode(',', $times),
            '-reset_timestamps', '1',
            '-avoid_negative_ts', 'make_zero',
            $pattern,
        ];
        $result = Util::runProcessAsync($command);
        $files = glob($this->config->tmpDir . '/split-' . $token . '-part-*.mp4') ?: [];
        $files = array_values(array_filter($files, static fn (string $f): bool => (bool) preg_match('/-part-\d+\.mp4$/', $f)));
        sort($files, SORT_STRING);
        if ($result['code'] !== 0 || $files === []) {
            foreach ($files as $file) {
                @unlink($file);
            }
            $tail = mb_substr(trim($result['stderr'] !== '' ? $result['stderr'] : $result['stdout']), -500);
            throw new \RuntimeException('ffmpeg could not split the video' . ($tail !== '' ? ': ' . $tail : ''));
        }

        $parts = [];
        $total = count($files);
        foreach ($files as $index => $file) {
            if ($isCanceled()) {
                throw new \RuntimeException('Canceled while splitting video');
            }
            $cleanup[] = $file;
            $partSize = (int) filesize($file);
            $partDuration = $total === $count
                ? max(0.001, ($timePoints[$index + 1] ?? $duration) - ($timePoints[$index] ?? 0.0))
                : $duration / $total;
            if ($partSize > $maxBytes) {
                if ($depth >= 4) {
                    throw new \RuntimeException(
                        'Could not split the video into parts below ' . Util::formatBytes($maxBytes)
                        . '; keyframes are too far apart for a stream-copy split'
                    );
                }
                // Re-cut the oversized piece with headroom for keyframe drift.
                foreach ($this->split($file, $partDuration, $cleanup, $isCanceled, null, (int) floor($maxBytes * 0.85), $depth + 1) as $sub) {
                    $parts[] = $sub;
                }
            } else {
                $parts[] = ['path' => $file, 'size' => $partSize, 'duration' => $partDuration];
            }
            if ($onProgress !== null) {
                $onProgress($index + 1, $total);
            }
        }
        return $parts;
    }
}
