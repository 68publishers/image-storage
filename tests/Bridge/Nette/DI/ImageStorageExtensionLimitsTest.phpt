<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\Bridge\Nette\DI;

use Imagick;
use Nette\DI\Container;
use Nette\DI\InvalidConfigurationException;
use Nette\Http\Request as NetteHttpRequest;
use Nette\Http\UrlScript;
use ReflectionProperty;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\ImageManager\ImageManagerFactory;
use SixtyEightPublishers\ImageStorage\Bridge\Nette\ImageServer\ErrorResponse;
use SixtyEightPublishers\ImageStorage\Bridge\Nette\ImageServer\ImageResponse;
use SixtyEightPublishers\ImageStorage\Bridge\Nette\ImageServer\Request;
use SixtyEightPublishers\ImageStorage\Config\ImageLimits;
use SixtyEightPublishers\ImageStorage\Exception\ImageLimitExceededException;
use SixtyEightPublishers\ImageStorage\ImageServer\ExternalImageServerFactory;
use SixtyEightPublishers\ImageStorage\ImageServer\LocalImageServer;
use SixtyEightPublishers\ImageStorage\ImageServer\LocalImageServerFactory;
use SixtyEightPublishers\ImageStorage\ImageStorage;
use SixtyEightPublishers\ImageStorage\ImageStorageInterface;
use SixtyEightPublishers\ImageStorage\Modifier\Applicator\Resize;
use SixtyEightPublishers\ImageStorage\Modifier\Facade\ModifierFacade;
use SixtyEightPublishers\ImageStorage\Resource\ResourceFactory;
use SixtyEightPublishers\ImageStorage\Tests\Fixtures\TestImages;
use Symfony\Component\Lock\LockFactory;
use Tester\Assert;
use Tester\TestCase;
use function array_filter;
use function array_values;
use function assert;
use function file_put_contents;
use function ini_set;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

require __DIR__ . '/../../../bootstrap.php';

final class ImageStorageExtensionLimitsTest extends TestCase
{
    public function testDefaultLimitsAndImageServerOptions(): void
    {
        $container = ContainerFactory::create(__DIR__ . '/config/ImageStorage/config.minimal.neon');
        $limits = $container->getService('image_storage.limits');
        assert($limits instanceof ImageLimits);

        Assert::equal(new ImageLimits(), $limits);
        $this->assertServicesUseLimits($container, $limits);
        # no limits and no markers of failed variants, the same as 2.0
        $this->assertImageServerFactory($container, 'images', 0, false, 5, null);
    }

    public function testEmptyLimitsShouldMeanNotSet(): void
    {
        $container = ContainerFactory::create([
            __DIR__ . '/config/ImageStorage/config.minimal.neon',
            __DIR__ . '/config/ImageStorage/config.withEmptyLimits.neon',
        ]);

        Assert::equal(new ImageLimits(), $container->getService('image_storage.limits'));
    }

    public function testLimitsAndImageServerOptionsShouldBeConfigured(): void
    {
        $container = ContainerFactory::create(__DIR__ . '/config/ImageStorage/config.withLimitsAndImageServer.neon');
        $limits = $container->getService('image_storage.limits');
        assert($limits instanceof ImageLimits);

        Assert::equal(new ImageLimits(
            maxWidth: 1000,
            maxHeight: 2000,
            maxFrames: 10,
            maxPixels: 3000,
            imagickMemory: 64 * 1024 ** 2,
            imagickDisk: 128 * 1024 ** 2,
            imagickTime: 5,
        ), $limits);
        $this->assertServicesUseLimits($container, $limits);
        # the server options are per storage
        $this->assertImageServerFactory($container, 'images', 60, true, 2, 5);
        $this->assertImageServerFactory($container, 'thumbnails', 0, false, 7, 5);
        Assert::type(ExternalImageServerFactory::class, $container->getService('image_storage.image_server_factory.external'));

        # the right storage gets its server options
        $images = $container->getService('image_storage.image_storage.images');
        $thumbnails = $container->getService('image_storage.image_storage.thumbnails');
        assert($images instanceof ImageStorage && $thumbnails instanceof ImageStorage);
        Assert::same(60, $this->getProperty($this->getImageServer($images), LocalImageServer::class, 'failedVariantTtl'));
        Assert::same(0, $this->getProperty($this->getImageServer($thumbnails), LocalImageServer::class, 'failedVariantTtl'));
        Assert::same($images, $this->getProperty($this->getImageServer($images), LocalImageServer::class, 'imageStorage'));

        # the image manager is created with the imagick driver
        $container->getService('image_storage.image_manager');

        Assert::same(1000, (int) Imagick::getResourceLimit(Imagick::RESOURCETYPE_WIDTH));
        Assert::same(5, (int) Imagick::getResourceLimit(Imagick::RESOURCETYPE_TIME));
    }

