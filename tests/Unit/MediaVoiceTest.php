<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Modules\Media\Service\MediaProcessor;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaVoiceTest extends TestCase
{
    public static function durations(): array
    {
        return [[0.9, null], [1, 1000], [2, 2000], [60, 60000], [60.1, null]];
    }

    #[DataProvider('durations')]
    public function testVoiceDuration(float $seconds, ?int $expected): void
    {
        $file = tmpfile();
        try {
            $path = stream_get_meta_data($file)['uri'];
            $process = proc_open(['ffmpeg', '-v', 'error', '-nostdin', '-y', '-f', 'lavfi', '-i',
                'sine=frequency=500:sample_rate=16000', '-t', (string) $seconds, '-ac', '1', '-c:a', 'aac',
                '-b:a', '48k', '-f', 'mp4', $path], [], $pipes);
            self::assertSame(0, proc_close($process));
            if ($expected === null) {
                $this->expectException(DomainException::class);
            }
            [$audio, $metadata] = MediaProcessor::process(stream_get_contents($file), 'audio/mp4');
            self::assertSame($expected, $metadata['duration_ms']);
            self::assertSame('ftyp', substr($audio, 4, 4));
        } finally {
            fclose($file);
        }
    }
}
