<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\Exception;

use SixtyEightPublishers\FileStorage\Exception\FilesystemException;
use SixtyEightPublishers\ImageStorage\Exception\ImageLimitExceededException;
use Tester\Assert;
use Tester\TestCase;

require __DIR__ . '/../bootstrap.php';

final class ImageLimitExceededExceptionTest extends TestCase
{
    public function testExceptionShouldBeCreated(): void
    {
        $exception = new ImageLimitExceededException('test/image.png', ImageLimitExceededException::LIMIT_WIDTH, 5001, 5000);

        Assert::type(FilesystemException::class, $exception);
        Assert::same('Image "test/image.png" exceeds the limit max_width, 5001 is greater than 5000.', $exception->getMessage());
        Assert::same(['test/image.png', 'max_width', 5001, 5000], [$exception->getLocation(), $exception->getLimit(), $exception->getActual(), $exception->getAllowed()]);
    }

    /**
     * @dataProvider getFloatsData
     */
    public function testProductOverPhpIntMaxShouldBeReported(float $actual, int $expected): void
    {
        # e.g. 4294967295 × 4294967295 px
        $exception = new ImageLimitExceededException('test/image.tiff', ImageLimitExceededException::LIMIT_PIXELS, $actual, 1000);

        Assert::same($expected, $exception->getActual());
    }

    public function getFloatsData(): array
    {
        return [
            [4294967295.0 * 4294967295.0, PHP_INT_MAX],
            [(float) PHP_INT_MAX, PHP_INT_MAX],
            [1500.0, 1500],
        ];
    }
}

(new ImageLimitExceededExceptionTest())->run();