    public function testEmptyLockFactoryShouldMeanDefault(): void
    {
        $optionConfig = sys_get_temp_dir() . '/' . uniqid('ImageStorageTest', true) . '.neon';
        # e.g. an empty ENV variable
        file_put_contents($optionConfig, "image_storage:\n\tstorages:\n\t\timages:\n\t\t\tserver:\n\t\t\t\tlock_factory: ''\n");

        try {
            $container = ContainerFactory::create([__DIR__ . '/config/ImageStorage/config.imageServer.neon', $optionConfig]);
        } finally {
            @unlink($optionConfig);
        }

        $this->assertImageServerFactory($container, 'images', 3600, false, 5, 30);
    }

    public function testEmptyLocalServerOptionsShouldBeAllowedForExternalServer(): void
    {
        $optionConfig = sys_get_temp_dir() . '/' . uniqid('ImageStorageTest', true) . '.neon';
        # e.g. ENV variables shared by local and external storages, left empty
        file_put_contents($optionConfig, "image_storage:\n\tstorages:\n\t\timages:\n\t\t\tserver:\n\t\t\t\tfailed_variant_ttl: ''\n\t\t\t\tlock_wait: ''\n\t\t\t\tlock_factory: ''\n");

        try {
            $container = ContainerFactory::create([__DIR__ . '/config/ImageStorage/config.error.localServerOptionsWithExternalServer.neon', $optionConfig]);
        } finally {
            @unlink($optionConfig);
        }

        Assert::type(ExternalImageServerFactory::class, $container->getService('image_storage.image_server_factory.images'));
    }

    public function testLockFactoryShouldNotBeAutowired(): void
    {
        $container = ContainerFactory::create(__DIR__ . '/config/ImageStorage/config.imageServer.neon');

        Assert::type(LockFactory::class, $container->getByType(LockFactory::class));
        $this->assertImageServerFactory($container, 'images', 3600, false, 5, 30);
    }

    public function testBiggestAllowedImageShouldBeProcessedWithRecommendedLimits(): void
    {
        # the encoded source and variant are PHP strings
        ini_set('memory_limit', '512M');

        $storage = $this->createImageStorage();

        # 5000 × 5000 with an alpha channel and noise = 16 B/px in the pixel cache, more than the memory limit
        $image = new Imagick();
        $image->newImage(5000, 5000, 'white', 'png');
        $image->addNoiseImage(Imagick::NOISE_RANDOM);
        $storage->getFilesystem()->write('source://test/big', $image->getImageBlob());
        $image->clear();

        # JPEG needs a white canvas with the image composed on it
        Assert::type(ImageResponse::class, $this->request($storage, 'test/original/big.jpg'));
    }

    public function testAnimatedImageWithMaxFramesShouldBeProcessedWithRecommendedLimits(): void
    {
        $container = ContainerFactory::create([
            __DIR__ . '/config/ImageStorage/config.imageServer.neon',
            __DIR__ . '/config/ImageStorage/config.68publishersImagickDriver.neon',
        ]);
        $storage = $container->getService('image_storage.image_storage.images');
        assert($storage instanceof ImageStorageInterface);

        $storage->getFilesystem()->write('source://test/animated', (new TestImages())->animatedGif(100, 10, 10));

        Assert::type(ImageResponse::class, $this->request($storage, 'test/w:5/animated.gif'));
    }

