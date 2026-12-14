<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\Resource;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Stream;
use GuzzleHttp\Psr7\Utils;
use Imagick;
use Intervention\Image\Exception\NotReadableException;
use Intervention\Image\Image;
use Intervention\Image\ImageManager;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\MountManager;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use SixtyEightPublishers\FileStorage\Config\ConfigInterface;
use SixtyEightPublishers\FileStorage\Exception\FilesystemException;
use SixtyEightPublishers\FileStorage\PathInfoInterface as FilePathInfoInterface;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\Imagick\Driver as SixtyEightPublishersImagickDriver;
use SixtyEightPublishers\ImageStorage\Config\Config;
use SixtyEightPublishers\ImageStorage\Config\ImageLimits;
use SixtyEightPublishers\ImageStorage\Exception\ImageLimitExceededException;
use SixtyEightPublishers\ImageStorage\Exception\UnreadableImageSizeException;
use SixtyEightPublishers\ImageStorage\Exception\UnsupportedImageTypeException;
use SixtyEightPublishers\ImageStorage\Modifier\Facade\ModifierFacadeInterface;
use SixtyEightPublishers\ImageStorage\Resource\ResourceFactory;
use SixtyEightPublishers\ImageStorage\Tests\Fixtures\TestImages;
use Tester\Assert;
use Tester\TestCase;
use function array_merge;
use function assert;
use function count;
use function file_put_contents;
use function fopen;
use function getenv;
use function glob;
use function microtime;
use function mkdir;
use function putenv;
use function pack;
use function register_shutdown_function;
use function str_repeat;
use function rmdir;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;

# an own tmp directory, other tests running in parallel create tmp files too (before the first call of sys_get_temp_dir(), it is cached)
$tmpDir = (getenv('TMPDIR') ?: '/tmp') . '/' . uniqid('ImageStorageTest', true);
@mkdir($tmpDir);
putenv('TMPDIR=' . $tmpDir);
register_shutdown_function(static fn () => @rmdir($tmpDir));

require __DIR__ . '/../bootstrap.php';

final class ResourceFactoryLimitsTest extends TestCase
{
    private TestImages $images;

    /** @var array<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->images = new TestImages();
    }

    /**
     * @dataProvider getOversizedImagesData
     */
    public function testOversizedImageShouldNotBeDecoded(string $driver, string $content, string $limit, int $actual, int $allowed, array $limits = []): void
    {
        $imageManager = $this->createImageManager($driver);
        $imageManager->shouldNotReceive('make');

        $resourceFactory = $this->createResourceFactory($imageManager, $content, limits: $limits);

        $exception = Assert::exception(
            fn () => $resourceFactory->createResource($this->createPathInfo()),
            ImageLimitExceededException::class,
            "Image \"var/www/image\" exceeds the limit $limit, $actual is greater than $allowed.",
        );
        assert($exception instanceof ImageLimitExceededException);

        # existing catch blocks of the exception thrown for undecodable images still work
        Assert::type(FilesystemException::class, $exception);
        Assert::same('var/www/image', $exception->getLocation());
        Assert::same($limit, $exception->getLimit());
        Assert::same($actual, $exception->getActual());
        Assert::same($allowed, $exception->getAllowed());
    }

