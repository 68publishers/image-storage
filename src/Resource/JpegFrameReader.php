<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Resource;

use function fclose;
use function fopen;
use function fread;
use function ord;
use function strlen;
use function substr;
use function unpack;

/**
 * Reads the size of a JPEG frame the way libjpeg finds it (jdmarker.c): after SOI, bytes up to the next 0xFF are skipped,
 * fill bytes 0xFF are skipped, "FF 00" is not a marker and is skipped as well, every other marker with a length is skipped
 * by its length, and the first SOFn before SOS gives the size. getimagesize() reads some files differently (e.g. it takes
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

            # the length includes its two bytes, libjpeg refuses a shorter one
            if (2 > $length || !$this->skip($length - 2)) {
                return null;
            }
        }

        return null;
    }

    /**
     * @phpstan-impure
     */
    private function nextMarker(): ?int
    {
        while (true) {
            do {
                $byte = $this->readByte();

                if (null === $byte) {
                    return null;
                }
            } while (0xFF !== $byte);

            do {
                $byte = $this->readByte();

                if (null === $byte) {
                    return null;
                }
            } while (0xFF === $byte);

            # "FF 00" is a stuffed zero, not a marker
            if (0x00 !== $byte) {
                return $byte;
            }
        }
    }

    /**
     * @phpstan-impure
     */
    private function readByte(): ?int
    {
        $byte = $this->readBytes(1);

        return '' === $byte ? null : ord($byte);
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
        return strlen($this->readBytes($length)) === $length;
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
