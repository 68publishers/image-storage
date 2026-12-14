<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\Resource;

use Exception;
use GuzzleHttp\Psr7\BufferStream;
use GuzzleHttp\Psr7\Stream;
use Intervention\Image\Image;
use Intervention\Image\ImageManager;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException as LeagueFilesystemExceptionInterface;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\MountManager;
use League\Flysystem\UnableToReadFile;
use Mockery;
use SixtyEightPublishers\FileStorage\Config\ConfigInterface;
use SixtyEightPublishers\FileStorage\Exception\FileNotFoundException;
use SixtyEightPublishers\FileStorage\Exception\FilesystemException;
use SixtyEightPublishers\FileStorage\PathInfoInterface as FilePathInfoInterface;
use SixtyEightPublishers\ImageStorage\Config\Config;
use SixtyEightPublishers\ImageStorage\Modifier\Facade\ModifierFacadeInterface;
use SixtyEightPublishers\ImageStorage\PathInfoInterface as ImagePathInfoInterface;
use SixtyEightPublishers\ImageStorage\Resource\ImageResource;
use SixtyEightPublishers\ImageStorage\Resource\ResourceFactory;
use SixtyEightPublishers\ImageStorage\Resource\ResourceInterface;
use SixtyEightPublishers\ImageStorage\Resource\TmpFileImageResource;
use SixtyEightPublishers\ImageStorage\Tests\Fixtures\TestImages;
use Tester\Assert;
use Tester\TestCase;
use function file_exists;
use function file_get_contents;

require __DIR__ . '/../bootstrap.php';

final class ResourceFactoryTest extends TestCase
{
    public function testExceptionShouldBeThrownIfFileNotExists(): void
    {
        $imageManager = Mockery::mock(ImageManager::class);
        $modifierFacade = Mockery::mock(ModifierFacadeInterface::class);
        $pathInfo = Mockery::mock(FilePathInfoInterface::class);

        $pathInfo->shouldReceive('getPath')
            ->once()
            ->withNoArgs()
            ->andReturn('var/www/file');

        $resourceFactory = new ResourceFactory($this->createFilesystem(), $imageManager, $modifierFacade, $this->createConfig());

        Assert::exception(
            static fn () => $resourceFactory->createResource($pathInfo),
            FileNotFoundException::class,
            'File "var/www/file" not found.',
        );
    }

    public function testExceptionShouldBeThrownIfFilesystemIsUnableToRead(): void
    {
        $imageManager = Mockery::mock(ImageManager::class);
        $modifierFacade = Mockery::mock(ModifierFacadeInterface::class);
        $pathInfo = Mockery::mock(FilePathInfoInterface::class);

        $pathInfo->shouldReceive('getPath')
            ->once()
            ->withNoArgs()
            ->andReturn('var/www/file');

        $filesystem = $this->createFilesystem([
            'var/www/file' => '... image content ...',
        ]);
        $filesystem = Mockery::instanceMock($filesystem);

        $filesystem->shouldReceive('readStream')
            ->once()
            ->with('source://var/www/file')
            ->andThrows(UnableToReadFile::fromLocation('var/www/file', 'test'));

        $resourceFactory = new ResourceFactory($filesystem, $imageManager, $modifierFacade, $this->createConfig());

        Assert::exception(
            static fn () => $resourceFactory->createResource($pathInfo),
            FilesystemException::class,
            'Unable to read file "var/www/file".',
        );
    }

    public function testExceptionShouldBeThrownISomeFilesystemExceptionIsThrown(): void
    {
        $imageManager = Mockery::mock(ImageManager::class);
        $modifierFacade = Mockery::mock(ModifierFacadeInterface::class);
        $pathInfo = Mockery::mock(FilePathInfoInterface::class);

        $pathInfo->shouldReceive('getPath')
            ->once()
            ->withNoArgs()
            ->andReturn('var/www/file');

        $filesystem = $this->createFilesystem([
            'var/www/file' => '... image content ...',
        ]);
        $filesystem = Mockery::instanceMock($filesystem);

        $filesystem->shouldReceive('readStream')
            ->once()
            ->with('source://var/www/file')
            ->andThrows(new class('test') extends Exception implements LeagueFilesystemExceptionInterface {
            });

        $resourceFactory = new ResourceFactory($filesystem, $imageManager, $modifierFacade, $this->createConfig());

        Assert::exception(
            static fn () => $resourceFactory->createResource($pathInfo),
            FilesystemException::class,
            'test',
        );
    }