    public function getOversizedImagesData(): array
    {
        $images = new TestImages();

        return [
            'GIF logical screen (GD)' => ['gd', $images->gifWithLogicalScreen(65535, 65535), 'max_width', 65535, 5000],
            'GIF logical screen (Imagick)' => ['imagick', $images->gifWithLogicalScreen(65535, 65535), 'max_width', 65535, 5000],
            'PNG 20000×20000' => ['gd', $images->pngHeader(20000, 20000), 'max_width', 20000, 5000],
            'width + 1' => ['gd', $images->pngHeader(5001, 5000), 'max_width', 5001, 5000],
            'height + 1' => ['gd', $images->pngHeader(5000, 5001), 'max_height', 5001, 5000],
            # the list length is limited for the ping, the exact number of frames over the limit is not known
            'GIF 500 frames (Imagick)' => ['imagick', $images->animatedGif(500), 'max_frames', 101, 100],
            'GIF 500 frames (68publishers Imagick)' => ['68publishers.imagick', $images->animatedGif(500), 'max_frames', 101, 100],
            'frames + 1' => ['imagick', $images->animatedGif(101), 'max_frames', 101, 100],
            'frames × width × height' => ['imagick', $images->animatedGif(100, 4000, 200), 'max_pixels', 80_000_000, 50_000_000],
            'width × height (GD)' => ['gd', $images->pngHeader(5000, 5000), 'max_pixels', 25_000_000, 24_999_999, ['maxPixels' => 24_999_999]],
            'JPEG 20000×20000 (GD)' => ['gd', $images->jpegHeader(20000, 20000), 'max_width', 20000, 5000],
            # getimagesize() reads 8×8, libjpeg decodes the real frame
            'JPEG with a decoy frame, width (GD)' => ['gd', $images->jpegWithDecoyFrame(20000, 200), 'max_width', 20000, 5000],
            'JPEG with a decoy frame, height (GD)' => ['gd', $images->jpegWithDecoyFrame(200, 20000), 'max_height', 20000, 5000],
            'JPEG with a decoy frame, pixels (GD)' => ['gd', $images->jpegWithDecoyFrame(5000, 5000), 'max_pixels', 25_000_000, 24_999_999, ['maxPixels' => 24_999_999]],
            'JPEG with a decoy frame (Imagick)' => ['imagick', $images->jpegWithDecoyFrame(20000, 200), 'max_width', 20000, 5000],
            'JPEG with a decoy frame without max_frames (Imagick)' => ['imagick', $images->jpegWithDecoyFrame(20000, 200), 'max_width', 20000, 5000, ['maxFrames' => null]],
            # libjpeg skips no data of APPn, COM and DNL with a length below 2 and reads on
            'JPEG with a decoy frame behind an empty APP0 (GD)' => ['gd', $images->jpegWithDecoyFrameBehindEmptySegment(20000, 200), 'max_width', 20000, 5000],
            'JPEG with a decoy frame behind APP0 of length 1 (GD)' => ['gd', $images->jpegWithDecoyFrameBehindEmptySegment(20000, 200, 0xE0, 1), 'max_width', 20000, 5000],
            'JPEG with a decoy frame behind an empty APP1 (GD)' => ['gd', $images->jpegWithDecoyFrameBehindEmptySegment(20000, 200, 0xE1), 'max_width', 20000, 5000],
            'JPEG with a decoy frame behind an empty COM (GD)' => ['gd', $images->jpegWithDecoyFrameBehindEmptySegment(20000, 200, 0xFE), 'max_width', 20000, 5000],
            'JPEG with a decoy frame behind an empty DNL (GD)' => ['gd', $images->jpegWithDecoyFrameBehindEmptySegment(200, 20000, 0xDC), 'max_height', 20000, 5000],
            'JPEG with a decoy frame behind an empty APP0 without max_frames (Imagick)' => ['imagick', $images->jpegWithDecoyFrameBehindEmptySegment(20000, 200), 'max_width', 20000, 5000, ['maxFrames' => null]],
        ];
    }

    /**
     * @dataProvider getImagesWithinLimitsData
     */
    public function testImageWithinLimitsShouldBeDecoded(string $driver, string $content, array $limits = []): void
    {
        $image = $this->createImage();
        $imageManager = $this->createImageManager($driver);

        $imageManager->shouldReceive('make')
            ->once()
            # ImageMagick gets the image read in the format PHP detected
            ->with('gd' === $driver ? Mockery::type('string') : Mockery::type(Imagick::class))
            ->andReturn($image);

        $resourceFactory = $this->createResourceFactory($imageManager, $content, limits: $limits);

        Assert::same($image, $resourceFactory->createResource($this->createPathInfo())->getSource());
    }

