<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\ImageManager;

use Imagick;
use Intervention\Image\ImageManager;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\DriverDetector;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\Imagick\Driver as SixtyEightPublishersImagickDriver;
use SixtyEightPublishers\ImageStorage\Bridge\Nette\DI\ImageStorageExtension;
use SixtyEightPublishers\ImageStorage\Config\ImageLimits;
use function defined;

final class ImageManagerFactory implements ImageManagerFactoryInterface
{
    public function __construct(
        private readonly ?ImageLimits $limits = null,
    ) {}

    public function create(array $config = []): ImageManager
    {
        if (ImageStorageExtension::DRIVER_68PUBLISHERS_IMAGICK === ($config['driver'] ?? null)) {
            $config['driver'] = new SixtyEightPublishersImagickDriver();
        }

        $imageManager = new ImageManager($config);

        # the same detection as for the frames in ResourceFactory, also for a custom Imagick driver
        if (null !== $this->limits && (new DriverDetector())->isImagick($imageManager)) {
            $this->setImagickResourceLimits($this->limits);
        }

        return $imageManager;
    }

    /**
     * The limits are global for the process, they are set before the first image is decoded.
     */
    private function setImagickResourceLimits(ImageLimits $limits): void
    {
        $resources = [
            Imagick::RESOURCETYPE_AREA => $limits->maxPixels,
            Imagick::RESOURCETYPE_MEMORY => $limits->imagickMemory,
            Imagick::RESOURCETYPE_MAP => $limits->imagickMemory,
            Imagick::RESOURCETYPE_DISK => $limits->imagickDisk,
            Imagick::RESOURCETYPE_TIME => $limits->imagickTime,
        ];

        # these resource types depend on the ImageMagick version the extension was compiled with
        if (defined('Imagick::RESOURCETYPE_WIDTH') && defined('Imagick::RESOURCETYPE_HEIGHT')) {
            $resources[Imagick::RESOURCETYPE_WIDTH] = $limits->maxWidth;
            $resources[Imagick::RESOURCETYPE_HEIGHT] = $limits->maxHeight;
        }

        if (defined('Imagick::RESOURCETYPE_LISTLENGTH')) {
            # ImageMagick rejects a list as long as the limit, so the allowed number of frames + 1
            $resources[Imagick::RESOURCETYPE_LISTLENGTH] = null !== $limits->maxFrames ? $limits->getListLengthLimit() : null;
        }

        foreach ($resources as $type => $limit) {
            # a limit that is not set keeps the ImageMagick default
            if (null !== $limit) {
                Imagick::setResourceLimit($type, $limit);
            }
        }
    }
}
