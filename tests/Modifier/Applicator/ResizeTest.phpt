<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\Modifier\Applicator;

use Closure;
use Intervention\Image\Constraint;
use Intervention\Image\Image;
use Intervention\Image\ImageManager;
use Mockery;
use Mockery\MockInterface;
use SixtyEightPublishers\FileStorage\Config\ConfigInterface;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\ImageManager\ImageManagerFactory;
use SixtyEightPublishers\ImageStorage\Config\ImageLimits;
use SixtyEightPublishers\ImageStorage\Exception\ImageLimitExceededException;
use SixtyEightPublishers\ImageStorage\Exception\ModifierException;
use SixtyEightPublishers\ImageStorage\Modifier\Applicator\Resize;
use SixtyEightPublishers\ImageStorage\Modifier\AspectRatio as AspectRatioModifier;
use SixtyEightPublishers\ImageStorage\Modifier\Collection\ModifierValues;
use SixtyEightPublishers\ImageStorage\Modifier\Fit as FitModifier;
use SixtyEightPublishers\ImageStorage\Modifier\Height as HeightModifier;
use SixtyEightPublishers\ImageStorage\Modifier\PixelDensity as PixelDensityModifier;
use SixtyEightPublishers\ImageStorage\Modifier\Width as WidthModifier;
use SixtyEightPublishers\ImageStorage\PathInfoInterface;
use SixtyEightPublishers\ImageStorage\Tests\Fixtures\TestImages;
use Tester\Assert;
use Tester\TestCase;

require __DIR__ . '/../../bootstrap.php';

final class ResizeTest extends TestCase
{
    public function testExceptionShouldBeThrownIfValuesContainAspectRatioButNotWidthAndHeight(): void
    {
        $image = Mockery::mock(Image::class);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $config = Mockery::mock(ConfigInterface::class);
        $modifierValues = $this->createModifierValues(null, null, $this->createAspectRatio(16, 9));

        $applicator = new Resize();

        Assert::exception(
            static fn () => iterator_to_array($applicator->apply($image, $pathInfo, $modifierValues, $config)),
            ModifierException::class,
            'The only one dimension (width or height) must be defined if an aspect ratio is used. Passed values: w=null, h=null, ar=16x9.',
        );
    }

    public function testExceptionShouldBeThrownIfValuesContainAspectRatioButAndWidthAndHeight(): void
    {
        $image = Mockery::mock(Image::class);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $config = Mockery::mock(ConfigInterface::class);
        $modifierValues = $this->createModifierValues(100, 200, $this->createAspectRatio(16, 9));

        $applicator = new Resize();

        Assert::exception(
            static fn () => iterator_to_array($applicator->apply($image, $pathInfo, $modifierValues, $config)),
            ModifierException::class,
            'The only one dimension (width or height) must be defined if an aspect ratio is used. Passed values: w=100, h=200, ar=16x9.',
        );
    }

    /**
     * @dataProvider getInvalidDimensionsData
     */
    public function testExceptionShouldBeThrownIfRequestedDimensionIsLessThanOne(?int $widthValue, ?int $heightValue, string $passed): void
    {
        $image = Mockery::mock(Image::class);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $config = Mockery::mock(ConfigInterface::class);
        $modifierValues = $this->createModifierValues($widthValue, $heightValue);

        $image->shouldNotReceive('fit', 'resize');

        $applicator = new Resize();

        Assert::exception(
            static fn () => iterator_to_array($applicator->apply($image, $pathInfo, $modifierValues, $config)),
            ModifierException::class,
            "The width and height of the image must be at least 1 px. Passed values: $passed.",
        );
    }

    public function getInvalidDimensionsData(): array
    {
        return [
            'zero width' => [0, null, 'w=0, h=null'],
            'zero height' => [null, 0, 'w=null, h=0'],
            'negative width' => [-5, 10, 'w=-5, h=10'],
            'negative height' => [10, -1, 'w=10, h=-1'],
        ];
    }