    public function getImagesWithinLimitsData(): array
    {
        $images = new TestImages();

        return [
            'max size' => ['gd', $images->pngHeader(5000, 5000)],
            'max frames' => ['imagick', $images->animatedGif(100)],
            'max pixels' => ['imagick', $images->animatedGif(50), ['maxPixels' => 50]],
            # GD decodes the first frame only
            'frames are not counted for GD' => ['gd', $images->animatedGif(500)],
            'JPEG within limits' => ['gd', $images->jpegHeader(5000, 5000)],
            # the bigger size is checked, a different size within the limits is not refused
            'JPEG with a decoy frame within limits' => ['gd', $images->jpegWithDecoyFrame(4000, 200)],
            # a frame header in APP1 (a thumbnail in EXIF) is skipped by its length
            'JPEG with a frame in APP1' => ['gd', $images->jpegWithFrameInApp1(100, 100, 20000, 20000)],
            'JPEG (Imagick)' => ['imagick', $images->image('jpeg')],
            'PNG (68publishers Imagick)' => ['68publishers.imagick', $images->image('png')],
        ];
    }

    /**
     * @dataProvider getDriversData
     */
    public function testImageWithUnreadableSizeShouldNotBeDecoded(string $driver): void
    {
        $imageManager = $this->createImageManager($driver);
        $imageManager->shouldNotReceive('make');

        $resourceFactory = $this->createResourceFactory($imageManager, $this->images->pngWithUnreadableHeader());

        $exception = Assert::exception(
            fn () => $resourceFactory->createResource($this->createPathInfo()),
            UnreadableImageSizeException::class,
            'Unable to read the type and the size of the image "var/www/image" from its header.',
        );
        assert($exception instanceof UnreadableImageSizeException);

        # existing catch blocks of the exception thrown for undecodable images still work
        Assert::type(FilesystemException::class, $exception);
        Assert::same('var/www/image', $exception->getLocation());
    }

    public function getDriversData(): array
    {
        return [['gd'], ['imagick'], ['68publishers.imagick']];
    }

    /**
     * @dataProvider getUncheckableImagesData
     */
    public function testImageThatIsNotSupportedShouldNotBeDecodedAlsoWithoutLimits(string $driver, string $content, string $exception, bool $recommended): void
    {
        $imageManager = $this->createImageManager($driver);
        $imageManager->shouldNotReceive('make');

        $created = Assert::exception(
            fn () => $this->createResourceFactory($imageManager, $content, recommended: $recommended)->createResource($this->createPathInfo()),
            $exception,
        );

        # existing catch blocks of the exception thrown for undecodable images still work
        Assert::type(FilesystemException::class, $created);
    }

    public function getUncheckableImagesData(): array
    {
        $images = new TestImages();
        $data = [];

        foreach ([true, false] as $recommended) {
            $suffix = $recommended ? '' : ', without limits';

            foreach ($this->getDriversData() as [$driver]) {
                $data["not an image ($driver$suffix)"] = [$driver, '... not an image ...', UnreadableImageSizeException::class, $recommended];
                $data["BMP ($driver$suffix)"] = [$driver, $images->bmpHeader(10, 10), UnsupportedImageTypeException::class, $recommended];
            }

            $data["unreadable header (gd$suffix)"] = ['gd', $images->pngWithUnreadableHeader(), UnreadableImageSizeException::class, $recommended];
            # libjpeg needs only FF D8, PHP FF D8 FF
            $data["JPEG with a byte other than FF after SOI (imagick$suffix)"] = ['imagick', "\xFF\xD8\x00" . substr($images->image('jpeg'), 2), UnreadableImageSizeException::class, $recommended];
        }

        return $data;
    }

    /**
     * @dataProvider getJpegFramesRefusedByLibjpegData
     */
    public function testJpegWithoutFrameReadAsLibjpegReadsShouldNotBeDecoded(string $content): void
    {
        $imageManager = $this->createImageManager('gd');
        $imageManager->shouldNotReceive('make');

        Assert::exception(
            fn () => $this->createResourceFactory($imageManager, $content)->createResource($this->createPathInfo()),
            UnreadableImageSizeException::class,
        );
    }

