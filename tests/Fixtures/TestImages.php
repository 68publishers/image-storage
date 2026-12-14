<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\Fixtures;

use Imagick;
use function array_map;
use function chr;
use function crc32;
use function pack;
use function str_repeat;
use function strlen;
use function substr;

/**
 * Small test images generated in the tests, so no big binaries are committed.
 */
final class TestImages
{
    /**
     * A GIF with a single 1×1 frame on a logical screen of the given size (decoders allocate the whole screen).
     */
    public function gifWithLogicalScreen(int $width, int $height): string
    {
        return 'GIF89a' . pack('vv', $width, $height) . "\x00\x00\x00" . $this->gifFrame() . "\x3B";
    }

    public function animatedGif(int $frames, int $width = 1, int $height = 1): string
    {
        # a global color table with 2 colors
        return 'GIF89a' . pack('vv', $width, $height) . "\x80\x00\x00" . "\x00\x00\x00\xFF\xFF\xFF"
            . str_repeat("\x21\xF9\x04\x00\x00\x00\x00\x00" . $this->gifFrame(), $frames)
            . "\x3B";
    }

    /**
     * Only the signature and the IHDR chunk, enough for getimagesize().
     */
    public function pngHeader(int $width, int $height): string
    {
        $ihdr = 'IHDR' . pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0);

