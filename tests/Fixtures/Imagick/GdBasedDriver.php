<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\Fixtures\Imagick;

use Intervention\Image\Gd\Driver;

/**
 * A GD driver in a namespace ending with "Imagick", the namespace must not decide the driver.
 */
final class GdBasedDriver extends Driver
{
    public function __construct()
    {
        # no GD extension needed in the tests
    }
}
