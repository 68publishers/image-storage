<?php

/**
 * @testCase
 */

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\Resource;

use SixtyEightPublishers\ImageStorage\Resource\JpegFrameReader;
use SixtyEightPublishers\ImageStorage\Tests\Fixtures\TestImages;
use Tester\Assert;
use Tester\TestCase;
use function chr;
use function file_put_contents;
use function ini_set;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function microtime;
use function pack;
use function sprintf;
use function str_repeat;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

require __DIR__ . '/../bootstrap.php';

/**
 * The size of the first frame as libjpeg (jdmarker.c) finds it, checked against the decoders in ResourceFactoryLimitsTest.
 */
final class JpegFrameReaderTest extends TestCase
{
    /**
     * @dataProvider getFilesData
     *
     * @param array{int, int}|null $size
     */
    public function testSizeShouldBeReadAsLibjpegReadsIt(string $content, ?array $size): void
    {
        Assert::same($size, $this->read($content));
    }

    public function getFilesData(): array
    {
        $images = new TestImages();
        $sof = static fn (int $marker, int $width, int $height): string => "\xFF" . chr($marker) . pack('n', 17) . "\x08" . pack('nn', $height, $width) . "\x03" . str_repeat("\x01\x11\x00", 3);
        $jpeg = static fn (string $body): string => "\xFF\xD8" . $body . "\xFF\xD9";

        $data = [
            'baseline' => [$images->jpegHeader(300, 200), [300, 200]],
            'complete image' => [$images->image('jpeg', 64, 48), [64, 48]],
            'frame behind "FF 00"' => [$images->jpegWithOtherFrameForPhp(12000, 200), [12000, 200]],
            'frame in APP1 is skipped' => [$images->jpegWithFrameInApp1(100, 100, 20000, 20000), [100, 100]],
            'fill bytes before a marker' => [$jpeg("\xFF\xFF\xFF" . substr($sof(0xC0, 10, 20), 1)), [10, 20]],
            'bytes before the first marker' => [$jpeg("\x00\x00\x12\x34" . $sof(0xC0, 10, 20)), [10, 20]],
            'RST and TEM have no length' => [$jpeg("\xFF\xD0\xFF\x01" . $sof(0xC0, 10, 20)), [10, 20]],
            'frame with a zero height (DNL)' => [$jpeg($sof(0xC0, 10, 0)), [10, 0]],
            'SOS before the frame' => [$jpeg("\xFF\xDA\x00\x02" . $sof(0xC0, 10, 20)), null],
            'EOI before the frame' => ["\xFF\xD8\xFF\xD9" . $sof(0xC0, 10, 20), null],
            'second SOI' => [$jpeg("\xFF\xD8" . $sof(0xC0, 10, 20)), null],
            'truncated in a segment' => ["\xFF\xD8\xFF\xE0\x00\x10JFIF", null],
            'truncated in the frame header' => [substr($images->jpegHeader(300, 200), 0, 27), null],
            'not a JPEG' => [$images->image('png'), null],
            'marker after fill bytes across the buffer' => [$jpeg("\xFF\xFE\x00\x02" . str_repeat("\x00", 65531) . str_repeat("\xFF", 70000) . substr($sof(0xC0, 10, 20), 1)), [10, 20]],
            'DQT with a length below 2' => [$jpeg("\xFF\xDB\x00\x01" . $sof(0xC0, 10, 20)), null],
        ];

        # SOF0–SOF15 without DHT (C4), JPG (C8) and DAC (CC), which have a length and are skipped
        for ($marker = 0xC0; $marker <= 0xCF; $marker++) {
            $isFrame = 0xC4 !== $marker && 0xC8 !== $marker && 0xCC !== $marker;
            $data[sprintf('marker %X', $marker)] = [$jpeg($sof($marker, 30, 40) . $sof(0xC0, 10, 20)), $isFrame ? [30, 40] : [10, 20]];
        }

        # libjpeg skips no data of APPn, COM and DNL with a length below 2 and reads on
        foreach ([0xE0, 0xE1, 0xE2, 0xED, 0xEE, 0xEF, 0xFE, 0xDC] as $marker) {
            foreach ([0, 1] as $length) {
                $data[sprintf('marker %X with length %d', $marker, $length)] = [$jpeg("\xFF" . chr($marker) . pack('n', $length) . $sof(0xC0, 10, 20)), [10, 20]];
            }

            $data[sprintf('marker %X with length 2', $marker)] = [$jpeg("\xFF" . chr($marker) . pack('n', 2) . $sof(0xC0, 10, 20)), [10, 20]];
        }

        # data of a segment that ends with 0xFF at the end of the read buffer (64 KiB) is not a fill byte of the next marker:
        # the bytes behind it start without 0xFF and are skipped as libjpeg skips them
        foreach ([-1, 0, 1] as $shift) {
            $length = 65532 + $shift;
            $data[sprintf('segment data ending with FF at the buffer end %+d', $shift)] = [
                $jpeg("\xFF\xE1" . pack('n', $length) . str_repeat("\x00", $length - 3) . "\xFF" . substr($sof(0xC0, 16, 16), 1) . $sof(0xC0, 30, 40)),
                [30, 40],
            ];
        }

        return $data;
    }

    public function testFrameBehindMegabytesOfFillBytesShouldBeFoundQuicklyInLittleMemory(): void
    {
        $images = new TestImages();
        $filename = (string) tempnam(sys_get_temp_dir(), 'ImageStorageTest');
        file_put_contents($filename, "\xFF\xD8" . str_repeat("\xFF", 4_000_000) . substr($images->jpegHeader(300, 200), 3));
        memory_reset_peak_usage();
        $memory = memory_get_usage();
        # linear also without PCRE JIT (a quantified regular expression over the run of fill bytes is quadratic then);
        # the method runs in its own process (@testCase), a pattern compiled before keeps its JIT
        $jit = ini_set('pcre.jit', '0');
        $start = microtime(true);

        try {
            Assert::same([300, 200], JpegFrameReader::read($filename));
        } finally {
            unlink($filename);
            ini_set('pcre.jit', (string) $jit);
        }

        $elapsed = microtime(true) - $start;
        $used = memory_get_peak_usage() - $memory;

        # about 0.1 s, a quadratic search takes several seconds; a generous bound for shared CI runners
        Assert::true(3.0 > $elapsed, "Read in $elapsed s.");
        Assert::true(1_000_000 > $used, "Used $used B.");
    }

    public function testFrameBehindMegabytesOfOtherBytesShouldBeFoundQuickly(): void
    {
        $images = new TestImages();
        $content = "\xFF\xD8\xFF\xFE\x00\x02" . str_repeat("\x00", 8_000_000) . str_repeat("\xFF\x00", 4_000_000) . substr($images->jpegHeader(300, 200), 2);
        $start = microtime(true);

        Assert::same([300, 200], $this->read($content));
        $elapsed = microtime(true) - $start;

        # byte by byte it took seconds; a generous bound for shared CI runners
        Assert::true(1.0 > $elapsed, "Read in $elapsed s.");
    }

    /**
     * @return array{int, int}|null
     */
    private function read(string $content): ?array
    {
        $filename = (string) tempnam(sys_get_temp_dir(), 'ImageStorageTest');
        file_put_contents($filename, $content);

        try {
            return JpegFrameReader::read($filename);
        } finally {
            unlink($filename);
        }
    }
}

(new JpegFrameReaderTest())->run();
