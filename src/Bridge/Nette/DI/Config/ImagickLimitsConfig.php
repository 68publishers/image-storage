<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Bridge\Nette\DI\Config;

use Nette\DI\Definitions\Statement;

/**
 * Null or an empty string means the default of ImageLimits.
 */
final class ImagickLimitsConfig
{
    public int|string|Statement|null $memory = null;

    public int|string|Statement|null $disk = null;

    public int|string|Statement|null $time = null;
}
