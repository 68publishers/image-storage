<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Exception;

use SixtyEightPublishers\FileStorage\Exception\FilesystemException;
use function sprintf;

/**
 * An image (by its signature) whose size PHP can't read from its header, so the limits can't be checked before it is decoded.
 * Extends the exception thrown for images that can not be decoded, so existing catch blocks keep working.
 */
final class UnreadableImageSizeException extends FilesystemException implements ExceptionInterface
{
    public function __construct(
        private readonly string $location,
    ) {
        parent::__construct(sprintf(
            'Unable to read the size of the image "%s" from its header, the image limits can not be checked.',
            $location,
        ));
    }

    public function getLocation(): string
    {
        return $this->location;
    }
}
