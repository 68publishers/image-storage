<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\Bridge\Intervention\Image\ImageManager;

use Imagick;
use Intervention\Image\Imagick\Driver as ImagickDriver;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\ImageManager\ImageManagerFactory;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\Imagick\Driver as SixtyEightPublishersImagickDriver;
use SixtyEightPublishers\ImageStorage\Config\ImageLimits;
use Tester\Assert;
use Tester\TestCase;

require __DIR__ . '/../../../../bootstrap.php';

final class ImageManagerFactoryTest extends TestCase
{
    private const RESOURCES = [
        Imagick::RESOURCETYPE_AREA,
        Imagick::RESOURCETYPE_MEMORY,
        Imagick::RESOURCETYPE_MAP,
        Imagick::RESOURCETYPE_DISK,
        Imagick::RESOURCETYPE_TIME,
        Imagick::RESOURCETYPE_WIDTH,
        Imagick::RESOURCETYPE_HEIGHT,
        Imagick::RESOURCETYPE_LISTLENGTH,
    ];

    protected function setUp(): void
    {
        # the limits are global, every test starts with the same sentinel values
        foreach (self::RESOURCES as $type) {
            Imagick::setResourceLimit($type, 999_999);
        }
    }

    /**
     * @dataProvider getImagickDriversData
     */
    public function testImagickResourceLimitsShouldBeSetForImagickDrivers(string $driver): void
    {
        $factory = new ImageManagerFactory($this->createLimits());
        $factory->create(['driver' => $driver]);

        Assert::same(31, (int) Imagick::getResourceLimit(Imagick::RESOURCETYPE_WIDTH));
        Assert::same(32, (int) Imagick::getResourceLimit(Imagick::RESOURCETYPE_HEIGHT));
        # ImageMagick rejects a list as long as the limit
        Assert::same(34, (int) Imagick::getResourceLimit(Imagick::RESOURCETYPE_LISTLENGTH));
        Assert::same(34, (int) Imagick::getResourceLimit(Imagick::RESOURCETYPE_AREA));
        Assert::same(35 * 1024 ** 2, (int) Imagick::getResourceLimit(Imagick::RESOURCETYPE_MEMORY));
        Assert::same(35 * 1024 ** 2, (int) Imagick::getResourceLimit(Imagick::RESOURCETYPE_MAP));
        Assert::same(36 * 1024 ** 2, (int) Imagick::getResourceLimit(Imagick::RESOURCETYPE_DISK));
        Assert::same(37, (int) Imagick::getResourceLimit(Imagick::RESOURCETYPE_TIME));
    }

    public function getImagickDriversData(): array
    {
        return [
            ['imagick'],
            ['68publishers.imagick'],
        ];
    }

    public function testImagickResourceLimitsShouldBeSetForCustomImagickDriver(): void
    {
        # e.g. "driver: Intervention\Image\Imagick\Driver()" in the configuration
        (new ImageManagerFactory($this->createLimits()))->create(['driver' => new ImagickDriver()]);

        Assert::same(31, (int) Imagick::getResourceLimit(Imagick::RESOURCETYPE_WIDTH));
        Assert::same(37, (int) Imagick::getResourceLimit(Imagick::RESOURCETYPE_TIME));
    }

    public function testImagickResourceLimitsShouldNotBeSetForGdDriver(): void
    {
        $factory = new ImageManagerFactory($this->createLimits());
        $factory->create(['driver' => 'gd']);

        $this->assertSentinels();
    }

    public function testImagickResourceLimitsShouldNotBeSetWithoutLimits(): void
    {
        $factory = new ImageManagerFactory();
        $factory->create(['driver' => 'imagick']);

        $this->assertSentinels();
    }

    public function testImagickResourceLimitsShouldNotBeSetWithoutConfiguredLimits(): void
    {
        (new ImageManagerFactory(new ImageLimits()))->create(['driver' => 'imagick']);

        $this->assertSentinels();
    }

    /**
     * @dataProvider getSingleLimitsData
     *
     * @param array<int, int> $expected resource type => value, other resources keep the sentinel
     */
    public function testEachLimitShouldBeSetIndependently(array $limits, array $expected): void
    {
        (new ImageManagerFactory(new ImageLimits(...$limits)))->create(['driver' => '68publishers.imagick']);

        foreach (self::RESOURCES as $type) {
            Assert::same($expected[$type] ?? 999_999, (int) Imagick::getResourceLimit($type), "Resource $type");
        }
    }

    public function getSingleLimitsData(): array
    {
        return [
            'width' => [['maxWidth' => 31], [Imagick::RESOURCETYPE_WIDTH => 31]],
            'height' => [['maxHeight' => 32], [Imagick::RESOURCETYPE_HEIGHT => 32]],
            'frames' => [['maxFrames' => 33], [Imagick::RESOURCETYPE_LISTLENGTH => 34]],
            # the disk limit is derived from the pixels
            'pixels' => [['maxPixels' => 34], [Imagick::RESOURCETYPE_AREA => 34, Imagick::RESOURCETYPE_DISK => 34 * 64]],
            'memory' => [['imagickMemory' => '35MiB'], [Imagick::RESOURCETYPE_MEMORY => 35 * 1024 ** 2, Imagick::RESOURCETYPE_MAP => 35 * 1024 ** 2]],
            'disk' => [['imagickDisk' => '36MiB'], [Imagick::RESOURCETYPE_DISK => 36 * 1024 ** 2]],
            'time' => [['imagickTime' => 37], [Imagick::RESOURCETYPE_TIME => 37]],
        ];
    }

    public function test68publishersImagickDriverShouldBeCreated(): void
    {
        $manager = (new ImageManagerFactory())->create(['driver' => '68publishers.imagick']);

        Assert::type(SixtyEightPublishersImagickDriver::class, $manager->config['driver']);
    }

    private function assertSentinels(): void
    {
        foreach (self::RESOURCES as $type) {
            Assert::same(999_999, (int) Imagick::getResourceLimit($type), "Resource $type");
        }
    }

    private function createLimits(): ImageLimits
    {
        return new ImageLimits(
            maxWidth: 31,
            maxHeight: 32,
            maxFrames: 33,
            maxPixels: 34,
            imagickMemory: '35MiB',
            imagickDisk: '36MiB',
            imagickTime: 37,
        );
    }
}

(new ImageManagerFactoryTest())->run();
