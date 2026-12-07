<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Config;

use SixtyEightPublishers\ImageStorage\Exception\InvalidArgumentException;
use function filter_var;
use function intdiv;
use function is_int;
use function is_string;
use function preg_match;
use function sprintf;
use function strtoupper;
use function trim;

/**
 * Limits of source images and of ImageMagick resources. Values may be strings, e.g. from ENV variables.
 * A limit that is not set (null) is not checked and the ImageMagick resource limit keeps its default, the same as without limits.
 */
final class ImageLimits
{
    # ImageMagick 7 (Q16 HDRI) keeps up to 4 channels × 4 B per pixel, resizing and encoding (e.g. to JPEG) need more copies
    private const DEFAULT_DISK_BYTES_PER_PIXEL = 64;

    public readonly ?int $maxWidth;

    public readonly ?int $maxHeight;

    public readonly ?int $maxFrames;

    /** frames × width × height */
    public readonly ?int $maxPixels;

    /** bytes */
    public readonly ?int $imagickMemory;

    /** bytes */
    public readonly ?int $imagickDisk;

    /** seconds */
    public readonly ?int $imagickTime;

    /**
     * Sizes are bytes or a number with a binary suffix K, M, G, T (also KB, KiB etc., always 1024-based).
     * Null or an empty string (e.g. an empty ENV variable) means "not set".
     * If only max pixels are set, the disk limit is 64 B × max pixels, so an image within the limits can be processed when the pixel cache does not fit into the memory.
     */
    public function __construct(
        int|string|null $maxWidth = null,
        int|string|null $maxHeight = null,
        int|string|null $maxFrames = null,
        int|string|null $maxPixels = null,
        int|string|null $imagickMemory = null,
        int|string|null $imagickDisk = null,
        int|string|null $imagickTime = null,
    ) {
        $this->maxWidth = $this->toInt($maxWidth, 'max_width');
        $this->maxHeight = $this->toInt($maxHeight, 'max_height');
        $this->maxFrames = $this->toInt($maxFrames, 'max_frames');
        $this->maxPixels = $this->toInt($maxPixels, 'max_pixels');
        $this->imagickMemory = $this->toBytes($imagickMemory, 'imagick.memory');
        $this->imagickDisk = $this->toBytes($imagickDisk, 'imagick.disk')
            ?? (null !== $this->maxPixels ? $this->multiplySaturated($this->maxPixels, self::DEFAULT_DISK_BYTES_PER_PIXEL) : null);
        $this->imagickTime = $this->toInt($imagickTime, 'imagick.time');
    }

    /**
     * The ImageMagick list length limit for max_frames: ImageMagick rejects a list as long as the limit, so max_frames + 1 (saturated).
     */
    public function getListLengthLimit(): ?int
    {
        if (null === $this->maxFrames) {
            return null;
        }

        return PHP_INT_MAX > $this->maxFrames ? $this->maxFrames + 1 : PHP_INT_MAX;
    }

    private function multiplySaturated(int $value, int $multiplier): int
    {
        return intdiv(PHP_INT_MAX, $multiplier) < $value ? PHP_INT_MAX : $value * $multiplier;
    }

    private function isEmpty(int|string|null $value): bool
    {
        return null === $value || (is_string($value) && '' === trim($value));
    }

    private function toInt(int|string|null $value, string $name): ?int
    {
        if ($this->isEmpty($value)) {
            return null;
        }

        $int = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if (false === $int) {
            throw new InvalidArgumentException(sprintf(
                'The image limit %s must be a positive integer, "%s" given.',
                $name,
                $value,
            ));
        }

        return $int;
    }

    private function toBytes(int|string|null $value, string $name): ?int
    {
        if (null === $value || is_int($value) || !preg_match('/^\s*(\d+)\s*([KMGT])?(?:i?B)?\s*$/i', $value, $matches)) {
            return $this->toInt($value, $name);
        }

        $exponent = match (strtoupper($matches[2] ?? '')) {
            'K' => 1,
            'M' => 2,
            'G' => 3,
            'T' => 4,
            default => 0,
        };

        return $this->toInt((string) ((int) $matches[1] * 1024 ** $exponent), $name);
    }
}