    public function testImageServerShouldReturnBadRequestForZeroDimension(): void
    {
        $storage = $this->createImageStorage();
        $image = new Imagick();
        $image->newImage(100, 1, 'white', 'png');
        $storage->getFilesystem()->write('source://test/wide', $image->getImageBlob());

        # h = 1 / (100 / 1) < 1 px is 1 px, the image library divided by zero before
        Assert::type(ImageResponse::class, $this->request($storage, 'test/w:1/wide.png'));

        $response = $this->request($storage, 'test/w:0/wide.png');

        Assert::type(ErrorResponse::class, $response);
        assert($response instanceof ErrorResponse);
        Assert::same(400, $response->getException()->getHttpCode());
        Assert::same('Bad request.', $response->getException()->getMessage());
        Assert::match('400 %d%:%d% %d%', $storage->getFilesystem()->read('cache://test/w:0/wide.png.failed'));

        # the variant within the limits is still generated
        Assert::type(ImageResponse::class, $this->request($storage, 'test/w:200/wide.png'));
    }

    public function testImageServerShouldReturnBadRequestForVariantOverLimits(): void
    {
        $storage = $this->createImageStorage();
        $image = new Imagick();
        $image->newImage(100, 1, 'white', 'png');
        $storage->getFilesystem()->write('source://test/small', $image->getImageBlob());

        $response = $this->request($storage, 'test/w:5001/small.png');

        Assert::type(ErrorResponse::class, $response);
        assert($response instanceof ErrorResponse);
        Assert::same(400, $response->getException()->getHttpCode());
        Assert::type(ImageLimitExceededException::class, $response->getException()->getPrevious());
        Assert::match('400 %d%:%d% %d%', $storage->getFilesystem()->read('cache://test/w:5001/small.png.failed'));

        Assert::type(ImageResponse::class, $this->request($storage, 'test/w:5000/small.png'));
    }

    /**
     * @dataProvider getAnimatedImagesOverLimitsData
     */
    public function testImageServerShouldReturnBadRequestForAnimatedImageOverLimits(string $config, string $content, string $limit): void
    {
        $container = ContainerFactory::create([__DIR__ . '/config/ImageStorage/config.imageServer.neon', ...('' !== $config ? [__DIR__ . '/config/ImageStorage/' . $config] : [])]);
        $storage = $container->getService('image_storage.image_storage.images');
        assert($storage instanceof ImageStorageInterface);
        $storage->getFilesystem()->write('source://test/animated', $content);

        $response = $this->request($storage, 'test/w:5/animated.gif');

        Assert::type(ErrorResponse::class, $response);
        assert($response instanceof ErrorResponse);
        Assert::same(400, $response->getException()->getHttpCode());
        $previous = $response->getException()->getPrevious();
        Assert::type(ImageLimitExceededException::class, $previous);
        assert($previous instanceof ImageLimitExceededException);
        Assert::same($limit, $previous->getLimit());
    }

    public function getAnimatedImagesOverLimitsData(): array
    {
        $images = new TestImages();

        return [
            '101 frames' => ['', $images->animatedGif(101), 'max_frames'],
            '500 frames (68publishers Imagick)' => ['config.68publishersImagickDriver.neon', $images->animatedGif(500), 'max_frames'],
            'frame bigger than the screen' => ['config.68publishersImagickDriver.neon', $images->gifWithFramesBiggerThanScreen(1, 5001, 1), 'max_width'],
        ];
    }

    public function testImageServerShouldReturnBadRequestForImageOverLimits(): void
    {
        $storage = $this->createImageStorage();
        $storage->getFilesystem()->write('source://test/big', (new TestImages())->gifWithLogicalScreen(65535, 65535));

        $response = $this->request($storage, 'test/w:100/big.gif');

        Assert::type(ErrorResponse::class, $response);
        assert($response instanceof ErrorResponse);
        Assert::same(400, $response->getException()->getHttpCode());
        Assert::type(ImageLimitExceededException::class, $response->getException()->getPrevious());
    }

