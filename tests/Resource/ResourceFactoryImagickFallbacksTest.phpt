<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\Resource;

use Imagick;
use ImagickException;
use Intervention\Image\Image;
use Intervention\Image\ImageManager;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\MountManager;
use Mockery;
use SixtyEightPublishers\FileStorage\Config\ConfigInterface;
use SixtyEightPublishers\FileStorage\Exception\FilesystemException;
use SixtyEightPublishers\FileStorage\PathInfoInterface as FilePathInfoInterface;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\ImageManager\ImageManagerFactory;
use SixtyEightPublishers\ImageStorage\Config\Config;
use SixtyEightPublishers\ImageStorage\Config\ImageLimits;
use SixtyEightPublishers\ImageStorage\Exception\ImageLimitExceededException;
use SixtyEightPublishers\ImageStorage\Modifier\Facade\ModifierFacadeInterface;
use SixtyEightPublishers\ImageStorage\Resource\ResourceFactory;
use SixtyEightPublishers\ImageStorage\Tests\Fixtures\TestImages;
use Tester\Assert;
use Tester\Environment;
use Tester\TestCase;
use function assert;
use function extension_loaded;
use function file_put_contents;
use function microtime;
use function str_ends_with;
use function sys_get_temp_dir;
use function unlink;
use function uopz_redefine;
use function uopz_set_hook;
use function uopz_set_return;
use function uopz_undefine;
use function uopz_unset_hook;
use function uopz_unset_return;

require __DIR__ . '/../bootstrap.php';

/**
 * Behaviour of ImageMagick that can not be produced on demand (an older version, exhausted resources) is simulated by uopz.
 */
final class ResourceFactoryImagickFallbacksTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('uopz')) {
            Environment::skip('The extension uopz is required.');
        }
    }

    public function testFramesOverLimitShouldNotBeReadWithoutListLengthLimit(): void
    {
        $listLength = Imagick::RESOURCETYPE_LISTLENGTH;
        # an ImageMagick version without the list length resource
        uopz_undefine(Imagick::class, 'RESOURCETYPE_LISTLENGTH');

        try {
            $limits = new ImageLimits(maxFrames: 100);
            $resourceFactory = $this->createResourceFactory((new ImageManagerFactory($limits))->create(['driver' => '68publishers.imagick']), (new TestImages())->animatedGif(20_000), $limits);
            $start = microtime(true);

            $exception = Assert::exception(
                fn () => $resourceFactory->createResource($this->createPathInfo()),
                ImageLimitExceededException::class,
            );
            assert($exception instanceof ImageLimitExceededException);
            $elapsed = microtime(true) - $start;

            # the frames are counted, their sizes are not read (about a minute); a generous bound for shared CI runners
            Assert::same([ImageLimitExceededException::LIMIT_FRAMES, 20_000, 100], [$exception->getLimit(), $exception->getActual(), $exception->getAllowed()]);
            Assert::true(30.0 > $elapsed, "Rejected in $elapsed s.");
        } finally {
            uopz_redefine(Imagick::class, 'RESOURCETYPE_LISTLENGTH', $listLength);
        }
    }

    /**
     * @dataProvider getPingErrorsData
     */
    public function testErrorOfPingShouldBeReported(ImagickException $pingException, ?string $exceptionClass, ?string $limit): void
    {
        uopz_set_return(Imagick::class, 'pingImage', static function () use ($pingException): void {
            throw $pingException;
        }, true);

        try {
            $image = Mockery::mock(Image::class);
            $image->shouldReceive('setFileInfoFromPath')->zeroOrMoreTimes();
            $imageManager = Mockery::mock(ImageManager::class);
            $imageManager->config = ['driver' => 'imagick'];
            $resourceFactory = $this->createResourceFactory($imageManager, (new TestImages())->animatedGif(3), new ImageLimits(maxFrames: 100));

            if (null === $exceptionClass) {
                # not a resource error, the decoder reports it
                $imageManager->shouldReceive('make')->once()->andReturn($image);
                Assert::same($image, $resourceFactory->createResource($this->createPathInfo())->getSource());

                return;
            }

            $imageManager->shouldNotReceive('make');
            $exception = Assert::exception(
                fn () => $resourceFactory->createResource($this->createPathInfo()),
                $exceptionClass,
            );

            if (null !== $limit) {
                assert($exception instanceof ImageLimitExceededException);
                Assert::same([$limit, 101, 100], [$exception->getLimit(), $exception->getActual(), $exception->getAllowed()]);
            } else {
                # not an image error (without ImageException as the previous one), so no marker of a failed variant
                Assert::false($exception instanceof ImageLimitExceededException);
                Assert::same($pingException, $exception->getPrevious());
            }
        } finally {
            uopz_unset_return(Imagick::class, 'pingImage');
        }
    }

    public function getPingErrorsData(): array
    {
        return [
            'list length' => [new ImagickException('list length exceeds limit `x.gif\' @ error/cache.c/OpenPixelCache/3932', 400), ImageLimitExceededException::class, ImageLimitExceededException::LIMIT_FRAMES],
            'time limit' => [new ImagickException('time limit exceeded `x.gif\'', 400), FilesystemException::class, null],
            'cache resources exhausted' => [new ImagickException('cache resources exhausted `x.gif\'', 445), FilesystemException::class, null],
            # the code decides, not only the text
            'list length in a cache error' => [new ImagickException('list length exceeds limit', 445), FilesystemException::class, null],
            'corrupt image' => [new ImagickException('insufficient image data in file', 425), null, null],
        ];
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }

    public function testPingShouldBeGivenTheCoderOfTheDetectedType(): void
    {
        # without the coder ImageMagick chooses one by the content (a ping of some formats starts a delegate), the ping of a file
        # whose content it can't read as such fails and is not observable otherwise
        $paths = [];
        uopz_set_hook(Imagick::class, 'pingImage', static function (string $filename) use (&$paths): void {
            $paths[] = $filename;
        });

        try {
            $image = Mockery::mock(Image::class);
            $image->shouldReceive('setFileInfoFromPath')->zeroOrMoreTimes();
            $imageManager = Mockery::mock(ImageManager::class);
            $imageManager->config = ['driver' => 'imagick'];
            $imageManager->shouldReceive('make')->once()->andReturn($image);

            $this->createResourceFactory($imageManager, (new TestImages())->image('jpeg'), new ImageLimits(maxFrames: 100))->createResource($this->createPathInfo());
        } finally {
            uopz_unset_hook(Imagick::class, 'pingImage');
        }

        Assert::count(1, $paths);
        Assert::match('JPEG:%a%', $paths[0]);
    }

    public function testPingShouldNotBeGivenNameEndingWithBracket(): void
    {
        # ImageMagick reads "photo.jpg[0]" as the frame 0 of "photo.jpg"
        $filename = sys_get_temp_dir() . '/ImageStorageTest.jpg[0]';
        file_put_contents($filename, (new TestImages())->image('jpeg'));
        $paths = [];
        uopz_set_hook(Imagick::class, 'pingImage', static function (string $filename) use (&$paths): void {
            $paths[] = $filename;
        });

        try {
            $image = Mockery::mock(Image::class);
            $image->shouldReceive('setFileInfoFromPath')->zeroOrMoreTimes();
            $imageManager = Mockery::mock(ImageManager::class);
            $imageManager->config = ['driver' => 'imagick'];
            $imageManager->shouldReceive('make')->once()->andReturn($image);

            $this->createResourceFactory($imageManager, '', new ImageLimits(maxFrames: 100))->createResourceFromFile($this->createPathInfo(), $filename);
        } finally {
            uopz_unset_hook(Imagick::class, 'pingImage');
            unlink($filename);
        }

        Assert::count(1, $paths);
        Assert::match('JPEG:%a%', $paths[0]);
        Assert::false(str_ends_with($paths[0], ']'));
    }

    private function createResourceFactory(ImageManager $imageManager, string $content, ImageLimits $limits): ResourceFactory
    {
        $fs = new Filesystem(new InMemoryFilesystemAdapter());
        $fs->write('var/www/image', $content);

        $config = Mockery::mock(ConfigInterface::class);
        $config->shouldReceive('offsetExists')->with(Config::ENCODE_QUALITY)->andReturn(false);

        return new ResourceFactory(new MountManager(['source' => $fs]), $imageManager, Mockery::mock(ModifierFacadeInterface::class), $config, $limits);
    }

    private function createPathInfo(): FilePathInfoInterface
    {
        $pathInfo = Mockery::mock(FilePathInfoInterface::class);
        $pathInfo->shouldReceive('getPath')->andReturn('var/www/image');

        return $pathInfo;
    }
}

(new ResourceFactoryImagickFallbacksTest())->run();