    public function getJpegFramesRefusedByLibjpegData(): array
    {
        $images = new TestImages();
        $decoy = static fn (string $real): string => "\xFF\xD8\xFF\x00" . pack('n', strlen($real) + 2) . $real . substr($images->jpegHeader(8, 8), 2);

        return [
            # getimagesize() finds the frame after "FF 00", libjpeg refuses a DQT with a length below 2 before it
            'DQT with a length below 2' => [$decoy("\xFF\xDB\x00\x01")],
            'SOS before the frame' => [$decoy("\xFF\xDA\x00\x02")],
            'EOI before the frame' => [$decoy("\xFF\xD9")],
            'second SOI' => [$decoy("\xFF\xD8")],
        ];
    }

    /**
     * @dataProvider getUnlimitedImagesData
     */
    public function testNothingShouldBeCheckedWithoutConfiguredLimits(string $driver, string $content): void
    {
        $image = $this->createImage();
        $imageManager = $this->createImageManager($driver);

        # the same as 2.0 without limits
        $imageManager->shouldReceive('make')->once()->andReturn($image);

        $resourceFactory = $this->createResourceFactory($imageManager, $content, recommended: false);

        Assert::same($image, $resourceFactory->createResource($this->createPathInfo())->getSource());
    }

    public function getUnlimitedImagesData(): array
    {
        $images = new TestImages();

        return [
            'PNG 20000×20000' => ['gd', $images->pngHeader(20000, 20000)],
            'GIF 500 frames' => ['imagick', $images->animatedGif(500)],
            'GIF logical screen' => ['68publishers.imagick', $images->gifWithLogicalScreen(65535, 65535)],
            'JPEG with a decoy frame' => ['gd', $images->jpegWithDecoyFrame(20000, 20000)],
        ];
    }

    /**
     * @dataProvider getSingleLimitsData
     */
    public function testEachLimitShouldWorkIndependently(array $limits, string $content, ?string $exceededLimit): void
    {
        $image = $this->createImage();
        $imageManager = $this->createImageManager('imagick');
        $resourceFactory = $this->createResourceFactory($imageManager, $content, recommended: false, limits: $limits);

        if (null === $exceededLimit) {
            $imageManager->shouldReceive('make')->zeroOrMoreTimes()->andReturn($image);

            $this->assertDecoderReached(fn () => $resourceFactory->createResource($this->createPathInfo()));

            return;
        }

        $imageManager->shouldNotReceive('make');

        $exception = Assert::exception(
            fn () => $resourceFactory->createResource($this->createPathInfo()),
            ImageLimitExceededException::class,
        );
        assert($exception instanceof ImageLimitExceededException);
        Assert::same($exceededLimit, $exception->getLimit());
    }

    public function getSingleLimitsData(): array
    {
        $images = new TestImages();
        $wide = $images->pngHeader(20000, 10);
        $tall = $images->pngHeader(10, 20000);
        $animated = $images->animatedGif(500);

        return [
            'width only, wide' => [['maxWidth' => 100], $wide, 'max_width'],
            'width only, tall' => [['maxWidth' => 100], $tall, null],
            'width only, animated' => [['maxWidth' => 100], $animated, null],
            'height only, tall' => [['maxHeight' => 100], $tall, 'max_height'],
            'height only, wide' => [['maxHeight' => 100], $wide, null],
            'frames only, animated' => [['maxFrames' => 100], $animated, 'max_frames'],
            'frames only, wide' => [['maxFrames' => 100], $wide, null],
            'pixels only, wide' => [['maxPixels' => 199_999], $wide, 'max_pixels'],
            'pixels only, animated' => [['maxPixels' => 499], $animated, 'max_pixels'],
            'pixels only, small' => [['maxPixels' => 500], $animated, null],
        ];
    }

    public function testLimitsShouldBeCheckedForLocalFile(): void
    {
        $imageManager = $this->createImageManager('imagick');
        $imageManager->shouldNotReceive('make');

        $resourceFactory = $this->createResourceFactory($imageManager, '');
        $filename = $this->createFile($this->images->animatedGif(500));

        Assert::exception(
            fn () => $resourceFactory->createResourceFromFile($this->createPathInfo(), $filename),
            ImageLimitExceededException::class,
            "Image \"$filename\" exceeds the limit max_frames, 101 is greater than 100.",
        );
    }

