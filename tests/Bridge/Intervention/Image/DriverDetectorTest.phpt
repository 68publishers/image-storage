<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\Bridge\Intervention\Image;

use Intervention\Image\ImageManager;
use Intervention\Image\Imagick\Driver as ImagickDriver;
use Mockery;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\CommandExecutorInterface;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\DriverDetector;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\DriverProxy;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\Imagick\Driver as SixtyEightPublishersImagickDriver;
use SixtyEightPublishers\ImageStorage\Tests\Fixtures\Imagick\GdBasedDriver;
use Tester\Assert;
use Tester\TestCase;

require __DIR__ . '/../../../bootstrap.php';

final class DriverDetectorTest extends TestCase
{
    /**
     * @dataProvider getDriversData
     */
    public function testImagickDriverShouldBeDetected(mixed $driver, bool $imagick): void
    {
        $imageManager = Mockery::mock(ImageManager::class);
        $imageManager->config = ['driver' => $driver];

        Assert::same($imagick, (new DriverDetector())->isImagick($imageManager));
    }

    public function getDriversData(): array
    {
        return [
            ['imagick', true],
            ['Imagick', true],
            ['gd', false],
            [new ImagickDriver(), true],
            [new SixtyEightPublishersImagickDriver(), true],
            [new DriverProxy(new ImagickDriver(), Mockery::mock(CommandExecutorInterface::class)), true],
            [new DriverProxy(new GdBasedDriver(), Mockery::mock(CommandExecutorInterface::class)), false],
            [new GdBasedDriver(), false],
            [null, false],
        ];
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }
}

(new DriverDetectorTest())->run();
