<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Bridge\Nette\DI\Config;

use Nette\DI\Definitions\Statement;

/**
 * Null or an empty string means the default of ImageLimits.
 */
final class LimitsConfig
{
    public int|string|Statement|null $max_width = null;

    public int|string|Statement|null $max_height = null;

    public int|string|Statement|null $max_frames = null;

    public int|string|Statement|null $max_pixels = null;

    public ImagickLimitsConfig $imagick;
}