    public function testLimitsShouldBeCheckedForFileBasedPsrStream(): void
    {
        $imageManager = $this->createImageManager('gd');
        $imageManager->shouldNotReceive('make');

        $resourceFactory = $this->createResourceFactory($imageManager, '');
        $filename = $this->createFile($this->images->gifWithLogicalScreen(65535, 65535));
        $stream = new Stream(fopen($filename, 'rb'));

        Assert::exception(
            fn () => $resourceFactory->createResourceFromPsrStream($this->createPathInfo(), $stream),
            ImageLimitExceededException::class,
            "Image \"$filename\" exceeds the limit max_width, 65535 is greater than 5000.",
        );
    }

    /**
     * @dataProvider getLimitsData
     */
    public function testCheckedFileShouldBeDecodedForPsrStream(bool $recommended): void
    {
        $image = Mockery::mock(Image::class);
        $imageManager = $this->createImageManager('gd');
        $filename = $this->createFile($this->images->pngHeader(100, 100));
        # a decorated stream returns other bytes than the file at its uri
        $stream = new LimitStream(new Stream(fopen($filename, 'rb')), 10, 5);

        $imageManager->shouldReceive('make')
            ->once()
            # the type of the content is checked also without limits
            ->with($filename)
            ->andReturn($image);

        $resource = $this->createResourceFactory($imageManager, '', recommended: $recommended)->createResourceFromPsrStream($this->createPathInfo(), $stream);

        Assert::same($image, $resource->getSource());
    }

    public function getLimitsData(): array
    {
        return [[true], [false]];
    }

    public function testStringThatIsNotFileShouldBeRejectedWithLimits(): void
    {
        $imageManager = $this->createImageManager('gd');
        $imageManager->shouldNotReceive('make');
        $content = $this->images->pngHeader(20000, 20000);

        Assert::exception(
            fn () => $this->createResourceFactory($imageManager, '')->createResourceFromFile($this->createPathInfo(), $content),
            FilesystemException::class,
            'Unable to create image from a string that is neither a local file nor a URL when the image limits are set.',
        );
    }

    public function testStringThatIsNotFileShouldBeDecodedWithoutLimits(): void
    {
        $image = Mockery::mock(Image::class);
        $imageManager = $this->createImageManager('gd');
        $content = 'data:image/png;base64,iVBORw0KGgo=';

        # the same as 2.0
        $imageManager->shouldReceive('make')->once()->with($content)->andReturn($image);

        Assert::same($image, $this->createResourceFactory($imageManager, '', recommended: false)->createResourceFromFile($this->createPathInfo(), $content)->getSource());
    }

    public function testImageWithManyFramesShouldBeCheckedQuicklyWithoutMaxFrames(): void
    {
        $image = $this->createImage();
        $imageManager = $this->createImageManager('imagick');
        $imageManager->shouldReceive('make')->once()->andReturn($image);
        $resourceFactory = $this->createResourceFactory($imageManager, $this->images->animatedGif(20_000), recommended: false, limits: ['maxWidth' => 5000, 'maxPixels' => 50_000_000]);
        $start = microtime(true);

        Assert::same($image, $resourceFactory->createResource($this->createPathInfo())->getSource());
        $elapsed = microtime(true) - $start;

        # the sizes of the frames are not read without max_frames (about a minute for 20 000 frames), a generous bound for shared CI runners
        Assert::true(30.0 > $elapsed, "Checked in $elapsed s.");
    }

    public function testPixelsOverPhpIntMaxShouldBeReported(): void
    {
        $imageManager = $this->createImageManager('gd');
        $imageManager->shouldNotReceive('make');

        # 4294967295 × 4294967295 is more than PHP_INT_MAX
        $exception = Assert::exception(
            fn () => $this->createResourceFactory($imageManager, $this->images->pngHeader(4294967295, 4294967295), recommended: false, limits: ['maxPixels' => 1000])
                ->createResource($this->createPathInfo()),
            ImageLimitExceededException::class,
        );
        assert($exception instanceof ImageLimitExceededException);

        Assert::same(ImageLimitExceededException::LIMIT_PIXELS, $exception->getLimit());
        Assert::same(PHP_INT_MAX, $exception->getActual());
    }

