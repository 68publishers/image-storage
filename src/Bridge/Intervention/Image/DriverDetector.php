<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image;

use Intervention\Image\ImageManager;
use Intervention\Image\Imagick\Driver as ImagickDriver;
use function is_string;
use function strcasecmp;

/**
 * The image manager uses ImageMagick: the "imagick" driver name or an Imagick driver object, also wrapped in DriverProxy (e.g. "68publishers.imagick").
 */
final class DriverDetector
{
    public function isImagick(ImageManager $imageManager): bool
    {
        $driver = $imageManager->config['driver'] ?? null;

        if (is_string($driver)) {
            return 0 === strcasecmp($driver, 'imagick');
        }

        while ($driver instanceof DriverProxy) {
            $driver = $driver->getDriver();
        }

        return $driver instanceof ImagickDriver;
    }
}