    public function testResourceShouldBeCreatedFromFilePathInfo(): void
    {
        $imageManager = Mockery::mock(ImageManager::class);
        $modifierFacade = Mockery::mock(ModifierFacadeInterface::class);
        $pathInfo = Mockery::mock(FilePathInfoInterface::class);
        $image = Mockery::mock(Image::class);
        # the content must be an image of a supported type
        $content = (new TestImages())->pngHeader(10, 10);

        $pathInfo->shouldReceive('getPath')
            ->once()
            ->withNoArgs()
            ->andReturn('var/www/file');

        $imageManager->shouldReceive('make')
            ->once()
            ->with(Mockery::type('string'))
            ->andReturnUsing(static function (string $filename) use ($image, $content) {
                Assert::true(file_exists($filename));
                Assert::same($content, file_get_contents($filename));

                return $image;
            });

        $filesystem = $this->createFilesystem([
            'var/www/file' => $content,
        ]);

        $resourceFactory = new ResourceFactory($filesystem, $imageManager, $modifierFacade, $this->createConfig());
        /** @var ResourceInterface $resource */
        $resource = $resourceFactory->createResource($pathInfo);

        Assert::type(TmpFileImageResource::class, $resource);
        Assert::same($pathInfo, $resource->getPathInfo());
        Assert::same($image, $resource->getSource());
        Assert::match('/tmp/68Publishers_ImageStorage%a%', $resource->getLocalFilename());
    }

    public function testResourceShouldBeCreatedFromImagePathInfoWithoutModifiers(): void
    {
        $imageManager = Mockery::mock(ImageManager::class);
        $modifierFacade = Mockery::mock(ModifierFacadeInterface::class);
        $pathInfo = Mockery::mock(ImagePathInfoInterface::class);
        $image = Mockery::mock(Image::class);
        # the content must be an image of a supported type
        $content = (new TestImages())->pngHeader(10, 10);

        $pathInfo->shouldReceive('getPath')
            ->once()
            ->withNoArgs()
            ->andReturn('var/www/file');

        $pathInfo->shouldReceive('getModifiers')
            ->once()
            ->withNoArgs()
            ->andReturn(null);

        $imageManager->shouldReceive('make')
            ->once()
            ->with(Mockery::type('string'))
            ->andReturnUsing(static function (string $filename) use ($image, $content) {
                Assert::true(file_exists($filename));
                Assert::same($content, file_get_contents($filename));

                return $image;
            });

        $filesystem = $this->createFilesystem([
            'var/www/file' => $content,
        ]);

        $resourceFactory = new ResourceFactory($filesystem, $imageManager, $modifierFacade, $this->createConfig());
        /** @var ResourceInterface $resource */
        $resource = $resourceFactory->createResource($pathInfo);

        Assert::type(TmpFileImageResource::class, $resource);
        Assert::same($pathInfo, $resource->getPathInfo());
        Assert::same($image, $resource->getSource());
        Assert::match('/tmp/68Publishers_ImageStorage%a%', $resource->getLocalFilename());
    }

    public function testResourceShouldBeCreatedFromImagePathInfoWithModifiers(): void
    {
        $imageManager = Mockery::mock(ImageManager::class);
        $modifierFacade = Mockery::mock(ModifierFacadeInterface::class);
        $pathInfo = Mockery::mock(ImagePathInfoInterface::class);
        $modifiedPathInfo = Mockery::mock(ImagePathInfoInterface::class);
        $image = Mockery::mock(Image::class);
        # the content must be an image of a supported type
        $content = (new TestImages())->pngHeader(10, 10);

        $pathInfo->shouldReceive('getModifiers')
            ->once()
            ->withNoArgs()
            ->andReturn(['w' => 150]);

        $pathInfo->shouldReceive('withModifiers')
            ->once()
            ->with(null)
            ->andReturn($modifiedPathInfo);

        $modifiedPathInfo->shouldReceive('getPath')
            ->once()
            ->withNoArgs()
            ->andReturn('var/www/file');

        $imageManager->shouldReceive('make')
            ->once()
            ->with(Mockery::type('string'))
            ->andReturnUsing(static function (string $filename) use ($image, $content) {
                Assert::true(file_exists($filename));
                Assert::same($content, file_get_contents($filename));

                return $image;
            });

        $filesystem = $this->createFilesystem([
            'var/www/file' => $content,
        ]);

        $resourceFactory = new ResourceFactory($filesystem, $imageManager, $modifierFacade, $this->createConfig());
        /** @var ResourceInterface $resource */
        $resource = $resourceFactory->createResource($pathInfo);

        Assert::type(TmpFileImageResource::class, $resource);
        Assert::same($pathInfo, $resource->getPathInfo());
        Assert::same($image, $resource->getSource());
        Assert::match('/tmp/68Publishers_ImageStorage%a%', $resource->getLocalFilename());
    }

