<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Exception;

use SixtyEightPublishers\FileStorage\Exception\FilesystemException;
use function sprintf;

/**
 * Extends the exception thrown for images that can not be decoded, so existing catch blocks keep working.
 */
final class ImageLimitExceededException extends FilesystemException implements ExceptionInterface
{
    public const LIMIT_WIDTH = 'max_width';
    public const LIMIT_HEIGHT = 'max_height';
    public const LIMIT_FRAMES = 'max_frames';
    public const LIMIT_PIXELS = 'max_pixels';

    private readonly int $actual;

    /**
     * @param int|float $actual a product of dimensions can exceed PHP_INT_MAX, it is reported as PHP_INT_MAX then
     */
    public function __construct(
        private readonly string $location,
        private readonly string $limit,
        int|float $actual,
        private readonly int $allowed,
    ) {
        $this->actual = $actual >= PHP_INT_MAX ? PHP_INT_MAX : (int) $actual;

        parent::__construct(sprintf(
            'Image "%s" exceeds the limit %s, %d is greater than %d.',
            $location,
            $limit,
            $this->actual,
            $allowed,
        ));
    }

    public function getLocation(): string
    {
        return $this->location;
    }

    /**
     * One of the constants LIMIT_*.
     */
    public function getLimit(): string
    {
        return $this->limit;
    }

    public function getActual(): int
    {
        return $this->actual;
    }

    public function getAllowed(): int
    {
        return $this->allowed;
    }
}
