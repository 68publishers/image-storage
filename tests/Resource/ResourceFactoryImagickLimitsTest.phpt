<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\Resource;

use Imagick;
use Intervention\Image\ImageManager;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\MountManager;
use Mockery;
use SixtyEightPublishers\FileStorage\Config\ConfigInterface;
use SixtyEightPublishers\FileStorage\PathInfoInterface as FilePathInfoInterface;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\ImageManager\ImageManagerFactory;
use SixtyEightPublishers\ImageStorage\Config\Config;
use SixtyEightPublishers\ImageStorage\Config\ImageLimits;
use SixtyEightPublishers\ImageStorage\Exception\ImageLimitExceededException;
use SixtyEightPublishers\ImageStorage\Modifier\Facade\ModifierFacadeInterface;
use SixtyEightPublishers\ImageStorage\Resource\ResourceFactory;
use SixtyEightPublishers\ImageStorage\Tests\Fixtures\TestImages;
use Tester\Assert;
use Tester\TestCase;
use function assert;
use function count;
use function getenv;
use function glob;
use function microtime;
use function mkdir;
use function putenv;
use function register_shutdown_function;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;

# an own tmp directory, other tests running in parallel create tmp files too (before the first call of sys_get_temp_dir(), it is cached)
$tmpDir = (getenv('TMPDIR') ?: '/tmp') . '/' . uniqid('ImageStorageTest', true);
@mkdir($tmpDir);
putenv('TMPDIR=' . $tmpDir);
register_shutdown_function(static fn () => @rmdir($tmpDir));

require __DIR__ . '/../bootstrap.php';

/**
 * The real image manager with the ImageMagick resource limits of the process, as in an application.
 */
final class ResourceFactoryImagickLimitsTest extends TestCase
{
    /**
     * @dataProvider getOverLimitImagesData
     */
    public function testImageOverLimitsShouldBeRejectedBeforeDecoding(string $driver, string $content, string $limit, int $actual, int $allowed): void
    {
        $limits = new ImageLimits(maxWidth: 5000, maxHeight: 5000, maxFrames: 100, maxPixels: 19_999);
        $tmpFiles = $this->countTmpFiles();

        $exception = Assert::exception(
            fn () => $this->createResourceFactory($driver, $content, $limits)->createResource($this->createPathInfo()),
            ImageLimitExceededException::class,
        );
        assert($exception instanceof ImageLimitExceededException);

        Assert::same([$limit, $actual, $allowed], [$exception->getLimit(), $exception->getActual(), $exception->getAllowed()]);
        # the resource limits of the process are restored after the frames are counted
        Assert::same(101, (int) Imagick::getResourceLimit(Imagick::RESOURCETYPE_LISTLENGTH));
        Assert::same(5000, (int) Imagick::getResourceLimit(Imagick::RESOURCETYPE_WIDTH));
        Assert::same(19_999, (int) Imagick::getResourceLimit(Imagick::RESOURCETYPE_AREA));
        # the tmp file of the rejected source is deleted
        Assert::same($tmpFiles, $this->countTmpFiles());
    }

    public function getOverLimitImagesData(): array
    {
        $images = new TestImages();

        return [
            # the list length limit of ImageMagick (max_frames + 1) must not hide the number of frames
            'frames + 1 (Imagick)' => ['imagick', $images->animatedGif(101), 'max_frames', 101, 100],
            'frames + 1 (68publishers Imagick)' => ['68publishers.imagick', $images->animatedGif(101), 'max_frames', 101, 100],
            '500 frames' => ['68publishers.imagick', $images->animatedGif(500), 'max_frames', 101, 100],
            # getimagesize() reads the 1×1 GIF screen, ImageMagick decodes the frames in their size
            'frame wider than the screen' => ['68publishers.imagick', $images->gifWithFramesBiggerThanScreen(1, 5001, 1), 'max_width', 5001, 5000],
            # the sizes are read also for exactly max_frames frames
            'frame wider than the screen, max frames' => ['68publishers.imagick', $images->gifWithFramesBiggerThanScreen(100, 5001, 1), 'max_width', 5001, 5000],
            'frame higher than the screen' => ['imagick', $images->gifWithFramesBiggerThanScreen(1, 1, 5001), 'max_height', 5001, 5000],
            'frames bigger than the screen' => ['68publishers.imagick', $images->gifWithFramesBiggerThanScreen(2, 100, 100), 'max_pixels', 20_000, 19_999],
        ];
    }

    /**
     * @dataProvider getImagesWithinLimitsData
     */
    public function testImageWithinLimitsShouldBeDecoded(string $driver, string $content, int $frames): void
    {
        $limits = new ImageLimits(maxWidth: 5000, maxHeight: 5000, maxFrames: 100, maxPixels: 20_000);
        $resource = $this->createResourceFactory($driver, $content, $limits)->createResource($this->createPathInfo());
        $core = $resource->getSource()->getCore();
        assert($core instanceof Imagick);

        Assert::same($frames, $core->getNumberImages());
    }