    public function testResourceShouldBeCreatedFromLocalFile(): void
    {
        $imageManager = Mockery::mock(ImageManager::class);
        $modifierFacade = Mockery::mock(ModifierFacadeInterface::class);
        $pathInfo = Mockery::mock(FilePathInfoInterface::class);
        $image = Mockery::mock(Image::class);

        $imageManager->shouldReceive('make')
            ->once()
            ->with('filename')
            ->andReturn($image);

        $resourceFactory = new ResourceFactory($this->createFilesystem(), $imageManager, $modifierFacade, $this->createConfig());
        /** @var ResourceInterface $resource */
        $resource = $resourceFactory->createResourceFromFile($pathInfo, 'filename');

        Assert::type(ImageResource::class, $resource);
        Assert::same($pathInfo, $resource->getPathInfo());
        Assert::same($image, $resource->getSource());
        Assert::same('filename', $resource->getLocalFilename());
    }

    public function testResourceShouldBeCreatedFromFileBasedPsrStream(): void
    {
        $imageManager = Mockery::mock(ImageManager::class);
        $modifierFacade = Mockery::mock(ModifierFacadeInterface::class);
        $pathInfo = Mockery::mock(FilePathInfoInterface::class);
        $image = Mockery::mock(Image::class);

        $handle = fopen(__DIR__ . '/../resources/images/logo.png', 'r+');
        $stream = new Stream($handle);

        # the file at the uri of the stream is checked and decoded
        $imageManager->shouldReceive('make')
            ->once()
            ->with(__DIR__ . '/../resources/images/logo.png')
            ->andReturn($image);

        try {
            $resourceFactory = new ResourceFactory($this->createFilesystem(), $imageManager, $modifierFacade, $this->createConfig());
            /** @var ResourceInterface $resource */
            $resource = $resourceFactory->createResourceFromPsrStream($pathInfo, $stream);

            Assert::type(ImageResource::class, $resource);
            Assert::same($pathInfo, $resource->getPathInfo());
            Assert::same($image, $resource->getSource());
            Assert::same(__DIR__ . '/../resources/images/logo.png', $resource->getLocalFilename());
        } finally {
            $stream->close();
        }
    }

    public function testResourceShouldBeCreatedFromBufferBasedPsrStream(): void
    {
        $imageManager = Mockery::mock(ImageManager::class);
        $modifierFacade = Mockery::mock(ModifierFacadeInterface::class);
        $pathInfo = Mockery::mock(FilePathInfoInterface::class);
        $image = Mockery::mock(Image::class);

        $stream = new BufferStream();
        $stream->write(file_get_contents(__DIR__ . '/../resources/images/logo.png'));

        $imageManager->shouldReceive('make')
            ->once()
            ->with(Mockery::type('string'))
            ->andReturn($image);

        try {
            $resourceFactory = new ResourceFactory($this->createFilesystem(), $imageManager, $modifierFacade, $this->createConfig());
            /** @var ResourceInterface $resource */
            $resource = $resourceFactory->createResourceFromPsrStream($pathInfo, $stream);

            Assert::type(ImageResource::class, $resource);
            Assert::same($pathInfo, $resource->getPathInfo());
            Assert::same($image, $resource->getSource());
            Assert::match('/tmp/68Publishers_ImageStorage%a%', $resource->getLocalFilename());
        } finally {
            $stream->close();
        }
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }

    private function createConfig(): ConfigInterface
    {
        $config = Mockery::mock(ConfigInterface::class);

        # the resource reads the encode quality from the config; falling back to the default is enough here
        $config->shouldReceive('offsetExists')
            ->with(Config::ENCODE_QUALITY)
            ->andReturn(false);

        return $config;
    }

    private function createFilesystem(array $files = []): MountManager
    {
        $fs = new Filesystem(
            new InMemoryFilesystemAdapter(),
        );

        foreach ($files as $filename => $content) {
            $fs->write($filename, $content);
        }

        return new MountManager([
            'source' => $fs,
        ]);
    }
}

(new ResourceFactoryTest())->run();