    /**
     * A computed dimension under 1 px is 1 px (the same as the Imagick stretch in 2.0), the image library would divide by zero.
     *
     * @dataProvider getComputedDimensionsUnderOnePixelData
     */
    public function testComputedDimensionUnderOnePixelShouldBeOnePixel(int $imageWidth, int $imageHeight, ?int $widthValue, ?int $heightValue, float $pd, string $fit, int $expectedWidth, int $expectedHeight): void
    {
        $imageManager = new ImageManager(['driver' => 'imagick']);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $config = Mockery::mock(ConfigInterface::class);
        $applicator = new Resize();

        $result = iterator_to_array($applicator->apply($imageManager->canvas($imageWidth, $imageHeight), $pathInfo, $this->createModifierValues($widthValue, $heightValue, [], $pd, $fit), $config));

        Assert::same([$expectedWidth, $expectedHeight], [$result['image']->width(), $result['image']->height()]);
    }

    public function getComputedDimensionsUnderOnePixelData(): array
    {
        return [
            'width of a wide image, stretch' => [1000, 10, 50, null, 1.0, FitModifier::STRETCH, 50, 1],
            'width of a wide image, crop' => [1000, 10, 1, null, 1.0, FitModifier::CROP_CENTER, 1, 1],
            'height of a tall image, contain' => [10, 1000, null, 1, 1.0, FitModifier::CONTAIN, 1, 1],
            'height of a tall image, crop' => [10, 1000, null, 1, 1.0, FitModifier::CROP_CENTER, 1, 1],
            'height of a tall image, stretch' => [10, 1000, null, 50, 1.0, FitModifier::STRETCH, 1, 50],
            'pixel density, fill' => [100, 100, 1, 1, 0.5, FitModifier::FILL, 1, 1],
        ];
    }

    public function testImageWithOnePixelDimensionShouldBeCreated(): void
    {
        $image = Mockery::mock(Image::class);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $config = Mockery::mock(ConfigInterface::class);
        $modifierValues = $this->createModifierValues(100, null);
        $resizedImage = Mockery::mock(Image::class);

        $image->shouldReceive('width')->once()->withNoArgs()->andReturn(1000);
        $image->shouldReceive('height')->once()->withNoArgs()->andReturn(10);
        $image->shouldReceive('fit')->once()->with(100, 1, null, 'center')->andReturn($resizedImage);

        $applicator = new Resize();

        Assert::same(['image' => $resizedImage], iterator_to_array($applicator->apply($image, $pathInfo, $modifierValues, $config)));
    }

    /**
     * @dataProvider getOversizedVariantsData
     */
    public function testExceptionShouldBeThrownIfVariantExceedsLimits(int $imageWidth, int $imageHeight, ?int $widthValue, ?int $heightValue, float $pd, string $limit, int $actual, int $allowed): void
    {
        $image = Mockery::mock(Image::class);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $config = Mockery::mock(ConfigInterface::class);
        $modifierValues = $this->createModifierValues($widthValue, $heightValue, [], $pd);

        $image->shouldReceive('width')->once()->withNoArgs()->andReturn($imageWidth);
        $image->shouldReceive('height')->once()->withNoArgs()->andReturn($imageHeight);
        $image->shouldNotReceive('fit', 'resize', 'resizeCanvas');
        $pathInfo->shouldReceive('getPath')->andReturn('test/w:1/image.png');

        $applicator = new Resize(new ImageLimits(maxWidth: 100, maxHeight: 50));

        Assert::exception(
            static fn () => iterator_to_array($applicator->apply($image, $pathInfo, $modifierValues, $config)),
            ImageLimitExceededException::class,
            "Image \"test/w:1/image.png\" exceeds the limit $limit, $actual is greater than $allowed.",
        );
    }

    public function getOversizedVariantsData(): array
    {
        return [
            'width + 1' => [10, 10, 101, 10, 1.0, 'max_width', 101, 100],
            'height + 1' => [10, 10, 10, 51, 1.0, 'max_height', 51, 50],
            'computed height' => [100, 1000, 100, null, 1.0, 'max_height', 1000, 50],
            'computed width' => [1000, 10, null, 10, 1.0, 'max_width', 1000, 100],
            'pixel density' => [10, 10, 60, 10, 2.0, 'max_width', 120, 100],
        ];
    }