    public function getImagesWithinLimitsData(): array
    {
        $images = new TestImages();

        return [
            '100 frames' => ['68publishers.imagick', $images->animatedGif(100), 100],
            'frames bigger than the screen' => ['68publishers.imagick', $images->gifWithFramesBiggerThanScreen(2, 100, 100), 2],
        ];
    }

    public function testResourceLimitsShouldBeRestoredExactlyWithoutMaxFrames(): void
    {
        # e.g. an empty ENV variable for max_frames: the list length keeps the ImageMagick default (unlimited)
        Imagick::setResourceLimit(Imagick::RESOURCETYPE_LISTLENGTH, PHP_INT_MAX);
        $listLength = Imagick::getResourceLimit(Imagick::RESOURCETYPE_LISTLENGTH);
        # the fixture lifts and restores the limits too
        (new TestImages())->gifWithFramesBiggerThanScreen(1, 10, 10);
        Assert::same($listLength, Imagick::getResourceLimit(Imagick::RESOURCETYPE_LISTLENGTH));

        $limits = new ImageLimits(maxWidth: 5000);
        $resourceFactory = $this->createResourceFactory('imagick', (new TestImages())->animatedGif(3, 10, 10), $limits);
        $area = Imagick::getResourceLimit(Imagick::RESOURCETYPE_AREA);

        $resource = $resourceFactory->createResource($this->createPathInfo());

        Assert::same($listLength, Imagick::getResourceLimit(Imagick::RESOURCETYPE_LISTLENGTH));
        Assert::same($area, Imagick::getResourceLimit(Imagick::RESOURCETYPE_AREA));
        $core = $resource->getSource()->getCore();
        assert($core instanceof Imagick);
        Assert::same(1, $core->getNumberImages()); # the "imagick" driver keeps the first frame

        # the next image is decoded too (a broken list length would fail every decoding in the process)
        $next = $this->createResourceFactory('68publishers.imagick', (new TestImages())->animatedGif(2, 10, 10), $limits)->createResource($this->createPathInfo());
        $nextCore = $next->getSource()->getCore();
        assert($nextCore instanceof Imagick);
        Assert::same(2, $nextCore->getNumberImages());
    }

    public function testMaxFramesShouldNotOverflow(): void
    {
        # max_frames + 1 for the list length would be a float
        $limits = new ImageLimits(maxFrames: PHP_INT_MAX);
        $resource = $this->createResourceFactory('68publishers.imagick', (new TestImages())->animatedGif(3, 10, 10), $limits)->createResource($this->createPathInfo());
        $core = $resource->getSource()->getCore();
        assert($core instanceof Imagick);

        Assert::same(3, $core->getNumberImages());
    }

    public function testImageWithManyFramesShouldBeRejectedQuickly(): void
    {
        $limits = new ImageLimits(maxFrames: 100);
        $content = (new TestImages())->animatedGif(20_000);
        $start = microtime(true);

        $exception = Assert::exception(
            fn () => $this->createResourceFactory('68publishers.imagick', $content, $limits)->createResource($this->createPathInfo()),
            ImageLimitExceededException::class,
        );
        assert($exception instanceof ImageLimitExceededException);
        $elapsed = microtime(true) - $start;

        # the list length stays limited for the ping, the frames over the limit are not read
        Assert::same([ImageLimitExceededException::LIMIT_FRAMES, 101, 100], [$exception->getLimit(), $exception->getActual(), $exception->getAllowed()]);
        # milliseconds locally, a generous bound for shared CI runners (reading all frames took about a minute)
        Assert::true(30.0 > $elapsed, "Rejected in $elapsed s.");
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }

    private function createResourceFactory(string $driver, string $content, ImageLimits $limits): ResourceFactory
    {
        $imageManager = (new ImageManagerFactory($limits))->create(['driver' => $driver]);
        assert($imageManager instanceof ImageManager);

        $fs = new Filesystem(new InMemoryFilesystemAdapter());
        $fs->write('var/www/image', $content);

        $config = Mockery::mock(ConfigInterface::class);
        $config->shouldReceive('offsetExists')->with(Config::ENCODE_QUALITY)->andReturn(false);

        return new ResourceFactory(
            new MountManager(['source' => $fs]),
            $imageManager,
            Mockery::mock(ModifierFacadeInterface::class),
            $config,
            $limits,
        );
    }

    private function createPathInfo(): FilePathInfoInterface
    {
        $pathInfo = Mockery::mock(FilePathInfoInterface::class);
        $pathInfo->shouldReceive('getPath')->andReturn('var/www/image');

        return $pathInfo;
    }

    private function countTmpFiles(): int
    {
        Assert::contains('ImageStorageTest', sys_get_temp_dir());

        return count(glob(sys_get_temp_dir() . '/68Publishers_ImageStorage*') ?: []);
    }
}

(new ResourceFactoryImagickLimitsTest())->run();