        return "\x89PNG\r\n\x1A\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr));
    }

    /**
     * A GIF whose logical screen (read by getimagesize()) is smaller than its frames (decoded by ImageMagick in their own size).
     */
    public function gifWithFramesBiggerThanScreen(int $frames, int $frameWidth, int $frameHeight): string
    {
        # the ImageMagick resource limits of the process could be lower
        $resourceTypes = [Imagick::RESOURCETYPE_WIDTH, Imagick::RESOURCETYPE_HEIGHT, Imagick::RESOURCETYPE_AREA, Imagick::RESOURCETYPE_LISTLENGTH];
        $savedLimits = array_map(static fn (int $type): float|int => Imagick::getResourceLimit($type), $resourceTypes);

        foreach ($resourceTypes as $type) {
            Imagick::setResourceLimit($type, PHP_INT_MAX);
        }

        try {
            $gif = new Imagick();

            for ($i = 0; $i < $frames; $i++) {
                $frame = new Imagick();
                $frame->newImage($frameWidth, $frameHeight, 'white', 'gif');
                $gif->addImage($frame);
            }

            $content = $gif->getImagesBlob();
        } finally {
            foreach ($resourceTypes as $i => $type) {
                # an unlimited resource is reported as a float of 2^63, a cast to int would overflow
                Imagick::setResourceLimit($type, $savedLimits[$i] >= PHP_INT_MAX ? PHP_INT_MAX : (int) $savedLimits[$i]);
            }
        }

        # the logical screen descriptor follows the 6 B signature
        return substr($content, 0, 6) . pack('vv', 1, 1) . substr($content, 10);
    }

    /**
     * Only the header and the first IFD with the width and height, enough for getimagesize().
     */
    public function tiffHeader(int $width, int $height): string
    {
        return "II*\x00" . pack('V', 8) . pack('v', 2)
            . pack('vvVV', 256, 4, 1, $width)
            . pack('vvVV', 257, 4, 1, $height)
            . pack('V', 0);
    }

    /**
     * Only SOI, APP0 and the frame header (SOF0) of the given size, enough for getimagesize() and the frame reader.
     */
    public function jpegHeader(int $width, int $height): string
    {
        return "\xFF\xD8" . $this->jpegApp0() . $this->jpegSof($width, $height) . "\xFF\xD9";
    }

    /**
     * A JPEG whose header getimagesize() reads as 8×8: "FF 00" after SOI is a segment with a length for PHP (it skips the real
     * headers in it), a stuffed zero for libjpeg (it reads the real frame of the given size). A frame header of 8×8 follows.
     */
    public function jpegWithOtherFrameForPhp(int $width, int $height): string
    {
        $real = $this->jpegApp0() . $this->jpegSof($width, $height) . "\xFF\xD9";

        return "\xFF\xD8\xFF\x00" . pack('n', strlen($real) + 2) . $real . $this->jpegSof(8, 8) . "\xFF\xD9";
    }

    /**
     * A JPEG with a frame header of another size inside APP1 (like a thumbnail in EXIF): only the frame after it counts.
     */
    public function jpegWithFrameInApp1(int $width, int $height, int $app1Width, int $app1Height): string
    {
        $app1 = 'Exif' . "\x00\x00" . $this->jpegSof($app1Width, $app1Height);

        return "\xFF\xD8\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . $this->jpegSof($width, $height) . "\xFF\xD9";
    }

    /**
     * The same as jpegWithOtherFrameForPhp(), with a segment of the given marker and a length below 2 in front of the real headers:
     * libjpeg skips no data of APPn, COM or DNL with such a length and reads on.
     */
    public function jpegWithOtherFrameForPhpBehindEmptySegment(int $width, int $height, int $marker = 0xE0, int $length = 0): string
    {
        $real = "\xFF" . chr($marker) . pack('n', $length) . $this->jpegApp0() . $this->jpegSof($width, $height) . "\xFF\xD9";

        return "\xFF\xD8\xFF\x00" . pack('n', strlen($real) + 2) . $real . $this->jpegSof(8, 8) . "\xFF\xD9";
    }

    /**
     * The same as jpegWithOtherFrameForPhp() behind an APP1 whose data ends with 0xFF at 64 KiB (the end of a read buffer)
     * and is followed by a frame header of 16×16 without its 0xFF: libjpeg skips these bytes, they are not a marker.
     */
    public function jpegWithOtherFrameForPhpBehindBufferEnd(int $width, int $height): string
    {
        $app1 = "\xFF\xE1" . pack('n', 65532) . str_repeat("\x00", 65529) . "\xFF";

        return "\xFF\xD8" . $app1 . substr($this->jpegSof(16, 16), 1) . substr($this->jpegWithOtherFrameForPhp($width, $height), 2);
    }

    /**
     * A complete image encoded by ImageMagick, e.g. jpeg, png, gif, webp.
     */
    public function image(string $format, int $width = 64, int $height = 48): string
    {
        $imagick = new Imagick();
        $imagick->newImage($width, $height, 'white', $format);

        return $imagick->getImageBlob();
    }

    /**
     * A complete JPEG with the given bytes at the start of an APP1 segment (ImageMagick detects some formats by bytes at an offset).
     */
    public function jpegWithApp1(string $app1, int $width = 64, int $height = 48): string
    {
        return "\xFF\xD8\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($this->image('jpeg', $width, $height), 2);
    }

    /**
     * Only the file header and the info header of a BMP, enough for getimagesize().
     */
    public function bmpHeader(int $width, int $height): string
    {
        return 'BM' . pack('VvvV', 54, 0, 0, 54) . pack('VVVvvVVVVVV', 40, $width, $height, 1, 24, 0, 0, 0, 0, 0, 0);
    }

    /**
     * The PNG signature followed by bytes getimagesize() can't read.
     */
    public function pngWithUnreadableHeader(): string
    {
        return "\x89PNG\r\n\x1A\n" . str_repeat("\x00", 8);
    }

    private function jpegApp0(): string
    {
        return "\xFF\xE0" . pack('n', 16) . "JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00";
    }

    private function jpegSof(int $width, int $height): string
    {
        # baseline, 8 bits, 3 components
        return "\xFF\xC0" . pack('n', 17) . "\x08" . pack('nn', $height, $width) . "\x03\x01\x22\x00\x02\x11\x01\x03\x11\x01";
    }

    private function gifFrame(): string
    {
        # an image descriptor of a 1×1 frame and its LZW data
        return "\x2C" . pack('vvvv', 0, 0, 1, 1) . "\x00" . "\x02\x02\x44\x01\x00";
    }
}