    /**
     * @dataProvider getHugeVariantsData
     */
    public function testHugeVariantShouldBeRejected(?ImageLimits $limits, ?int $widthValue, ?int $heightValue, float $pd, string $exceptionClass, string $message): void
    {
        $image = Mockery::mock(Image::class);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $config = Mockery::mock(ConfigInterface::class);
        $modifierValues = $this->createModifierValues($widthValue, $heightValue, [], $pd);

        $image->shouldReceive('width')->once()->withNoArgs()->andReturn(100);
        $image->shouldReceive('height')->once()->withNoArgs()->andReturn(100);
        $image->shouldReceive('getCore')->andReturn(null);
        $image->shouldNotReceive('fit', 'resize');
        $pathInfo->shouldReceive('getPath')->andReturn('test/image.png');

        $applicator = new Resize($limits);

        Assert::exception(
            static fn () => iterator_to_array($applicator->apply($image, $pathInfo, $modifierValues, $config)),
            $exceptionClass,
            $message,
        );
    }

    public function getHugeVariantsData(): array
    {
        $tooBig = 'The computed size of the image is too big.';

        return [
            # w × pd is more than PHP_INT_MAX, the cast to int overflowed
            'no limits' => [null, 2 ** 62, 100, 4.0, ModifierException::class, $tooBig],
            'computed height, no limits' => [null, PHP_INT_MAX, null, 1.0, ModifierException::class, $tooBig],
            'height, no limits' => [null, 100, 2 ** 62, 4.0, ModifierException::class, $tooBig],
            'max width' => [new ImageLimits(maxWidth: 5000), 2 ** 62, 100, 4.0, ImageLimitExceededException::class, 'Image "test/image.png" exceeds the limit max_width, ' . PHP_INT_MAX . ' is greater than 5000.'],
            # width × height is more than PHP_INT_MAX
            'max pixels' => [new ImageLimits(maxPixels: 1000), 2 ** 32, 2 ** 32, 1.0, ImageLimitExceededException::class, 'Image "test/image.png" exceeds the limit max_pixels, ' . PHP_INT_MAX . ' is greater than 1000.'],
        ];
    }

    /**
     * @dataProvider getAnimatedVariantsData
     */
    public function testAnimatedVariantShouldNotExceedMaxPixels(int $maxPixels, bool $allowed): void
    {
        # every frame is resized by the "68publishers.imagick" driver: 3 frames × 10 × 10 = 300 px
        $imageManager = (new ImageManagerFactory())->create(['driver' => '68publishers.imagick']);
        $image = $imageManager->make((new TestImages())->animatedGif(3, 2, 2));
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $config = Mockery::mock(ConfigInterface::class);
        $pathInfo->shouldReceive('getPath')->andReturn('test/w:10,h:10/image.gif');
        $applicator = new Resize(new ImageLimits(maxPixels: $maxPixels));
        $values = $this->createModifierValues(10, 10, fit: FitModifier::STRETCH);
        $apply = static fn (): array => iterator_to_array($applicator->apply($image, $pathInfo, $values, $config));

        if ($allowed) {
            Assert::same(10, $apply()['image']->width());

            return;
        }

        Assert::exception(
            $apply,
            ImageLimitExceededException::class,
            'Image "test/w:10,h:10/image.gif" exceeds the limit max_pixels, 300 is greater than 299.',
        );
    }

    public function getAnimatedVariantsData(): array
    {
        return [[299, false], [300, true]];
    }

    /**
     * @dataProvider getFitsData
     */
    public function testVariantWithinLimitsShouldBeCreated(string $fit): void
    {
        $imageManager = new ImageManager(['driver' => 'imagick']);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $config = Mockery::mock(ConfigInterface::class);
        $applicator = new Resize(new ImageLimits(maxWidth: 100, maxHeight: 50));

        $result = iterator_to_array($applicator->apply($imageManager->canvas(20, 10), $pathInfo, $this->createModifierValues(100, 50, fit: $fit), $config));

        Assert::same([100, 50], [$result['image']->width(), $result['image']->height()]);
    }

