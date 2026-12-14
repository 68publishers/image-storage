<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Resource;

use function fclose;
use function fopen;
use function fread;
use function min;
use function ord;
use function preg_match;
use function strlen;
use function substr;
use function unpack;
use const PREG_OFFSET_CAPTURE;

/**
 * Reads the size of a JPEG frame the way libjpeg finds it (jdmarker.c): after SOI, bytes up to the next 0xFF are skipped,
 * fill bytes 0xFF are skipped, "FF 00" is not a marker and is skipped as well, every other marker with a length is skipped
 * by its length (APPn, COM and DNL with a length below 2 have no data, libjpeg skips nothing), and the first SOFn before SOS
 * gives the size. getimagesize() reads some files differently (e.g. it takes
 * "FF 00" for a segment with a length), so the size checked by the limits could differ from the size decoded by GD or ImageMagick.
 *
 * @internal
 */
final class JpegFrameReader
{
    private const BUFFER_SIZE = 65536;

    /** @var resource|null */
    private $handle;

    private string $buffer = '';

    private int $offset = 0;

    /**
     * @return array{int, int}|null the width and the height of the first frame, null for a file that is not a JPEG or has no frame
     */
    public static function read(string $filename): ?array
    {
        $handle = @fopen($filename, 'rb');

        if (false === $handle) {
            return null;
        }

        try {
            return (new self($handle))->readFrameSize();
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     */
    private function __construct($handle)
    {
        $this->handle = $handle;
    }

    /**
     * @return array{int, int}|null
     */
    private function readFrameSize(): ?array
    {
        if ("\xFF\xD8" !== $this->readBytes(2)) {
            return null;
        }

        while (null !== ($marker = $this->nextMarker())) {
            # SOF0–SOF15 without DHT (C4), JPG (C8) and DAC (CC)
            if (0xC0 <= $marker && 0xCF >= $marker && 0xC4 !== $marker && 0xC8 !== $marker && 0xCC !== $marker) {
                $segment = $this->readBytes(7);

                if (7 !== strlen($segment)) {
                    return null;
                }

                # length (2), precision (1), height (2), width (2)
                $size = unpack('nheight/nwidth', substr($segment, 3, 4));

                return false === $size ? null : [$size['width'], $size['height']];
            }

            # SOS (the frame must come before the scan), EOI, another SOI
            if (0xDA === $marker || 0xD9 === $marker || 0xD8 === $marker) {
                return null;
            }

            # RSTn and TEM have no length
            if ((0xD0 <= $marker && 0xD7 >= $marker) || 0x01 === $marker) {
                continue;
            }

            $length = $this->readBytes(2);

            if (2 !== strlen($length)) {
                return null;
            }

            $length = (ord($length[0]) << 8) | ord($length[1]);

            # the length includes its two bytes; libjpeg skips the rest of APPn, COM and DNL (skip_variable(), get_interesting_appn()),
            # a shorter length has no data, and refuses another marker with a shorter length
            if (2 > $length) {
                if ((0xE0 <= $marker && 0xEF >= $marker) || 0xFE === $marker || 0xDC === $marker) {
                    continue;
                }

                return null;
            }

            if (!$this->skip($length - 2)) {
                return null;
            }
        }

        return null;
    }

    /**
     * The next marker is searched for in the whole buffer at once (a file can have megabytes of other bytes or of stuffed zeros
     * before it). The pattern has no quantifier: a run of fill bytes is matched by its last byte, in linear time also without
     * PCRE JIT (a quantified run is quadratic then).
     *
     * @phpstan-impure
     */
    private function nextMarker(): ?int
    {
        while (true) {
            $length = strlen($this->buffer);

            # a fill byte 0xFF (the last of a run), then the marker; "FF 00" is a stuffed zero, not a marker
            $found = preg_match('/\xFF[^\x00\xFF]/', $this->buffer, $matches, PREG_OFFSET_CAPTURE, $this->offset);

            if (1 === $found) {
                $this->offset = $matches[0][1] + 2;

                return ord($this->buffer[$matches[0][1] + 1]);
            }

            # an error of PCRE, the file is not read further
            if (false === $found) {
                return null;
            }

            # a marker can continue in the next buffer after a fill byte at the end of this one; one byte is enough
            # (any number of fill bytes may precede a marker), and only a byte not read yet (the end of skipped data is not a fill byte)
            $fillByte = $this->offset < $length && "\xFF" === $this->buffer[-1] ? "\xFF" : '';

            if (!$this->fill()) {
                return null;
            }

            $this->buffer = $fillByte . $this->buffer;
        }
    }

    /**
     * @phpstan-impure
     */
    private function readBytes(int $length): string
    {
        $bytes = '';

        while (0 < $length) {
            if ($this->offset >= strlen($this->buffer) && !$this->fill()) {
                break;
            }

            $chunk = substr($this->buffer, $this->offset, $length);
            $this->offset += strlen($chunk);
            $length -= strlen($chunk);
            $bytes .= $chunk;
        }

        return $bytes;
    }

    /**
     * @phpstan-impure
     */
    private function skip(int $length): bool
    {
        while (0 < $length) {
            if ($this->offset >= strlen($this->buffer) && !$this->fill()) {
                return false;
            }

            $skipped = min($length, strlen($this->buffer) - $this->offset);
            $this->offset += $skipped;
            $length -= $skipped;
        }

        return true;
    }

    private function fill(): bool
    {
        if (null === $this->handle) {
            return false;
        }

        $data = fread($this->handle, self::BUFFER_SIZE);

        if (false === $data || '' === $data) {
            $this->handle = null;

            return false;
        }

        $this->buffer = $data;
        $this->offset = 0;

        return true;
    }
}
