<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Modifier\Applicator;

use Imagick;
use Intervention\Image\Constraint;
use Intervention\Image\Image;
use SixtyEightPublishers\FileStorage\Config\ConfigInterface;
use SixtyEightPublishers\FileStorage\PathInfoInterface;
use SixtyEightPublishers\ImageStorage\Config\ImageLimits;
use SixtyEightPublishers\ImageStorage\Exception\ImageLimitExceededException;
use SixtyEightPublishers\ImageStorage\Exception\ModifierException;
use SixtyEightPublishers\ImageStorage\Modifier\AspectRatio;
use SixtyEightPublishers\ImageStorage\Modifier\Collection\ModifierValues;
use SixtyEightPublishers\ImageStorage\Modifier\Fit;
use SixtyEightPublishers\ImageStorage\Modifier\Height;
use SixtyEightPublishers\ImageStorage\Modifier\PixelDensity;
use SixtyEightPublishers\ImageStorage\Modifier\Width;
use function assert;
use function implode;
use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function max;
use function sprintf;
use function strncmp;
use function substr;

final class Resize implements ModifierApplicatorInterface
{
    public function __construct(
        private readonly ?ImageLimits $limits = null,
    ) {}

    public function apply(Image $image, PathInfoInterface $pathInfo, ModifierValues $values, ConfigInterface $config): iterable
    {
        $width = $values->getOptional(Width::class);
        $height = $values->getOptional(Height::class);
        $aspectRatio = $values->getOptional(AspectRatio::class, []);
        $pd = $values->getOptional(PixelDensity::class, 1.0);
        $fit = $values->getOptional(Fit::class, Fit::CROP_CENTER);

        assert(
            (null === $width || is_int($width))
            && (null === $height || is_int($height))
            && is_array($aspectRatio)
            && is_float($pd)
            && is_string($fit),
        );

        if (!empty($aspectRatio) && ((null === $width && null === $height) || (null !== $width && null !== $height))) {
            throw new ModifierException(sprintf(
                'The only one dimension (width or height) must be defined if an aspect ratio is used. Passed values: w=%s, h=%s, ar=%s.',
                $width ?? 'null',
                $height ?? 'null',
                implode('x', $aspectRatio),
            ));
        }

        if ((null !== $width && 1 > $width) || (null !== $height && 1 > $height)) {
            throw new ModifierException(sprintf(
                'The width and height of the image must be at least 1 px. Passed values: w=%s, h=%s.',
                $width ?? 'null',
                $height ?? 'null',
            ));
        }

        $imageWidth = $image->width();
        $imageHeight = $image->height();

        // calculate width & height
        if (null === $width && null === $height) {
            $width = $imageWidth;
            $height = $imageHeight;
        } elseif (null === $width) {
            $width = $height * (($aspectRatio[AspectRatio::KEY_WIDTH] ?? $imageWidth) / ($aspectRatio[AspectRatio::KEY_HEIGHT] ?? $imageHeight));
        } elseif (null === $height) {
            $height = $width / (($aspectRatio[AspectRatio::KEY_WIDTH] ?? $imageWidth) / ($aspectRatio[AspectRatio::KEY_HEIGHT] ?? $imageHeight));
        }

        // apply pixel density; checked as floats, a huge w × pd would overflow the cast to int
        $width = max(1.0, $width * $pd);
        $height = max(1.0, $height * $pd);

        # the output of every fit is at most width × height, checked before the driver allocates it (GD has no own limits)
        if (null !== $this->limits?->maxWidth && $width >= $this->limits->maxWidth + 1) {
            throw new ImageLimitExceededException($pathInfo->getPath(), ImageLimitExceededException::LIMIT_WIDTH, $width, $this->limits->maxWidth);
        }

        if (null !== $this->limits?->maxHeight && $height >= $this->limits->maxHeight + 1) {
            throw new ImageLimitExceededException($pathInfo->getPath(), ImageLimitExceededException::LIMIT_HEIGHT, $height, $this->limits->maxHeight);
        }

        if ($width >= PHP_INT_MAX || $height >= PHP_INT_MAX) {
            throw new ModifierException('The computed size of the image is too big.');
        }

        if (null !== $this->limits?->maxPixels) {
            # every frame of an animated image is resized (the "68publishers.imagick" driver)
            $core = $image->getCore();
            $pixels = ($core instanceof Imagick ? $core->getNumberImages() : 1) * (int) $width * (int) $height;

            if ($pixels > $this->limits->maxPixels) {
                throw new ImageLimitExceededException($pathInfo->getPath(), ImageLimitExceededException::LIMIT_PIXELS, $pixels, $this->limits->maxPixels);
            }
        }

        # a computed dimension under 1 px (e.g. w:1 of a wide image) is 1 px, the image library would divide by zero
        $width = (int) $width;
        $height = (int) $height;

        if ($width === $imageWidth && $height === $imageHeight) {
            return;
        }

        yield self::OutImage => match ($fit) {
            Fit::CONTAIN => $image->resize($width, $height, static function (Constraint $constraint) {
                $constraint->aspectRatio();
            }),
            Fit::STRETCH => $image->resize($width, $height),
            Fit::FILL => $image->resize($width, $height, static function (Constraint $constraint) {
                $constraint->aspectRatio();
                $constraint->upsize();
            })->resizeCanvas($width, $height, 'center'),
            default => $image->fit(
                $width,
                $height,
                null,
                0 === strncmp($fit, 'crop-', 5) ? substr($fit, 5) : $fit,
            ),
        };
    }
}
