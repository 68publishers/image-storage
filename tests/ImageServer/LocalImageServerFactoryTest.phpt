<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\ImageServer;

use Closure;
use Mockery;
use SixtyEightPublishers\ImageStorage\Exception\InvalidArgumentException;
use SixtyEightPublishers\ImageStorage\ImageServer\LocalImageServer;
use SixtyEightPublishers\ImageStorage\ImageServer\LocalImageServerFactory;
use SixtyEightPublishers\ImageStorage\ImageServer\ResponseFactoryInterface;
use SixtyEightPublishers\ImageStorage\ImageStorageInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Tester\Assert;
use Tester\TestCase;
use function assert;
use function call_user_func;

require __DIR__ . '/../bootstrap.php';

final class LocalImageServerFactoryTest extends TestCase
{
    public function testServerShouldBeCreated(): void
    {
        $responseFactory = Mockery::mock(ResponseFactoryInterface::class);
        $imageStorage = Mockery::mock(ImageStorageInterface::class);
        $factory = new LocalImageServerFactory($responseFactory);

        $server = $factory->create($imageStorage);

        Assert::type(LocalImageServer::class, $server);
        assert($server instanceof LocalImageServer);

        call_user_func(Closure::bind(
            static function () use ($server, $responseFactory, $imageStorage): void {
                Assert::same($responseFactory, $server->responseFactory);
                Assert::same($imageStorage, $server->imageStorage);
            },
            null,
            LocalImageServer::class,
        ));
    }

    public function testServerShouldBeCreatedWithOptions(): void
    {
        $responseFactory = Mockery::mock(ResponseFactoryInterface::class);
        $imageStorage = Mockery::mock(ImageStorageInterface::class);
        $lockFactory = new LockFactory(new InMemoryStore());
        $factory = new LocalImageServerFactory($responseFactory, ' 60 ', $lockFactory, '3', 20);

        $server = $factory->create($imageStorage);
        assert($server instanceof LocalImageServer);

        call_user_func(Closure::bind(
            static function () use ($server, $lockFactory): void {
                Assert::same(60, $server->failedVariantTtl);
                Assert::same($lockFactory, $server->lockFactory);
                Assert::same(3, $server->lockWait);
                Assert::same(20, $server->maxGenerationTime);
            },
            null,
            LocalImageServer::class,
        ));
    }

    /**
     * @dataProvider getInvalidTtlData
     */
    public function testExceptionShouldBeThrownIfFailedVariantTtlIsInvalid(string|int $ttl): void
    {
        Assert::exception(
            static fn () => new LocalImageServerFactory(Mockery::mock(ResponseFactoryInterface::class), $ttl),
            InvalidArgumentException::class,
            "The option failed_variant_ttl must be a non-negative integer, \"$ttl\" given.",
        );
    }

    public function getInvalidTtlData(): array
    {
        return [['-1'], [-1], ['1h']];
    }

    public function testExceptionShouldBeThrownIfLockWaitIsInvalid(): void
    {
        Assert::exception(
            static fn () => new LocalImageServerFactory(Mockery::mock(ResponseFactoryInterface::class), 0, null, '5s'),
            InvalidArgumentException::class,
            'The option lock_wait must be a non-negative integer, "5s" given.',
        );
    }

    /**
     * @dataProvider getEmptyValuesData
     */
    public function testEmptyValuesShouldMeanDefaults(?string $empty): void
    {
        $server = (new LocalImageServerFactory(Mockery::mock(ResponseFactoryInterface::class), $empty, null, $empty))
            ->create(Mockery::mock(ImageStorageInterface::class));
        assert($server instanceof LocalImageServer);

        call_user_func(Closure::bind(
            static function () use ($server): void {
                # markers of failed variants are disabled by default
                Assert::same(0, $server->failedVariantTtl);
                Assert::same(5, $server->lockWait);
                Assert::null($server->maxGenerationTime);
            },
            null,
            LocalImageServer::class,
        ));
    }

    public function getEmptyValuesData(): array
    {
        return [[null], [''], [' ']];
    }

    public function testZeroFailedVariantTtlShouldBeAllowed(): void
    {
        Assert::noError(static fn () => new LocalImageServerFactory(Mockery::mock(ResponseFactoryInterface::class), '0'));
    }

    public function tearDown(): void
    {
        Mockery::close();
    }
}

(new LocalImageServerFactoryTest())->run();
