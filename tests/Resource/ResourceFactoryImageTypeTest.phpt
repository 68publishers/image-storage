<?php

/**
 * @testCase
 */

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\Resource;

use Imagick;
use ImagickException;
use Intervention\Image\Exception\NotReadableException;
use Intervention\Image\Image;
use Intervention\Image\ImageManager;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\MountManager;
use Mockery;
use Mockery\MockInterface;
use Nette\Utils\FileSystem as NetteFileSystem;
use SixtyEightPublishers\FileStorage\Config\ConfigInterface;
use SixtyEightPublishers\FileStorage\Exception\FilesystemException;
use SixtyEightPublishers\FileStorage\PathInfoInterface as FilePathInfoInterface;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\Imagick\Driver as SixtyEightPublishersImagickDriver;
use SixtyEightPublishers\ImageStorage\Config\Config;
use SixtyEightPublishers\ImageStorage\Config\ImageLimits;
use SixtyEightPublishers\ImageStorage\Exception\UnreadableImageSizeException;
use SixtyEightPublishers\ImageStorage\Exception\UnsupportedImageTypeException;
use SixtyEightPublishers\ImageStorage\Helper\SupportedType;
use SixtyEightPublishers\ImageStorage\Modifier\Facade\ModifierFacadeInterface;
use SixtyEightPublishers\ImageStorage\Resource\ResourceFactory;
use SixtyEightPublishers\ImageStorage\Tests\Fixtures\TestImages;
use Tester\Assert;
use Tester\TestCase;
use function array_combine;
use function array_map;
use function chdir;
use function file_put_contents;
use function getcwd;
use function mkdir;
use function str_repeat;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;
use const PHP_VERSION_ID;

require __DIR__ . '/../bootstrap.php';

/**
 * The type of the content and the coder of ImageMagick. Each method runs in its own process (@testCase): once ImageMagick
 * has read a JPEG in a process, it detects the content of the font below as a JPEG by itself.
 */
final class ResourceFactoryImageTypeTest extends TestCase
{
    private TestImages $images;

    /** @var array<string, string> */
    private array $supportedTypes;

    protected function setUp(): void
    {
        $this->images = new TestImages();
        $extensions = SupportedType::getSupportedExtensions();
        $this->supportedTypes = (array) array_combine($extensions, array_map(SupportedType::getTypeByExtension(...), $extensions));
    }

    /**
     * @dataProvider getImagickDriversData
     */
    public function testImageMagickShouldReadTheFormatPhpDetected(string $driver): void
    {
        $content = $this->fontInJpeg();
        $image = $this->createImage();
        $imageManager = $this->createImageManager($driver);

        $imageManager->shouldReceive('make')
            ->once()
            ->with(Mockery::on(static fn (mixed $imagick): bool => $imagick instanceof Imagick
                && 'JPEG' === $imagick->getImageFormat() && 64 === $imagick->getImageWidth() && 48 === $imagick->getImageHeight()))
            ->andReturn($image);

        Assert::same($image, $this->createResourceFactory($imageManager, $content, false)->createResource($this->createPathInfo())->getSource());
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
            fn () => $this->createResourceFactory($imageManager, $content, false)->createResource($this->createPathInfo()),
            FilesystemException::class,
        );

