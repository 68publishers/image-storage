<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\ImageServer;

use SixtyEightPublishers\ImageStorage\Exception\InvalidArgumentException;
use SixtyEightPublishers\ImageStorage\ImageStorageInterface;
use Symfony\Component\Lock\LockFactory;
use function filter_var;
use function is_string;
use function sprintf;
use function trim;

final class LocalImageServerFactory implements ImageServerFactoryInterface
{
    private readonly int $failedVariantTtl;

    private readonly int $lockWait;

    /**
     * Null or an empty string (e.g. an empty ENV variable) means the default.
     *
     * @param int|string|null $failedVariantTtl  seconds, 0 = disabled (the default)
     * @param int|string|null $lockWait          seconds, 5 by default
     * @param int|null        $maxGenerationTime seconds, the ImageMagick time limit
     */
    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        int|string|null $failedVariantTtl = null,
        private readonly ?LockFactory $lockFactory = null,
        int|string|null $lockWait = null,
        private readonly ?int $maxGenerationTime = null,
    ) {
        $this->failedVariantTtl = $this->toInt($failedVariantTtl, 0, 'failed_variant_ttl');
        $this->lockWait = $this->toInt($lockWait, 5, 'lock_wait');
    }

    public function create(ImageStorageInterface $imageStorage): ImageServerInterface
    {
        return new LocalImageServer(
            imageStorage: $imageStorage,
            responseFactory: $this->responseFactory,
            failedVariantTtl: $this->failedVariantTtl,
            lockFactory: $this->lockFactory,
            lockWait: $this->lockWait,
            maxGenerationTime: $this->maxGenerationTime,
        );
    }

    private function toInt(int|string|null $value, int $default, string $option): int
    {
        if (null === $value || (is_string($value) && '' === trim($value))) {
            return $default;
        }

        $int = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        if (false === $int) {
            throw new InvalidArgumentException(sprintf(
                'The option %s must be a non-negative integer, "%s" given.',
                $option,
                $value,
            ));
        }

        return $int;
    }
}
