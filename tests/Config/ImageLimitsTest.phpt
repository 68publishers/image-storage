<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\Config;

use SixtyEightPublishers\ImageStorage\Config\ImageLimits;
use SixtyEightPublishers\ImageStorage\Exception\InvalidArgumentException;
use Tester\Assert;
use Tester\TestCase;

require __DIR__ . '/../bootstrap.php';

final class ImageLimitsTest extends TestCase
{
    public function testNoLimitsShouldBeSetByDefault(): void
    {
        # the same as without limits (2.0)
        $limits = new ImageLimits();

        Assert::null($limits->maxWidth);
        Assert::null($limits->maxHeight);
        Assert::null($limits->maxFrames);
        Assert::null($limits->maxPixels);
        Assert::null($limits->imagickMemory);
        Assert::null($limits->imagickDisk);
        Assert::null($limits->imagickTime);
    }

    public function testStringsShouldBeConverted(): void
    {
        # e.g. values of ENV variables
        $limits = new ImageLimits(
            maxWidth: '100',
            maxHeight: ' 200 ',
            maxFrames: '1',
            maxPixels: '400',
            imagickMemory: '64M',
            imagickDisk: '2048',
            imagickTime: '5',
        );

        Assert::same(100, $limits->maxWidth);
        Assert::same(200, $limits->maxHeight);
        Assert::same(1, $limits->maxFrames);
        Assert::same(400, $limits->maxPixels);
        Assert::same(64 * 1024 ** 2, $limits->imagickMemory);
        Assert::same(2048, $limits->imagickDisk);
        Assert::same(5, $limits->imagickTime);
    }

    /**
     * @dataProvider getEmptyValuesData
     */
    public function testEmptyValuesShouldMeanNotSet(?string $empty): void
    {
        # e.g. ENV variables left empty
        $limits = new ImageLimits($empty, $empty, $empty, $empty, $empty, $empty, $empty);

        Assert::equal(new ImageLimits(), $limits);
        Assert::null($limits->imagickTime);
        Assert::null($limits->imagickDisk);
    }

    public function getEmptyValuesData(): array
    {
        return [[null], [''], ['  ']];
    }

    public function testEmptyDiskShouldBeDerivedFromConfiguredMaxPixels(): void
    {
        Assert::same(6400, (new ImageLimits(maxPixels: '100', imagickDisk: ''))->imagickDisk);
    }

    public function testDerivedDiskShouldNotOverflow(): void
    {
        $maxSafePixels = intdiv(PHP_INT_MAX, 64);

        Assert::same($maxSafePixels * 64, (new ImageLimits(maxPixels: $maxSafePixels))->imagickDisk);
        # 64 × max_pixels would be a float
        Assert::same(PHP_INT_MAX, (new ImageLimits(maxPixels: $maxSafePixels + 1))->imagickDisk);
        Assert::same(PHP_INT_MAX, (new ImageLimits(maxPixels: PHP_INT_MAX))->imagickDisk);
        # an explicit disk limit is kept
        Assert::same(1024, (new ImageLimits(maxPixels: PHP_INT_MAX, imagickDisk: '1K'))->imagickDisk);
    }

    public function testListLengthLimitShouldBeMaxFramesPlusOne(): void
    {
        Assert::null((new ImageLimits())->getListLengthLimit());
        Assert::same(101, (new ImageLimits(maxFrames: 100))->getListLengthLimit());
        Assert::same(PHP_INT_MAX, (new ImageLimits(maxFrames: PHP_INT_MAX - 1))->getListLengthLimit());
        # saturated, not a float
        Assert::same(PHP_INT_MAX, (new ImageLimits(maxFrames: PHP_INT_MAX))->getListLengthLimit());
    }

    public function testDefaultDiskShouldBeDerivedFromMaxPixels(): void
    {
        Assert::same(6400, (new ImageLimits(maxPixels: '100'))->imagickDisk);
        Assert::same(1024, (new ImageLimits(maxPixels: '100', imagickDisk: '1K'))->imagickDisk);
        Assert::same(1024, (new ImageLimits(imagickDisk: '1K'))->imagickDisk);
        # other limits do not derive the disk limit
        Assert::null((new ImageLimits(maxWidth: 10, maxHeight: 10, maxFrames: 1, imagickMemory: '1M', imagickTime: 1))->imagickDisk);
    }

    /**
     * @dataProvider getSizesData
     */
    public function testSizesShouldBeConverted(int|string $size, int $bytes): void
    {
        Assert::same($bytes, (new ImageLimits(imagickMemory: $size))->imagickMemory);
    }

    public function getSizesData(): array
    {
        return [
            [1024, 1024],
            ['1024', 1024],
            ['1B', 1],
            ['2K', 2048],
            ['2KB', 2048],
            ['2KiB', 2048],
            ['256MiB', 268435456],
            ['256mb', 268435456],
            ['1 GiB', 1073741824],
            ['1G', 1073741824],
            ['1T', 1099511627776],
        ];
    }

    /**
     * @dataProvider getInvalidValuesData
     */
    public function testExceptionShouldBeThrownIfValueIsInvalid(array $arguments, string $message): void
    {
        Assert::exception(
            static fn () => new ImageLimits(...$arguments),
            InvalidArgumentException::class,
            $message,
        );
    }

    public function getInvalidValuesData(): array
    {
        return [
            [['maxWidth' => 0], 'The image limit max_width must be a positive integer, "0" given.'],
            [['maxHeight' => -1], 'The image limit max_height must be a positive integer, "-1" given.'],
            [['maxFrames' => 'abc'], 'The image limit max_frames must be a positive integer, "abc" given.'],
            [['maxPixels' => '1.5'], 'The image limit max_pixels must be a positive integer, "1.5" given.'],
            [['imagickMemory' => '256 apples'], 'The image limit imagick.memory must be a positive integer, "256 apples" given.'],
            [['imagickDisk' => '0G'], 'The image limit imagick.disk must be a positive integer, "0" given.'],
            [['imagickTime' => '0'], 'The image limit imagick.time must be a positive integer, "0" given.'],
        ];
    }
}

(new ImageLimitsTest())->run();
