<?php

declare(strict_types=1);

namespace app\Modules\Media\Service;

use DomainException;
use RuntimeException;

final class MediaProcessor
{
    public static function process(string $raw, string $mime): array
    {
        if ($mime === 'audio/mp4') {
            return self::voice($raw);
        }
        $info = @getimagesizefromstring($raw);
        if (!$info || $info['mime'] !== $mime || !in_array($mime, ['image/jpeg', 'image/png'], true)
            || $info[0] * $info[1] > 16000000 || max($info[0], $info[1]) > 12000
            || ($mime === 'image/png' && str_contains($raw, 'acTL'))) {
            throw new DomainException('无效图片');
        }
        $image = @imagecreatefromstring($raw);
        if (!$image) {
            throw new DomainException('无法解码图片');
        }
        if ($mime === 'image/jpeg') {
            $stream = tmpfile();
            fwrite($stream, $raw);
            rewind($stream);
            $orientation = @exif_read_data($stream)['Orientation'] ?? 1;
            fclose($stream);
            if (in_array($orientation, [2, 4, 5, 7], true)) {
                imageflip($image, IMG_FLIP_HORIZONTAL);
            }
            $angle = match ($orientation) {
                3, 4 => 180,
                5, 8 => 90,
                6, 7 => -90,
                default => 0,
            };
            if ($angle) {
                $image = imagerotate($image, $angle, 0);
            }
        }
        $width = imagesx($image);
        $height = imagesy($image);
        imagesavealpha($image, true);
        $thumb = imagescale($image, min(360, $width));
        ob_start();
        try {
            imagejpeg($thumb, null, 80);
            $small = ob_get_contents();
            ob_clean();
            $mime === 'image/png' ? imagepng($image) : imagejpeg($image, null, 88);
            $clean = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return [$clean, compact('width', 'height'), $small];
    }

    private static function voice(string $raw): array
    {
        if (strlen($raw) > 2097152 || substr($raw, 4, 4) !== 'ftyp') {
            throw new DomainException('无效音频');
        }
        $source = tmpfile();
        $pcm = tmpfile();
        $out = tmpfile();
        try {
            fwrite($source, $raw);
            $input = stream_get_meta_data($source)['uri'];
            $decoded = stream_get_meta_data($pcm)['uri'];
            $output = stream_get_meta_data($out)['uri'];
            $probe = self::run(['ffprobe', '-v', 'error', '-protocol_whitelist', 'file', '-f', 'mov',
                '-show_entries', 'stream=codec_name,profile,channels,duration,sample_rate', '-of', 'json', $input]);
            $streams = json_decode($probe, true, flags: JSON_THROW_ON_ERROR)['streams'];
            if (count($streams) !== 1 || ($streams[0]['codec_name'] ?? '') !== 'aac'
                || ($streams[0]['profile'] ?? '') !== 'LC' || ($streams[0]['channels'] ?? 0) !== 1) {
                throw new DomainException('仅支持单声道 AAC-LC');
            }
            self::run(['ffmpeg', '-v', 'error', '-nostdin', '-y', '-xerror', '-protocol_whitelist', 'file',
                '-f', 'mov', '-i', $input, '-t', '61', '-ar', '16000', '-ac', '1', '-f', 's16le', $decoded]);
            $size = fstat($pcm)['size'];
            // AAC 尾帧可含静音补齐，容器时长必须与解码样本相差不超过一帧。
            $seconds = (float) ($streams[0]['duration'] ?? 0);
            $rate = (int) ($streams[0]['sample_rate'] ?? 0);
            if ($rate < 8000 || $seconds < 1 || $seconds > 60
                || abs($size / 32000 - $seconds) > 1024 / $rate + 0.001) {
                throw new DomainException('语音长度超限');
            }
            self::run(['ffmpeg', '-v', 'error', '-nostdin', '-y', '-f', 's16le', '-ar', '16000', '-ac', '1',
                '-i', $decoded, '-t', (string) $seconds, '-map_metadata', '-1', '-c:a', 'aac', '-b:a', '48k', '-f', 'mp4', $output]);

            return [stream_get_contents($out), ['duration_ms' => (int) round($seconds * 1000)], null];
        } finally {
            fclose($source);
            fclose($pcm);
            fclose($out);
        }
    }

    private static function run(array $args): string
    {
        $process = proc_open(['timeout', '12', 'prlimit', '--as=805306368', '--cpu=10', '--fsize=4194304', '--', ...$args],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('无法启动音频处理进程');
        }
        $result = stream_get_contents($pipes[1], 65536);
        fclose($pipes[1]);
        $code = proc_close($process);
        if ($code >= 124 || $code < 0) {
            throw new RuntimeException("音频处理依赖不可用或超时 ($code)");
        }
        if ($code !== 0) {
            throw new DomainException('音频解码失败');
        }

        return $result;
    }
}