    /**
     * Intervention computes the contained size itself, an extreme aspect ratio must not end with 0 px.
     *
     * @dataProvider getFitsData
     */
    public function testExtremeAspectRatioShouldNotEndWithZeroDimension(string $fit): void
    {
        $imageManager = new ImageManager(['driver' => 'imagick']);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $config = Mockery::mock(ConfigInterface::class);
        $applicator = new Resize(new ImageLimits());

        foreach ([[10000, 1], [1, 10000]] as [$imageWidth, $imageHeight]) {
            $result = iterator_to_array($applicator->apply($imageManager->canvas($imageWidth, $imageHeight), $pathInfo, $this->createModifierValues(100, 100, fit: $fit), $config));
            $image = $result['image'];

            Assert::true(1 <= $image->width() && 100 >= $image->width(), "$fit {$imageWidth}x{$imageHeight}: width {$image->width()}");
            Assert::true(1 <= $image->height() && 100 >= $image->height(), "$fit {$imageWidth}x{$imageHeight}: height {$image->height()}");
        }
    }

    public function getFitsData(): array
    {
        return [[FitModifier::CONTAIN], [FitModifier::FILL], [FitModifier::STRETCH], [FitModifier::CROP_CENTER]];
    }

    /**
     * @dataProvider getSameImageDimensionsData
     */
    public function testNullShouldBeReturnedIfCalculatedDimensionsAreSameAsOriginal(int $imageWidth, int $imageHeight, ?int $widthValue, ?int $heightValue, float $pd, array $aspectRatio): void
    {
        $image = Mockery::mock(Image::class);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $config = Mockery::mock(ConfigInterface::class);
        $modifierValues = $this->createModifierValues($widthValue, $heightValue, $aspectRatio, $pd);

        $image->shouldReceive('width')
            ->once()
            ->withNoArgs()
            ->andReturn($imageWidth);

        $image->shouldReceive('height')
            ->once()
            ->withNoArgs()
            ->andReturn($imageHeight);

        $applicator = new Resize();

        Assert::same([], iterator_to_array($applicator->apply($image, $pathInfo, $modifierValues, $config)));
    }

    public function testImageShouldBeModifiedWithContainFit(): void
    {
        $image = Mockery::mock(Image::class);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $config = Mockery::mock(ConfigInterface::class);
        $modifierValues = $this->createModifierValues(width: 150, height: 300, fit: FitModifier::CONTAIN);

        $image->shouldReceive('width')
            ->once()
            ->withNoArgs()
            ->andReturn(100);

        $image->shouldReceive('height')
            ->once()
            ->withNoArgs()
            ->andReturn(200);

        $image->shouldReceive('resize')
            ->once()
            ->with(150, 300, Mockery::type(Closure::class))
            ->andReturnUsing(static function ($w, $h, Closure $callback) use ($image): Image {
                $constraint = Mockery::mock(Constraint::class);

                $constraint->shouldReceive('aspectRatio')
                    ->once()
                    ->withNoArgs()
                    ->andReturns();

                $callback($constraint);

                return $image;
            });

        $applicator = new Resize();

        $result = iterator_to_array($applicator->apply($image, $pathInfo, $modifierValues, $config));
        Assert::same($image, $result['image']);
    }

    public function testImageShouldBeModifiedWithStretchFit(): void
    {
        $image = Mockery::mock(Image::class);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $config = Mockery::mock(ConfigInterface::class);
        $modifierValues = $this->createModifierValues(width: 150, height: 300, fit: FitModifier::STRETCH);

        $image->shouldReceive('width')
            ->once()
            ->withNoArgs()
            ->andReturn(100);

        $image->shouldReceive('height')
            ->once()
            ->withNoArgs()
            ->andReturn(200);

        $image->shouldReceive('resize')
            ->once()
            ->with(150, 300)
            ->andReturnSelf();

        $applicator = new Resize();

        $result = iterator_to_array($applicator->apply($image, $pathInfo, $modifierValues, $config));
        Assert::same($image, $result['image']);
    }