        Assert::type(NotReadableException::class, $exception->getPrevious());
    }

    /**
     * @dataProvider getSpecialNamesData
     */
    public function testImageMagickShouldReadFileWithSpecialCharactersInItsName(string $name): void
    {
        # ImageMagick reads "photo.jpg[0]" as the frame 0 of "photo.jpg" if that file exists
        $dir = sys_get_temp_dir() . '/' . uniqid('ImageStorageTest', true);
        mkdir($dir);
        file_put_contents($dir . '/photo.jpg', $this->images->image('jpeg', 10, 10));
        file_put_contents($dir . '/' . $name, $this->images->image('jpeg'));
        $image = $this->createImage();
        $imageManager = $this->createImageManager('imagick');
        $imageManager->shouldReceive('make')
            ->once()
            ->with(Mockery::on(static fn (mixed $imagick): bool => $imagick instanceof Imagick && 64 === $imagick->getImageWidth()))
            ->andReturn($image);

        try {
            Assert::same($image, $this->createResourceFactory($imageManager, '', false)->createResourceFromFile($this->createPathInfo(), $dir . '/' . $name)->getSource());
        } finally {
            NetteFileSystem::delete($dir);
        }
    }

    public function testImageMagickShouldReadFileWithRelativeNameEndingWithBracket(): void
    {
        # the temporary link is in another directory than the working one, a relative target would resolve from there
        $dir = sys_get_temp_dir() . '/' . uniqid('ImageStorageTest', true);
        mkdir($dir . '/images', 0777, true);
        file_put_contents($dir . '/images/photo.jpg', $this->images->image('jpeg', 10, 10));
        file_put_contents($dir . '/images/photo.jpg[0]', $this->images->image('jpeg'));
        $image = $this->createImage();
        $imageManager = $this->createImageManager('imagick');
        $imageManager->shouldReceive('make')
            ->once()
            ->with(Mockery::on(static fn (mixed $imagick): bool => $imagick instanceof Imagick && 64 === $imagick->getImageWidth()))
            ->andReturn($image);
        $cwd = (string) getcwd();
        chdir($dir);

        try {
            Assert::same($image, $this->createResourceFactory($imageManager, '', false)->createResourceFromFile($this->createPathInfo(), 'images/photo.jpg[0]')->getSource());
        } finally {
            chdir($cwd);
            NetteFileSystem::delete($dir);
        }
    }

    public function getSpecialNamesData(): array
    {
        return [['photo[0]:x.jpg'], ['photo.jpg[0]'], ['photo.jpg[10x10]']];
    }

    /**
     * @dataProvider getDriversData
     */
    public function testTypeShouldBeSupportedByAnyOfItsMimeTypes(string $driver): void
    {
        # getimagesize() reports image/bmp
        SupportedType::setSupportedTypes(['bmp' => 'image/x-ms-bmp']);
        $image = $this->createImage();
        $imageManager = $this->createImageManager($driver);
        $imageManager->shouldReceive('make')->once()->andReturn($image);

        Assert::same($image, $this->createResourceFactory($imageManager, $this->images->image('bmp'), false)->createResource($this->createPathInfo())->getSource());
    }

    public function testWbmpShouldBeReadByItsCoder(): void
    {
        SupportedType::setSupportedTypes(['wbmp' => 'image/vnd.wap.wbmp']);
        $image = $this->createImage();
        $imageManager = $this->createImageManager('imagick');
        $imageManager->shouldReceive('make')
            ->once()
            ->with(Mockery::on(static fn (mixed $imagick): bool => $imagick instanceof Imagick && 'WBMP' === $imagick->getImageFormat()))
            ->andReturn($image);

        Assert::same($image, $this->createResourceFactory($imageManager, $this->images->image('wbmp'), false)->createResource($this->createPathInfo())->getSource());
    }

    public function testTypeOutsideOfRasterTypesShouldBeRefusedAlsoIfSupported(): void
    {
        SupportedType::setSupportedTypes(['svg' => 'image/svg+xml']);
        $imageManager = $this->createImageManager('imagick');
        $imageManager->shouldNotReceive('make');
        $content = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>';
        $exception = 80500 > PHP_VERSION_ID ? UnreadableImageSizeException::class : UnsupportedImageTypeException::class;

        Assert::exception(
            fn () => $this->createResourceFactory($imageManager, $content, false)->createResource($this->createPathInfo()),
            $exception,
        );
    }

    public function getImagickDriversData(): array
    {
        return [['imagick'], ['68publishers.imagick']];
    }

    public function getDriversData(): array
    {
        return [['gd'], ['imagick'], ['68publishers.imagick']];
    }

    protected function tearDown(): void
    {
        SupportedType::setSupportedTypes($this->supportedTypes);
        Mockery::close();
    }

    /**
     * A 64×48 JPEG for PHP, a font for ImageMagick by its magic bytes at an offset. Without the coder given, ImageMagick must
     * not read it as a JPEG (it does once it has read a JPEG in the process), otherwise the test would pass without it.
     */
    private function fontInJpeg(): string
    {
        $content = $this->images->jpegWithApp1("%!PS-AdobeFont-1.0: X 001\n" . str_repeat("\x00", 32));
        $filename = (string) tempnam(sys_get_temp_dir(), 'ImageStorageTest');
        file_put_contents($filename, $content);

        try {
            $imagick = new Imagick();
            $imagick->pingImage($filename);
            $format = $imagick->getImageFormat();
        } catch (ImagickException) {
            # read as a font, without FreeType it fails
            $format = null;
        } finally {
            unlink($filename);
        }

        Assert::notSame('JPEG', $format, 'ImageMagick reads the content as a JPEG by itself.');

        return $content;
    }

    private function createImage(): Image&MockInterface
    {
        $image = Mockery::mock(Image::class);
        $image->shouldReceive('setFileInfoFromPath')->zeroOrMoreTimes();

        return $image;
    }

    private function createImageManager(string $driver): ImageManager&MockInterface
    {
        $imageManager = Mockery::mock(ImageManager::class);
        $imageManager->config = [
            'driver' => '68publishers.imagick' === $driver ? new SixtyEightPublishersImagickDriver() : $driver,
        ];

        return $imageManager;
    }

    private function createResourceFactory(ImageManager $imageManager, string $content, bool $limits): ResourceFactory
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write('var/www/image', $content);
        $config = Mockery::mock(ConfigInterface::class);
        $config->shouldReceive('offsetExists')->with(Config::ENCODE_QUALITY)->andReturn(false);

        return new ResourceFactory(
            new MountManager(['source' => $filesystem]),
            $imageManager,
            Mockery::mock(ModifierFacadeInterface::class),
            $config,
            $limits ? new ImageLimits(maxWidth: 100, maxHeight: 100, maxFrames: 100, maxPixels: 50_000_000) : new ImageLimits(),
        );
    }

    private function createPathInfo(): FilePathInfoInterface
    {
        $pathInfo = Mockery::mock(FilePathInfoInterface::class);
        $pathInfo->shouldReceive('getPath')->withNoArgs()->andReturn('var/www/image');

        return $pathInfo;
    }
}

(new ResourceFactoryImageTypeTest())->run();