    public function testIncompleteReadOfSourceShouldNotBeDecoded(): void
    {
        $imageManager = $this->createImageManager('gd');
        $imageManager->shouldNotReceive('make');
        $filesystem = Mockery::instanceMock($this->createFilesystem($this->images->pngHeader(100, 100)));
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, '... part of the content ...');
        rewind($stream);

        # e.g. an interrupted download from S3
        $filesystem->shouldReceive('readStream')->once()->with('source://var/www/image')->andReturn($stream);
        $resourceFactory = new ResourceFactory($filesystem, $imageManager, Mockery::mock(ModifierFacadeInterface::class), $this->createConfig(), new ImageLimits());

        $tmpFiles = $this->countTmpFiles();

        $exception = Assert::exception(
            fn () => $resourceFactory->createResource($this->createPathInfo()),
            FilesystemException::class,
            'Unable to read the whole file "var/www/image", 27 of 33 B read.',
        );
        Assert::null($exception->getPrevious());
        Assert::same($tmpFiles, $this->countTmpFiles());
    }

    public function testIncompleteReadOfPsrStreamShouldNotBeDecoded(): void
    {
        $imageManager = $this->createImageManager('gd');
        $imageManager->shouldNotReceive('make');
        $stream = FnStream::decorate(Utils::streamFor('... part of the content ...'), [
            'getSize' => static fn (): int => 1000,
        ]);

        Assert::exception(
            fn () => $this->createResourceFactory($imageManager, '')->createResourceFromPsrStream($this->createPathInfo(), $stream),
            FilesystemException::class,
            'Unable to read the whole file "%a%", 27 of 1000 B read.',
        );
    }

    public function testPartiallyReadPsrStreamShouldBeCopiedFromItsPosition(): void
    {
        $image = Mockery::mock(Image::class);
        $imageManager = $this->createImageManager('gd');
        $imageManager->shouldReceive('make')->once()->andReturn($image);
        # a non-seekable stream with the image after a prefix the caller already read
        $stream = new NoSeekStream(Utils::streamFor('PREFIX' . $this->images->pngHeader(100, 100)));
        $stream->read(6);

        Assert::same($image, $this->createResourceFactory($imageManager, '')->createResourceFromPsrStream($this->createPathInfo(), $stream)->getSource());
    }

    public function testPsrStreamWithUnknownPositionShouldNotBeCheckedForSize(): void
    {
        $image = Mockery::mock(Image::class);
        $imageManager = $this->createImageManager('gd');
        $imageManager->shouldReceive('make')->once()->andReturn($image);
        $stream = FnStream::decorate(Utils::streamFor($this->images->pngHeader(100, 100)), [
            'isSeekable' => static fn (): bool => false,
            'tell' => static fn (): int => throw new RuntimeException('Unable to determine the position.'),
            'getSize' => static fn (): int => 1000,
        ]);

        Assert::same($image, $this->createResourceFactory($imageManager, '')->createResourceFromPsrStream($this->createPathInfo(), $stream)->getSource());
    }

    public function testLimitsShouldNotBeCheckedWithoutLimits(): void
    {
        $image = $this->createImage();
        $imageManager = $this->createImageManager('gd');

        $imageManager->shouldReceive('make')
            ->once()
            ->andReturn($image);

        $resourceFactory = new ResourceFactory(
            $this->createFilesystem($this->images->pngHeader(20000, 20000)),
            $imageManager,
            Mockery::mock(ModifierFacadeInterface::class),
            $this->createConfig(),
        );

        Assert::same($image, $resourceFactory->createResource($this->createPathInfo())->getSource());
    }

    /**
     * @dataProvider getImagickDriversData
     */
    public function testImageMagickShouldReadTheFormatPhpDetected(string $driver): void
    {
        $image = $this->createImage();
        $imageManager = $this->createImageManager($driver);

        # a font for ImageMagick by its magic bytes at an offset, a 64×48 JPEG for PHP
        $content = $this->images->jpegWithApp1("%!PS-AdobeFont-1.0: X 001\n" . str_repeat("\x00", 32));

        $imageManager->shouldReceive('make')
            ->once()
            ->with(Mockery::on(static fn (mixed $imagick): bool => $imagick instanceof Imagick
                && 'JPEG' === $imagick->getImageFormat() && 64 === $imagick->getImageWidth() && 48 === $imagick->getImageHeight()))
            ->andReturn($image);

        Assert::same($image, $this->createResourceFactory($imageManager, $content)->createResource($this->createPathInfo())->getSource());
    }

    /**
     * @dataProvider getImagickDriversData
     */
    public function testImageMagickShouldNotDecodeOtherFormatThanPhpDetected(string $driver): void
    {
        $imageManager = $this->createImageManager($driver);
        $imageManager->shouldNotReceive('make');

        # a PNG with the signature of a JPEG: PHP reads a JPEG header, ImageMagick would read the PNG after it
        $content = $this->images->jpegHeader(64, 48) . $this->images->image('png');

        $exception = Assert::exception(
            fn () => $this->createResourceFactory($imageManager, $content, recommended: false)->createResource($this->createPathInfo()),
            FilesystemException::class,
        );

        Assert::type(NotReadableException::class, $exception->getPrevious());
    }

    public function getImagickDriversData(): array
    {
        return [['imagick'], ['68publishers.imagick']];
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        Mockery::close();
    }

    /**
     * The content passed the checks: a header-only fixture is either decoded by the mock or refused by the real ImageMagick read.
     */
    private function assertDecoderReached(callable $create): void
    {
        try {
            $create();
        } catch (FilesystemException $e) {
            Assert::type(NotReadableException::class, $e->getPrevious());
        }
    }

    private function createImage(): Image&MockInterface
    {
        $image = Mockery::mock(Image::class);
        $image->shouldReceive('setFileInfoFromPath')->zeroOrMoreTimes();

        return $image;
    }

    private function countTmpFiles(): int
    {
        Assert::contains('ImageStorageTest', sys_get_temp_dir());

        return count(glob(sys_get_temp_dir() . '/68Publishers_ImageStorage*') ?: []);
    }

    private function createImageManager(string $driver): ImageManager&MockInterface
    {
        $imageManager = Mockery::mock(ImageManager::class);
        $imageManager->config = [
            'driver' => '68publishers.imagick' === $driver ? new SixtyEightPublishersImagickDriver() : $driver,
        ];

        return $imageManager;
    }

    /**
     * @param array<string, int|null> $limits overrides of the limits recommended in README
     */
    private function createResourceFactory(ImageManager $imageManager, string $content, bool $recommended = true, array $limits = []): ResourceFactory
    {
        $defaults = $recommended ? ['maxWidth' => 5000, 'maxHeight' => 5000, 'maxFrames' => 100, 'maxPixels' => 50_000_000] : [];

        return new ResourceFactory(
            $this->createFilesystem($content),
            $imageManager,
            Mockery::mock(ModifierFacadeInterface::class),
            $this->createConfig(),
            new ImageLimits(...array_merge($defaults, $limits)),
        );
    }

    private function createPathInfo(): FilePathInfoInterface
    {
        $pathInfo = Mockery::mock(FilePathInfoInterface::class);

        $pathInfo->shouldReceive('getPath')
            ->withNoArgs()
            ->andReturn('var/www/image');

        return $pathInfo;
    }

    private function createFile(string $content): string
    {
        $filename = (string) tempnam(sys_get_temp_dir(), 'ImageStorageTest');
        file_put_contents($filename, $content);

        return $this->files[] = $filename;
    }

    private function createConfig(): ConfigInterface
    {
        $config = Mockery::mock(ConfigInterface::class);

        $config->shouldReceive('offsetExists')
            ->with(Config::ENCODE_QUALITY)
            ->andReturn(false);

        return $config;
    }

    private function createFilesystem(string $content): MountManager
    {
        $fs = new Filesystem(new InMemoryFilesystemAdapter());
        $fs->write('var/www/image', $content);

        return new MountManager([
            'source' => $fs,
        ]);
    }
}

(new ResourceFactoryLimitsTest())->run();