    public function testImageShouldBeModifiedWithFillFit(): void
    {
        $image = Mockery::mock(Image::class);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $config = Mockery::mock(ConfigInterface::class);
        $modifierValues = $this->createModifierValues(width: 150, height: 300, fit: FitModifier::FILL);

        $image->shouldReceive('width')
            ->once()
            ->withNoArgs()
            ->andReturn(100);

        $image->shouldReceive('height')
            ->once()
            ->withNoArgs()
            ->andReturn(200);

        $resizeCalled = false;

        $image->shouldReceive('resize')
            ->once()
            ->with(150, 300, Mockery::type(Closure::class))
            ->andReturnUsing(static function ($w, $h, Closure $callback) use ($image, &$resizeCalled): Image {
                $constraint = Mockery::mock(Constraint::class);

                $constraint->shouldReceive('aspectRatio')
                    ->once()
                    ->withNoArgs()
                    ->andReturns();

                $constraint->shouldReceive('upsize')
                    ->once()
                    ->withNoArgs()
                    ->andReturns();

                $callback($constraint);
                $resizeCalled = true;

                return $image;
            });

        $image->shouldReceive('resizeCanvas')
            ->once()
            ->with(150, 300, 'center')
            ->andReturnUsing(static function () use ($image, &$resizeCalled): Image {
                Assert::true($resizeCalled);

                return $image;
            });

        $applicator = new Resize();

        $result = iterator_to_array($applicator->apply($image, $pathInfo, $modifierValues, $config));
        Assert::same($image, $result['image']);
    }

    public function testImageShouldBeModifiedWithCropFit(): void
    {
        $image = Mockery::mock(Image::class);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $config = Mockery::mock(ConfigInterface::class);
        $modifierValues = $this->createModifierValues(width: 150, height: 300, fit: 'crop-top-right');

        $image->shouldReceive('width')
            ->once()
            ->withNoArgs()
            ->andReturn(100);

        $image->shouldReceive('height')
            ->once()
            ->withNoArgs()
            ->andReturn(200);

        $image->shouldReceive('fit')
            ->once()
            ->with(150, 300, null, 'top-right')
            ->andReturnSelf();

        $applicator = new Resize();

        $result = iterator_to_array($applicator->apply($image, $pathInfo, $modifierValues, $config));
        Assert::same($image, $result['image']);
    }

    public function getSameImageDimensionsData(): array
    {
        return [
            [100, 200, null, null, 1.0, []],
            [200, 400, 100, 200, 2.0, []],
            [100, 200, null, 200, 1.0, []],
            [100, 200, 100, null, 1.0, []],
            [100, 200, null, 200, 1.0, $this->createAspectRatio(1, 2)],
            [100, 200, 100, null, 1.0, $this->createAspectRatio(1, 2)],
        ];
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }

    private function createModifierValues(?int $width, ?int $height, array $aspectRatio = [], float $pixelDensity = 1.0, string $fit = FitModifier::CROP_CENTER): ModifierValues|MockInterface
    {
        $modifierValues = Mockery::mock(ModifierValues::class);

        $modifierValues->shouldReceive('getOptional')
            ->once()
            ->with(WidthModifier::class)
            ->andReturn($width);

        $modifierValues->shouldReceive('getOptional')
            ->once()
            ->with(HeightModifier::class)
            ->andReturn($height);

        $modifierValues->shouldReceive('getOptional')
            ->once()
            ->with(AspectRatioModifier::class, [])
            ->andReturn($aspectRatio);

        $modifierValues->shouldReceive('getOptional')
            ->once()
            ->with(PixelDensityModifier::class, 1)
            ->andReturn($pixelDensity);

        $modifierValues->shouldReceive('getOptional')
            ->once()
            ->with(FitModifier::class, FitModifier::CROP_CENTER)
            ->andReturn($fit);

        return $modifierValues;
    }

    private function createAspectRatio(int $width, int $height): array
    {
        return [
            AspectRatioModifier::KEY_WIDTH => $width,
            AspectRatioModifier::KEY_HEIGHT => $height,
        ];
    }
}

(new ResizeTest())->run();
