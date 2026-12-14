<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Exception;

use SixtyEightPublishers\FileStorage\Exception\FilesystemException;
use function sprintf;

/**
 * The content of an image is of a type that is not supported (SupportedType), whatever the extension of its path says.
 * Extends the exception thrown for images that can not be decoded, so existing catch blocks keep working.
 */
final class UnsupportedImageTypeException extends FilesystemException implements ExceptionInterface
{
    public function __construct(
        private readonly string $location,
        private readonly string $type,
    ) {
        parent::__construct(sprintf(
            'The image "%s" is of the unsupported type %s.',
            $location,
            $type,
        ));
    }

    public function getLocation(): string
    {
        return $this->location;
    }

    public function getType(): string
    {
        return $this->type;
    }
}