    private function createImageStorage(): ImageStorageInterface
    {
        $container = ContainerFactory::create(__DIR__ . '/config/ImageStorage/config.imageServer.neon');
        $storage = $container->getService('image_storage.image_storage.images');
        assert($storage instanceof ImageStorageInterface);

        return $storage;
    }

    private function request(ImageStorageInterface $storage, string $path): object
    {
        return $storage->getImageResponse(new Request(new NetteHttpRequest(new UrlScript('https://www.example.com/images/' . $path))));
    }

    private function assertServicesUseLimits(Container $container, ImageLimits $limits): void
    {
        Assert::same($limits, $this->getProperty($container->getService('image_storage.image_manager_factory'), ImageManagerFactory::class, 'limits'));
        Assert::same($limits, $this->getProperty($container->getService('image_storage.resource_factory.images'), ResourceFactory::class, 'limits'));

        # the default Resize applicator (limits of generated variants)
        $applicators = $this->getProperty($container->getService('image_storage.modifier_facade.images'), ModifierFacade::class, 'applicators');
        $resize = array_values(array_filter($applicators, static fn (object $applicator): bool => $applicator instanceof Resize));
        Assert::count(1, $resize);
        Assert::same($limits, $this->getProperty($resize[0], Resize::class, 'limits'));
    }

    private function assertImageServerFactory(Container $container, string $storageName, int $failedVariantTtl, bool $hasLockFactory, int $lockWait, ?int $maxGenerationTime): void
    {
        $factory = $container->getService('image_storage.image_server_factory.' . $storageName);
        assert($factory instanceof LocalImageServerFactory);

        Assert::same($failedVariantTtl, $this->getProperty($factory, LocalImageServerFactory::class, 'failedVariantTtl'));
        Assert::same($lockWait, $this->getProperty($factory, LocalImageServerFactory::class, 'lockWait'));
        Assert::same($maxGenerationTime, $this->getProperty($factory, LocalImageServerFactory::class, 'maxGenerationTime'));

        if ($hasLockFactory) {
            Assert::same($container->getService('lock_factory'), $this->getProperty($factory, LocalImageServerFactory::class, 'lockFactory'));
            Assert::type(LockFactory::class, $container->getService('lock_factory'));
        } else {
            Assert::null($this->getProperty($factory, LocalImageServerFactory::class, 'lockFactory'));
        }
    }

    /**
     * @dataProvider getLocalServerOptionsData
     */
    public function testLocalServerOptionsShouldNotBeAllowedForExternalServer(string $option): void
    {
        $optionConfig = sys_get_temp_dir() . '/' . uniqid('ImageStorageTest', true) . '.neon';
        file_put_contents($optionConfig, "image_storage:\n\tstorages:\n\t\timages:\n\t\t\tserver:\n\t\t\t\t$option\n");

        try {
            Assert::exception(
                static fn () => ContainerFactory::create([__DIR__ . '/config/ImageStorage/config.error.localServerOptionsWithExternalServer.neon', $optionConfig]),
                InvalidConfigurationException::class,
                '%A?%The options failed_variant_ttl, lock_wait and lock_factory apply to the local image server only.%A?%',
            );
        } finally {
            @unlink($optionConfig);
        }
    }

    public function getLocalServerOptionsData(): array
    {
        return [['failed_variant_ttl: 60'], ['lock_wait: 2'], ['lock_factory: @lock_factory']];
    }

    private function getImageServer(ImageStorage $storage): LocalImageServer
    {
        $factory = $this->getProperty($storage, ImageStorage::class, 'imageServerFactory');
        assert($factory instanceof LocalImageServerFactory);
        $server = $factory->create($storage);
        assert($server instanceof LocalImageServer);

        return $server;
    }

    private function getProperty(object $object, string $class, string $property): mixed
    {
        return (new ReflectionProperty($class, $property))->getValue($object);
    }
}

(new ImageStorageExtensionLimitsTest())->run();
