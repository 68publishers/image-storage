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

    # values of the tests are between 31 and 36 MiB, a value under a cap of ImageMagick is tried next
    private const SENTINEL_CANDIDATES = [999_999, 7_777, 2];

    /** @var array<int, int> resource type => the sentinel value ImageMagick accepted */
    private array $sentinels = [];

    protected function setUp(): void
    {
        # the limits are global, every test starts with sentinel values;
        # ImageMagick can cap a value (a policy or a maximum of the version, e.g. the width to 32000), so the accepted value is the sentinel
        foreach (self::RESOURCES as $type) {
            Imagick::setResourceLimit($type, 999_999);
            $this->sentinels[$type] = $this->getResourceLimit($type);
        }
    }

    /**
     * @dataProvider getImagickDriversData
     */
    public function testImagickResourceLimitsShouldBeSetForImagickDrivers(string $driver): void
    {
        $expected = $this->getAcceptedLimits([
            Imagick::RESOURCETYPE_WIDTH => 31,
            Imagick::RESOURCETYPE_HEIGHT => 32,
            # ImageMagick rejects a list as long as the limit
            Imagick::RESOURCETYPE_LISTLENGTH => 34,
            Imagick::RESOURCETYPE_AREA => 34,
            Imagick::RESOURCETYPE_MEMORY => 35 * 1024 ** 2,
            Imagick::RESOURCETYPE_MAP => 35 * 1024 ** 2,
            Imagick::RESOURCETYPE_DISK => 36 * 1024 ** 2,
            Imagick::RESOURCETYPE_TIME => 37,
        ]);

        (new ImageManagerFactory($this->createLimits()))->create(['driver' => $driver]);

        $this->assertLimits($expected);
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
        $expected = $this->getAcceptedLimits([Imagick::RESOURCETYPE_WIDTH => 31, Imagick::RESOURCETYPE_TIME => 37]);

        # e.g. "driver: Intervention\Image\Imagick\Driver()" in the configuration
        (new ImageManagerFactory($this->createLimits()))->create(['driver' => new ImagickDriver()]);

        Assert::same($expected[Imagick::RESOURCETYPE_WIDTH], $this->getResourceLimit(Imagick::RESOURCETYPE_WIDTH));
        Assert::same($expected[Imagick::RESOURCETYPE_TIME], $this->getResourceLimit(Imagick::RESOURCETYPE_TIME));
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
        $expected = $this->getAcceptedLimits($expected);

        (new ImageManagerFactory(new ImageLimits(...$limits)))->create(['driver' => '68publishers.imagick']);

        $this->assertLimits($expected);
    }

    public function testMaxFramesShouldNotOverflow(): void
    {
        $expected = $this->getAcceptedLimits([Imagick::RESOURCETYPE_LISTLENGTH => PHP_INT_MAX]);

        # max_frames + 1 would be a float
        (new ImageManagerFactory(new ImageLimits(maxFrames: PHP_INT_MAX)))->create(['driver' => 'imagick']);

        Assert::same($expected[Imagick::RESOURCETYPE_LISTLENGTH], $this->getResourceLimit(Imagick::RESOURCETYPE_LISTLENGTH));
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

    /**
     * ImageMagick can cap a requested value (a policy or a maximum of the version), the expectation is the value it accepts.
     * The sentinels are restored afterwards.
     *
     * @param array<int, int> $requested resource type => value
     *
     * @return array<int, int>
     */
    private function getAcceptedLimits(array $requested): array
    {
        $accepted = [];

        foreach ($requested as $type => $value) {
            Imagick::setResourceLimit($type, $value);
            $accepted[$type] = $this->getResourceLimit($type);

            # a sentinel equal to the expected value would prove nothing, another one is chosen if ImageMagick caps both to the same value;
            # if the cap leaves no other value, the resource can not show whether the factory set it (the comparison passes either way)
            foreach (self::SENTINEL_CANDIDATES as $sentinel) {
                Imagick::setResourceLimit($type, $sentinel);
                $this->sentinels[$type] = $this->getResourceLimit($type);

                if ($this->sentinels[$type] !== $accepted[$type]) {
                    break;
                }
            }
        }

        return $accepted;
    }

    /**
     * @param array<int, int> $expected resource type => value, other resources keep the sentinel
     */
    private function assertLimits(array $expected): void
    {
        foreach (self::RESOURCES as $type) {
            Assert::same($expected[$type] ?? $this->sentinels[$type], $this->getResourceLimit($type), "Resource $type");
        }
    }

    /**
     * An unlimited (or PHP_INT_MAX) resource is reported as a float of 2^63, a cast to int would overflow.
     */
    private function getResourceLimit(int $type): int
    {
        $limit = Imagick::getResourceLimit($type);

        return $limit >= PHP_INT_MAX ? PHP_INT_MAX : (int) $limit;
    }

    private function assertSentinels(): void
    {
        foreach (self::RESOURCES as $type) {
            Assert::same($this->sentinels[$type], $this->getResourceLimit($type), "Resource $type");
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
