<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image;

use ImagickException;
use function in_array;
use function str_contains;

final class ImagickErrors
{
    # ImageMagick exception types ResourceLimit (warning, error, fatal) and Cache (warning, error, fatal)
    private const RESOURCE_ERRORS = [300, 400, 700, 345, 445, 745];

    private const RESOURCE_LIMIT_ERROR = 400;

    /**
     * Exhausted ImageMagick resources (memory, disk, time) depend on the load, not on the image.
     */
    public function isResourceError(ImagickException $e): bool
    {
        return in_array($e->getCode(), self::RESOURCE_ERRORS, true);
    }

    public function isListLengthExceeded(ImagickException $e): bool
    {
        return self::RESOURCE_LIMIT_ERROR === $e->getCode() && str_contains($e->getMessage(), 'list length');
    }
}
