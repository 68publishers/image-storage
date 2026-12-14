<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\ImageServer;

use DivisionByZeroError;
use ImagickException;
use Intervention\Image\Exception\NotReadableException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\MountManager;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToWriteFile;
use Mockery;
use Mockery\MockInterface;
use Nette\Http\IRequest;
use Nette\Http\IResponse;
use Nette\Utils\FileSystem as NetteFileSystem;
use Nette\Utils\Helpers;
use SixtyEightPublishers\FileStorage\Config\ConfigInterface;
use SixtyEightPublishers\FileStorage\Exception\FileNotFoundException;
use SixtyEightPublishers\FileStorage\Exception\FilesystemException;
use SixtyEightPublishers\FileStorage\Exception\PathInfoException;
use SixtyEightPublishers\ImageStorage\Bridge\Nette\ImageServer\ErrorResponse;
use SixtyEightPublishers\ImageStorage\Bridge\Nette\ImageServer\ResponseFactory;
use SixtyEightPublishers\ImageStorage\Exception\ImageLimitExceededException;
use SixtyEightPublishers\ImageStorage\Exception\InvalidArgumentException;
use SixtyEightPublishers\ImageStorage\Exception\InvalidStateException;
use SixtyEightPublishers\ImageStorage\Exception\ModifierException;
use SixtyEightPublishers\ImageStorage\Exception\ResponseException;
use SixtyEightPublishers\ImageStorage\Exception\SignatureException;
use SixtyEightPublishers\ImageStorage\Exception\UnreadableImageSizeException;
use SixtyEightPublishers\ImageStorage\Exception\UnsupportedImageTypeException;
use SixtyEightPublishers\ImageStorage\ImageServer\LocalImageServer;
use SixtyEightPublishers\ImageStorage\ImageServer\RequestInterface;
use SixtyEightPublishers\ImageStorage\ImageServer\ResponseFactoryInterface;
use SixtyEightPublishers\ImageStorage\ImageStorageInterface;
use SixtyEightPublishers\ImageStorage\PathInfoInterface;
use SixtyEightPublishers\ImageStorage\Resource\ResourceInterface;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Tester\Assert;
use Tester\TestCase;
use Throwable;
use function array_shift;
use function assert;
use function count;
use function explode;
use function gc_collect_cycles;
use function is_callable;
use function is_dir;
use function microtime;
use function sys_get_temp_dir;
use function time;
use function touch;
use function uniqid;

require __DIR__ . '/../bootstrap.php';

final class LocalImageServerFailuresTest extends TestCase
{
    private const VARIANT = 'path/w:100/image.png';
    private const SOURCE = 'path/image';
    private const MARKER = 'cache://path/w:100/image.png.failed';
    private const LOCK_KEY = '68publishers-image-storage:images:path/w:100/image.png';

    private ?string $tmpDir = null;

    /**
     * @dataProvider getExceptionsData
     */
    public function testExceptionShouldBeMappedToGenericResponse(Throwable $exception, int $code, string $message): void
    {
        $imageStorage = $this->createImageStorage();
        $imageStorage->shouldReceive('createResource')->once()->andThrow($exception);

        $responseException = $this->requestError($this->createServer($imageStorage));

        Assert::same($code, $responseException->getHttpCode());
        Assert::same($message, $responseException->getMessage());
        Assert::same($exception, $responseException->getPrevious());
    }

    public function getExceptionsData(): array
    {
        return [
            'invalid modifier' => [new ModifierException('Width must be a numeric value.'), 400, 'Bad request.'],
            'unknown modifier' => [new InvalidArgumentException('Modifier with the alias "foo" is not defined.'), 400, 'Bad request.'],
            'unsupported extension' => [PathInfoException::unsupportedExtension('<b>'), 400, 'Bad request.'],
            'image over the limits' => [new ImageLimitExceededException('path/image.png', ImageLimitExceededException::LIMIT_WIDTH, 65535, 5000), 400, 'Bad request.'],
            'image with an unreadable size' => [new UnreadableImageSizeException('path/image.png'), 400, 'Bad request.'],
            'image of an unsupported type' => [new UnsupportedImageTypeException('path/image.png', 'image/bmp'), 400, 'Bad request.'],
            'invalid signature' => [new SignatureException('Request contains invalid signature.'), 403, 'Forbidden.'],
            'undecodable image' => [new FilesystemException('Unable to create image "<script>alert(1)</script>".'), 500, 'Internal server error.'],
            'error' => [new DivisionByZeroError('Division by zero'), 500, 'Internal server error.'],
        ];
    }

    public function testInvalidModifierInUrlShouldBeBadRequest(): void
    {
        $imageStorage = Mockery::mock(ImageStorageInterface::class);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        $exception = new InvalidArgumentException('Unknown modifier "x".');

        $imageStorage->shouldReceive('getConfig')->andReturn($this->createConfig());
        $imageStorage->shouldReceive('getSignatureStrategy')->andReturn(null);
        $imageStorage->shouldReceive('createPathInfo')->with('path/image.png')->andReturn($pathInfo);
        $pathInfo->shouldReceive('getExtension')->andReturn('png');
        $pathInfo->shouldReceive('withEncodedModifiers')->with('x:1')->andThrow($exception);
        $imageStorage->shouldNotReceive('createResource');

        $responseException = $this->requestError($this->createServer($imageStorage), '/path/x:1/image.png');

        Assert::same(400, $responseException->getHttpCode());
        Assert::same('Bad request.', $responseException->getMessage());
        Assert::same($exception, $responseException->getPrevious());
    }

    public function testExceptionMessageShouldNotBeSentInResponse(): void
    {
        $imageStorage = $this->createImageStorage();
        $imageStorage->shouldReceive('createResource')->once()->andThrow(new FilesystemException('Unable to create image "<script>alert(1)</script>".'));

        $server = new LocalImageServer($imageStorage, new ResponseFactory());
        $response = $server->getImageResponse($this->createRequest());
        assert($response instanceof ErrorResponse);

        $headers = [];
        $httpResponse = Mockery::mock(IResponse::class);
        $httpResponse->shouldReceive('setCode')->once()->with(500)->andReturnSelf();
        $httpResponse->shouldReceive('setHeader')
            ->andReturnUsing(static function (string $name, string $value) use (&$headers, $httpResponse): IResponse {
                $headers[$name] = $value;

                return $httpResponse;
            });

        $output = Helpers::capture(static fn () => $response->send(Mockery::mock(IRequest::class), $httpResponse));

        Assert::same('{"code":500,"message":"Internal server error."}', $output);
        Assert::same([
            'Content-Type' => 'application/json; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
        ], $headers);
    }

    public function testFailedVariantShouldNotBeGeneratedAgainWithinTtl(): void
    {
        $filesystem = $this->createFilesystem();
        $imageStorage = $this->createImageStorage($filesystem);
        $server = $this->createServer($imageStorage, failedVariantTtl: 3600);

        # the source can not be decoded, it repeats
        $imageStorage->shouldReceive('createResource')->once()->andThrow(new FilesystemException('Unable to create image.', 0, new NotReadableException('Unable to read image.')));

        $firstResponseException = $this->requestError($server);
        Assert::same(500, $firstResponseException->getHttpCode());
        Assert::false($firstResponseException->isExpected());
        Assert::null($firstResponseException->getRetryAfter());
        Assert::true($filesystem->fileExists(self::MARKER));
        Assert::match($this->createMarker($filesystem, 500) . ' %d%', $filesystem->read(self::MARKER));

        # createResource() is expected once only
        $responseException = $this->requestError($server);

        Assert::same(500, $responseException->getHttpCode());
        Assert::same('Internal server error.', $responseException->getMessage());
        # logged when it happened, not again
        Assert::true($responseException->isExpected());
        Assert::type(InvalidStateException::class, $responseException->getPrevious());
        Assert::same('Generating of the image "cache://path/w:100/image.png.failed" failed recently, see the previous error.', $responseException->getPrevious()->getMessage());
    }

    /**
     * @dataProvider getTransientFailuresData
     */
    public function testTransientFailureShouldNotBeRemembered(Throwable $exception, bool $onSave): void
    {
        $filesystem = $this->createFilesystem();
        $imageStorage = $this->createImageStorage($filesystem);
        $server = $this->createServer($imageStorage, failedVariantTtl: 3600);
        $resource = Mockery::mock(ResourceInterface::class);

        if ($onSave) {
            $imageStorage->shouldReceive('createResource')->twice()->andReturn($resource);
            $imageStorage->shouldReceive('save')->twice()->with($resource)->andThrow($exception);
        } else {
            $imageStorage->shouldReceive('createResource')->twice()->andThrow($exception);
        }

        Assert::same(500, $this->requestError($server)->getHttpCode());
        Assert::false($filesystem->fileExists(self::MARKER));

        # generated again
        Assert::same(500, $this->requestError($server)->getHttpCode());
    }

    public function getTransientFailuresData(): array
    {
        return [
            'source read error' => [new FilesystemException('Unable to read file "path/image".', 0, UnableToReadFile::fromLocation('source://path/image')), false],
            'variant write error' => [new FilesystemException('Unable to write file.', 0, UnableToWriteFile::atLocation('cache://path/w:100/image.png')), true],
            'other error' => [new DivisionByZeroError('Division by zero'), true],
            # exhausted ImageMagick resources depend on the load (e.g. a full tmp directory)
            'cache resources exhausted' => [$this->createDecodingException(new ImagickException('cache resources exhausted', 445)), false],
            'resource limit' => [$this->createDecodingException(new ImagickException('time limit exceeded', 400)), false],
            'fatal resource limit' => [$this->createDecodingException(new ImagickException('memory allocation failed', 700)), false],
        ];
    }

    public function testCorruptSourceShouldBeRemembered(): void
    {
        $filesystem = $this->createFilesystem();
        $imageStorage = $this->createImageStorage($filesystem);
        $server = $this->createServer($imageStorage, failedVariantTtl: 3600);

        # CorruptImageError of ImageMagick, the same for every request
        $imageStorage->shouldReceive('createResource')->once()->andThrow($this->createDecodingException(new ImagickException('insufficient image data in file', 425)));

        Assert::same(500, $this->requestError($server)->getHttpCode());
        Assert::match($this->createMarker($filesystem, 500) . ' %d%', $filesystem->read(self::MARKER));
        Assert::same(500, $this->requestError($server)->getHttpCode());
    }

    private function createDecodingException(ImagickException $imagickException): FilesystemException
    {
        return new FilesystemException('Unable to create image "path/image".', 0, new NotReadableException('Unable to read image from path.', 0, $imagickException));
    }

    public function testFailureOfReplacedSourceShouldNotBeRemembered(): void
    {
        $filesystem = $this->createFilesystem();
        $imageStorage = $this->createImageStorage($filesystem);
        $server = $this->createServer($imageStorage, failedVariantTtl: 3600);
        $resource = Mockery::mock(ResourceInterface::class);
        $calls = 0;

        $imageStorage->shouldReceive('createResource')->twice()->andReturnUsing(function () use ($filesystem, $resource, &$calls): ResourceInterface {
            if (1 < ++$calls) {
                return $resource;
            }

            # another request replaces the source (and deletes the markers) while this one decodes the previous source
            $filesystem->write('source://' . self::SOURCE, '... a new and bigger source ...');

            throw new FilesystemException('Unable to create image.', 0, new NotReadableException('Unable to read image.'));
        });
        $imageStorage->shouldReceive('save')->once()->with($resource)->andReturn(self::VARIANT);

        Assert::same(500, $this->requestError($server)->getHttpCode());
        # the marker belongs to the previous source
        Assert::true($filesystem->fileExists(self::MARKER));
        Assert::notSame($this->createMarker($filesystem, 500), $filesystem->read(self::MARKER));

        # the replaced source is generated, the marker is deleted
        $response = $this->createServer($imageStorage, failedVariantTtl: 3600, responseFactory: $this->expectImageResponse())->getImageResponse($this->createRequest());

        Assert::same('image', $response->type);
        Assert::false($filesystem->fileExists(self::MARKER));
    }

    public function testFailedVariantShouldKeepBadRequestStatus(): void
    {
        $filesystem = $this->createFilesystem();
        $imageStorage = $this->createImageStorage($filesystem);
        $server = $this->createServer($imageStorage, failedVariantTtl: 3600);
        $resource = Mockery::mock(ResourceInterface::class);

        # e.g. a zero height computed after the image is decoded
        $imageStorage->shouldReceive('createResource')->once()->andReturn($resource);
        $imageStorage->shouldReceive('save')->once()->with($resource)->andThrow(new ModifierException('The resulting size of the image 1x0 is not valid.'));

        Assert::same(400, $this->requestError($server)->getHttpCode());
        Assert::match($this->createMarker($filesystem, 400) . ' %d%', $filesystem->read(self::MARKER));
        Assert::same(400, $this->requestError($server)->getHttpCode());
    }

    /**
     * A marker of 2.1.0 has no time, its age is the time of the file.
     *
     * @dataProvider getMarkerAgesData
     */
    public function testFailedVariantShouldBeGeneratedAgainAfterTtl(int $age, bool $generated): void
    {
        $filesystem = $this->createLocalFilesystem();
        $filesystem->write(self::MARKER, $this->createMarker($filesystem, 500));
        touch($this->tmpDir . '/path/w:100/image.png.failed', time() - $age);

        $imageStorage = $this->createImageStorage($filesystem);
        $resource = Mockery::mock(ResourceInterface::class);

        if ($generated) {
            $imageStorage->shouldReceive('createResource')->once()->andReturn($resource);
            $imageStorage->shouldReceive('save')->once()->with($resource)->andReturn(self::VARIANT);
            $response = $this->createServer($imageStorage, failedVariantTtl: 3600, responseFactory: $this->expectImageResponse())
                ->getImageResponse($this->createRequest());

            Assert::same('image', $response->type);
        } else {
            $imageStorage->shouldNotReceive('createResource');

            Assert::same(500, $this->requestError($this->createServer($imageStorage, failedVariantTtl: 3600))->getHttpCode());
        }
    }

    public function getMarkerAgesData(): array
    {
        return [
            'expired' => [3600, true],
            # far from the expiration, a slow runner must not expire it
            'before the expiration' => [60, false],
        ];
    }

    public function testPendingMarkerShouldExistOnlyDuringGeneration(): void
    {
        $filesystem = $this->createFilesystem();
        $imageStorage = $this->createImageStorage($filesystem);
        $resource = Mockery::mock(ResourceInterface::class);
        $markerDuringGeneration = null;

        $imageStorage->shouldReceive('createResource')->once()->andReturnUsing(static function () use ($filesystem, $resource, &$markerDuringGeneration): ResourceInterface {
            $markerDuringGeneration = $filesystem->read(self::MARKER);

            return $resource;
        });
        $imageStorage->shouldReceive('save')->once()->with($resource)->andReturn(self::VARIANT);

        $response = $this->createServer($imageStorage, failedVariantTtl: 3600, responseFactory: $this->expectImageResponse())
            ->getImageResponse($this->createRequest());

        Assert::same('image', $response->type);
        # a process that dies during the generation leaves it
        # the token tells this generation from another one
        Assert::match('pending 1 ' . $this->createSourceRevision($filesystem) . ' %d% %h%', (string) $markerDuringGeneration);
        Assert::false($filesystem->fileExists(self::MARKER));
    }

    /**
     * @dataProvider getPendingMarkerAgesData
     */
    public function testVariantOfGenerationThatDiedShouldNotBeGeneratedAgain(int $attempt, int $age, ?int $nextAttempt): void
    {
        $filesystem = $this->createLocalFilesystem();
        $revision = $this->createSourceRevision($filesystem);
        # the age is the time in the marker, not the time of the file
        $filesystem->write(self::MARKER, 'pending ' . $attempt . ' ' . $revision . ' ' . (time() - $age));

        $imageStorage = $this->createImageStorage($filesystem);
        $resource = Mockery::mock(ResourceInterface::class);

        if (null !== $nextAttempt) {
            $markerDuringGeneration = null;
            $imageStorage->shouldReceive('createResource')->once()->andReturnUsing(static function () use ($filesystem, $resource, &$markerDuringGeneration): ResourceInterface {
                $markerDuringGeneration = $filesystem->read(self::MARKER);

                return $resource;
            });
            $imageStorage->shouldReceive('save')->once()->with($resource)->andReturn(self::VARIANT);
            $response = $this->createServer($imageStorage, failedVariantTtl: 3600, responseFactory: $this->expectImageResponse())
                ->getImageResponse($this->createRequest());

            Assert::same('image', $response->type);
            Assert::match('pending ' . $nextAttempt . ' ' . $revision . ' %d% %h%', (string) $markerDuringGeneration);
            Assert::false($filesystem->fileExists(self::MARKER));

            return;
        }

        $imageStorage->shouldNotReceive('createResource');

        $responseException = $this->requestError($this->createServer($imageStorage, failedVariantTtl: 3600));

        Assert::same(500, $responseException->getHttpCode());
        Assert::true($responseException->isExpected());
    }

    public function getPendingMarkerAgesData(): array
    {
        # the lock expires after 30 s + 10 s
        return [
            # the generation may still run, the lock decides
            'first attempt younger than the lock' => [1, 10, 1],
            # died or slower than the lock: one more attempt (a slow generation must not end with 500)
            'first attempt older than the lock' => [1, 100, 2],
            'second attempt younger than the lock' => [2, 10, 2],
            'second attempt older than the lock' => [2, 100, null],
            'second attempt expired' => [2, 40 + 3600, 1],
        ];
    }

    public function testPendingMarkerWithoutLockShouldKeepItsTime(): void
    {
        # without a lock every request sees a young marker of a generation that may have died: refreshing its time would
        # make it young for ever, so it keeps the time and the next attempt comes after the lock time
        $filesystem = $this->createLocalFilesystem();
        $revision = $this->createSourceRevision($filesystem);
        $time = time() - 10;
        $filesystem->write(self::MARKER, 'pending 1 ' . $revision . ' ' . $time . ' 0123456789abcdef');

        $imageStorage = $this->createImageStorage($filesystem);
        $markerDuringGeneration = null;
        $imageStorage->shouldReceive('createResource')->once()->andReturnUsing(static function () use ($filesystem, &$markerDuringGeneration): never {
            $markerDuringGeneration = $filesystem->read(self::MARKER);

            throw new FilesystemException('Unable to write.');
        });

        $this->requestError($this->createServer($imageStorage, failedVariantTtl: 3600));

        Assert::match('pending 1 ' . $revision . ' ' . $time . ' %h%', (string) $markerDuringGeneration);
    }

    /**
     * @dataProvider getPendingMarkersUnderLockData
     */
    public function testPendingMarkerFoundUnderLockShouldBeEndedAttempt(int $attempt, ?int $nextAttempt): void
    {
        # a lock store releases the lock of a process that died (flock, semaphore, PostgreSQL): the marker is young,
        # but nobody generates the variant any more
        $filesystem = $this->createLocalFilesystem();
        $revision = $this->createSourceRevision($filesystem);
        $filesystem->write(self::MARKER, 'pending ' . $attempt . ' ' . $revision . ' ' . (time() - 1) . ' 0123456789abcdef');

        $imageStorage = $this->createImageStorage($filesystem);
        $lockFactory = new LockFactory(new InMemoryStore());

        if (null === $nextAttempt) {
            $imageStorage->shouldNotReceive('createResource');

            Assert::same(500, $this->requestError($this->createServer($imageStorage, failedVariantTtl: 3600, lockFactory: $lockFactory))->getHttpCode());

            return;
        }

        $resource = Mockery::mock(ResourceInterface::class);
        $markerDuringGeneration = null;
        $imageStorage->shouldReceive('createResource')->once()->andReturnUsing(static function () use ($filesystem, $resource, &$markerDuringGeneration): ResourceInterface {
            $markerDuringGeneration = $filesystem->read(self::MARKER);

            return $resource;
        });
        $imageStorage->shouldReceive('save')->once()->with($resource)->andReturn(self::VARIANT);

        $response = $this->createServer($imageStorage, failedVariantTtl: 3600, responseFactory: $this->expectImageResponse(), lockFactory: $lockFactory)
            ->getImageResponse($this->createRequest());

        Assert::same('image', $response->type);
        Assert::match('pending ' . $nextAttempt . ' ' . $revision . ' %d% %h%', (string) $markerDuringGeneration);
    }

    public function getPendingMarkersUnderLockData(): array
    {
        return [
            'first attempt' => [1, 2],
            'last attempt' => [2, null],
        ];
    }

    /**
     * @dataProvider getEndsOfGenerationData
     */
    public function testMarkerOfAnotherGenerationShouldNotBeReplaced(bool $success, ?Throwable $failure): void
    {
        # a generation that outlived its lock ends while another generation runs: the marker of the other one stays
        $filesystem = $this->createFilesystem();
        $other = 'pending 2 ' . $this->createSourceRevision($filesystem) . ' ' . time() . ' fedcba9876543210';
        $imageStorage = $this->createImageStorage($filesystem);
        $resource = Mockery::mock(ResourceInterface::class);

        $imageStorage->shouldReceive('createResource')->once()->andReturnUsing(static function () use ($filesystem, $other, $resource, $failure): ResourceInterface {
            $filesystem->write(self::MARKER, $other);

            if (null !== $failure) {
                throw $failure;
            }

            return $resource;
        });

        if ($success) {
            $imageStorage->shouldReceive('save')->once()->with($resource)->andReturn(self::VARIANT);
            $this->createServer($imageStorage, failedVariantTtl: 3600, responseFactory: $this->expectImageResponse())->getImageResponse($this->createRequest());
        } else {
            $this->requestError($this->createServer($imageStorage, failedVariantTtl: 3600));
        }

        Assert::same($other, $filesystem->read(self::MARKER));
    }

    public function getEndsOfGenerationData(): array
    {
        return [
            'success' => [true, null],
            'transient failure' => [false, new FilesystemException('Unable to write.')],
            'permanent failure' => [false, $this->createDecodingException(new ImagickException('insufficient image data in file', 425))],
        ];
    }

    public function testAgeShouldBeReadFromTheSameRecordAsTheState(): void
    {
        # another request replaced an old marker of the first attempt by its second attempt between two reads:
        # the old time of the file must not be combined with the fresh second attempt
        $filesystem = $this->createLocalFilesystem();
        $filesystem->write(self::MARKER, 'pending 2 ' . $this->createSourceRevision($filesystem) . ' ' . time());
        touch($this->tmpDir . '/path/w:100/image.png.failed', time() - 100);

        $imageStorage = $this->createImageStorage($filesystem);
        $resource = Mockery::mock(ResourceInterface::class);
        $imageStorage->shouldReceive('createResource')->once()->andReturn($resource);
        $imageStorage->shouldReceive('save')->once()->with($resource)->andReturn(self::VARIANT);

        $response = $this->createServer($imageStorage, failedVariantTtl: 3600, responseFactory: $this->expectImageResponse())
            ->getImageResponse($this->createRequest());

        Assert::same('image', $response->type);
    }

    public function testPendingMarkerOfReplacedSourceShouldBeIgnored(): void
    {
        $filesystem = $this->createLocalFilesystem();
        $filesystem->write(self::MARKER, 'pending 2 1:1');
        touch($this->tmpDir . '/path/w:100/image.png.failed', time() - 100);

        $imageStorage = $this->createImageStorage($filesystem);
        $resource = Mockery::mock(ResourceInterface::class);
        $imageStorage->shouldReceive('createResource')->once()->andReturn($resource);
        $imageStorage->shouldReceive('save')->once()->with($resource)->andReturn(self::VARIANT);

        $response = $this->createServer($imageStorage, failedVariantTtl: 3600, responseFactory: $this->expectImageResponse())
            ->getImageResponse($this->createRequest());

        Assert::same('image', $response->type);
    }

    public function testMarkerShouldNotBeWrittenIfSourceNotFound(): void
    {
        $filesystem = $this->createFilesystem();
        $variant = Mockery::mock(PathInfoInterface::class);
        $imageStorage = $this->createImageStorage($filesystem, variant: $variant);
        $sourcePathInfo = Mockery::mock(PathInfoInterface::class);

        $imageStorage->shouldReceive('createResource')->once()->andThrow(new FileNotFoundException('path/image.png'));
        $variant->shouldReceive('getModifiers')->andReturn(['w' => 100]);
        $variant->shouldReceive('withModifiers')->with(null)->andReturn($sourcePathInfo);
        $sourcePathInfo->shouldReceive('getPath')->andReturn('path/image.png');
        $imageStorage->shouldReceive('resolveNoImage')->andThrow(new InvalidArgumentException('No image.'));

        Assert::same(404, $this->requestError($this->createServer($imageStorage, failedVariantTtl: 3600))->getHttpCode());
        Assert::false($filesystem->fileExists(self::MARKER));
    }

    public function testMarkerShouldNotLeaveDirectoriesIfSourceNotFound(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/' . uniqid('ImageStorageTest', true);
        $filesystem = new MountManager([
            'cache' => new Filesystem(new LocalFilesystemAdapter($this->tmpDir)),
            'source' => new Filesystem(new InMemoryFilesystemAdapter()),
        ]);
        $imageStorage = $this->createImageStorageOfMissingSource($filesystem);

        Assert::same(404, $this->requestError($this->createServer($imageStorage, failedVariantTtl: 3600))->getHttpCode());
        Assert::false(is_dir($this->tmpDir . '/path'));
    }

    public function testMarkerTimeInFutureShouldNotExtendFailure(): void
    {
        # a server with a clock ahead (or a broken content) must not extend the failure beyond the time of the file
        $filesystem = $this->createLocalFilesystem();
        $filesystem->write(self::MARKER, '500 ' . $this->createSourceRevision($filesystem) . ' ' . (time() + 1_000_000));
        touch($this->tmpDir . '/path/w:100/image.png.failed', time() - 3600 - 10);

        $imageStorage = $this->createImageStorage($filesystem);
        $resource = Mockery::mock(ResourceInterface::class);
        $imageStorage->shouldReceive('createResource')->once()->andReturn($resource);
        $imageStorage->shouldReceive('save')->once()->with($resource)->andReturn(self::VARIANT);

        $response = $this->createServer($imageStorage, failedVariantTtl: 3600, responseFactory: $this->expectImageResponse())
            ->getImageResponse($this->createRequest());

        Assert::same('image', $response->type);
    }

    public function testOwnMarkerThatCannotBeReadShouldBeDeleted(): void
    {
        $filesystem = Mockery::mock(FilesystemOperator::class);
        $filesystem->shouldReceive('fileExists')->with(self::MARKER)->andReturn(false, true);
        $filesystem->shouldReceive('fileSize')->with('source://' . self::SOURCE)->andReturn(10);
        $filesystem->shouldReceive('lastModified')->with('source://' . self::SOURCE)->andReturn(100);
        $filesystem->shouldReceive('write')->once()->with(self::MARKER, Mockery::pattern('/^pending 1 10:100 /'));
        $filesystem->shouldReceive('read')->with(self::MARKER)->andThrow(UnableToReadFile::fromLocation(self::MARKER));
        $filesystem->shouldReceive('delete')->once()->with(self::MARKER);

        $imageStorage = $this->createImageStorage($filesystem);
        $imageStorage->shouldReceive('createResource')->once()->andThrow(new FilesystemException('Unable to write.'));

        $this->requestError($this->createServer($imageStorage, failedVariantTtl: 3600));
    }

    public function testMarkerOfReplacedSourceShouldBeDeletedOnlyIfItIsTheOneRead(): void
    {
        # another request replaced the marker of the old source by its own between the read and the delete
        $time = time();
        $filesystem = Mockery::mock(FilesystemOperator::class);
        $filesystem->shouldReceive('fileExists')->with(self::MARKER)->andReturn(true);
        $filesystem->shouldReceive('lastModified')->with(self::MARKER)->andReturn($time);
        $filesystem->shouldReceive('read')->with(self::MARKER)->andReturn(
            'pending 1 1:1 ' . $time . ' aaaaaaaaaaaaaaaa',
            'pending 2 10:100 ' . $time . ' bbbbbbbbbbbbbbbb',
        );
        $filesystem->shouldReceive('fileSize')->with('source://' . self::SOURCE)->andReturn(10);
        $filesystem->shouldReceive('lastModified')->with('source://' . self::SOURCE)->andReturn(100);
        $filesystem->shouldReceive('write')->with(self::MARKER, Mockery::type('string'));
        $filesystem->shouldNotReceive('delete');

        $imageStorage = $this->createImageStorageOfMissingSource($filesystem);

        Assert::same(404, $this->requestError($this->createServer($imageStorage, failedVariantTtl: 3600))->getHttpCode());
    }

    public function testEachGenerationShouldHaveItsOwnToken(): void
    {
        $filesystem = $this->createFilesystem();
        $this->createSourceRevision($filesystem);
        $imageStorage = $this->createImageStorage($filesystem);
        $markers = [];
        $imageStorage->shouldReceive('createResource')->twice()->andReturnUsing(static function () use ($filesystem, &$markers): never {
            $markers[] = $filesystem->read(self::MARKER);

            throw new FilesystemException('Unable to write.');
        });
        $server = $this->createServer($imageStorage, failedVariantTtl: 3600);

        $this->requestError($server);
        $this->requestError($server);

        Assert::count(2, $markers);
        Assert::notSame(explode(' ', $markers[0])[4], explode(' ', $markers[1])[4]);
    }

    public function testMarkerShouldNotBeWrittenIfDisabled(): void
    {
        $filesystem = $this->createFilesystem();
        $imageStorage = $this->createImageStorage($filesystem);
        $server = $this->createServer($imageStorage, failedVariantTtl: 0);

        $imageStorage->shouldReceive('createResource')->twice()->andThrow(new FilesystemException('Unable to create image.'));

        Assert::same(500, $this->requestError($server)->getHttpCode());
        Assert::false($filesystem->fileExists(self::MARKER));
        Assert::same(500, $this->requestError($server)->getHttpCode());
    }

    public function testServiceUnavailableShouldBeReturnedIfLockIsNotAcquiredInTime(): void
    {
        $store = new InMemoryStore();
        $otherRequestLock = (new LockFactory($store))->createLock(self::LOCK_KEY);
        Assert::true($otherRequestLock->acquire());

        $imageStorage = $this->createImageStorage();
        $imageStorage->shouldNotReceive('createResource');

        $start = microtime(true);
        $responseException = $this->requestError($this->createServer($imageStorage, lockFactory: new LockFactory($store), lockWait: 1));

        Assert::same(503, $responseException->getHttpCode());
        Assert::same('Service unavailable.', $responseException->getMessage());
        Assert::same(1, $responseException->getRetryAfter());
        # another request generates the variant, not an error to log
        Assert::true($responseException->isExpected());
        Assert::same('Timeout while waiting for the image "path/w:100/image.png" generated by another request.', $responseException->getPrevious()?->getMessage());
        $elapsed = microtime(true) - $start;
        # waited for lock_wait (1 s), not for the generation time (30 s); a generous bound for shared CI runners
        Assert::true(1.0 <= $elapsed && 10.0 > $elapsed, "Waited $elapsed s.");
    }

    public function testVariantGeneratedByAnotherRequestShouldNotBeGeneratedAgain(): void
    {
        $store = new InMemoryStore();
        $imageStorage = $this->createImageStorage(variantExists: [false, true]);
        $imageStorage->shouldNotReceive('createResource');

        $response = $this->createServer($imageStorage, responseFactory: $this->expectImageResponse(), lockFactory: new LockFactory($store))
            ->getImageResponse($this->createRequest());

        Assert::same('image', $response->type);
        $this->assertLockReleased($store);
    }

    public function testVariantFailedInAnotherRequestShouldNotBeGeneratedAgain(): void
    {
        $store = new InMemoryStore();
        $filesystem = $this->createFilesystem();
        $marker = $this->createMarker($filesystem, 500);
        $imageStorage = $this->createImageStorage($filesystem, variantExists: [false, static function () use ($filesystem, $marker): bool {
            # the other request failed while this one was waiting for the lock
            $filesystem->write(self::MARKER, $marker);

            return false;
        }]);
        $imageStorage->shouldNotReceive('createResource');

        $server = $this->createServer($imageStorage, failedVariantTtl: 3600, lockFactory: new LockFactory($store));
        $responseException = $this->requestError($server);

        # the error repeated from the marker, not an internal error of the test
        Assert::same(500, $responseException->getHttpCode());
        Assert::true($responseException->isExpected());
        Assert::type(InvalidStateException::class, $responseException->getPrevious());
        Assert::same('Generating of the image "cache://path/w:100/image.png.failed" failed recently, see the previous error.', $responseException->getPrevious()->getMessage());
        $this->assertLockReleased($store);
    }

    public function testVariantShouldBeGeneratedUnderLock(): void
    {
        $store = new InMemoryStore();
        $imageStorage = $this->createImageStorage();
        $resource = Mockery::mock(ResourceInterface::class);

        $imageStorage->shouldReceive('createResource')->once()->andReturnUsing(function () use ($store, $resource): ResourceInterface {
            # another request has to wait
            Assert::false((new LockFactory($store))->createLock(self::LOCK_KEY)->acquire());

            return $resource;
        });
        $imageStorage->shouldReceive('save')->once()->with($resource)->andReturn(self::VARIANT);

        $response = $this->createServer($imageStorage, responseFactory: $this->expectImageResponse(), lockFactory: new LockFactory($store))
            ->getImageResponse($this->createRequest());

        Assert::same('image', $response->type);
        $this->assertLockReleased($store);
    }

    public function testLockShouldExpireAfterMaxGenerationTime(): void
    {
        $lockFactory = Mockery::mock(LockFactory::class);
        $imageStorage = $this->createImageStorage();
        $resource = Mockery::mock(ResourceInterface::class);

        # a killed process must not block the variant for the default 300 s
        $lockFactory->shouldReceive('createLock')
            ->once()
            ->with(self::LOCK_KEY, 30.0, false)
            ->andReturn((new LockFactory(new InMemoryStore()))->createLock(self::LOCK_KEY, 30.0, false));

        $imageStorage->shouldReceive('createResource')->once()->andReturn($resource);
        $imageStorage->shouldReceive('save')->once()->with($resource)->andReturn(self::VARIANT);

        $response = $this->createServer($imageStorage, responseFactory: $this->expectImageResponse(), lockFactory: $lockFactory, maxGenerationTime: 20)
            ->getImageResponse($this->createRequest());

        Assert::same('image', $response->type);
    }

    public function testVariantShouldBeGeneratedIfLockStoreIsUnavailable(): void
    {
        $store = Mockery::mock(PersistingStoreInterface::class);
        $imageStorage = $this->createImageStorage();
        $resource = Mockery::mock(ResourceInterface::class);

        # e.g. Redis is down, the lock only saves work
        $store->shouldReceive('save')->andThrow(new LockStorageException('Connection refused.'));
        $imageStorage->shouldReceive('createResource')->once()->andReturn($resource);
        $imageStorage->shouldReceive('save')->once()->with($resource)->andReturn(self::VARIANT);

        $response = $this->createServer($imageStorage, responseFactory: $this->expectImageResponse(), lockFactory: new LockFactory($store))
            ->getImageResponse($this->createRequest());

        Assert::same('image', $response->type);
    }

    public function testFailedReleaseOfLockShouldNotBreakResponse(): void
    {
        $store = Mockery::mock(PersistingStoreInterface::class);
        $imageStorage = $this->createImageStorage();
        $resource = Mockery::mock(ResourceInterface::class);

        $store->shouldReceive('save')->once();
        $store->shouldReceive('putOffExpiration');
        # the lock is acquired and its release fails
        $store->shouldReceive('delete')->once()->andThrow(new LockReleasingException('Connection refused.'));
        $store->shouldReceive('exists')->andReturn(true);
        $imageStorage->shouldReceive('createResource')->once()->andReturn($resource);
        $imageStorage->shouldReceive('save')->once()->with($resource)->andReturn(self::VARIANT);

        $server = $this->createServer($imageStorage, responseFactory: $this->expectImageResponse(), lockFactory: new LockFactory($store));
        $response = $server->getImageResponse($this->createRequest());
        # the lock is not released again in its destructor
        unset($server);
        gc_collect_cycles();

        Assert::same('image', $response->type);
    }

    public function testRetryAfterShouldBeAtLeastOneSecond(): void
    {
        $store = new InMemoryStore();
        $otherRequestLock = (new LockFactory($store))->createLock(self::LOCK_KEY);
        Assert::true($otherRequestLock->acquire());
        $imageStorage = $this->createImageStorage();
        $imageStorage->shouldNotReceive('createResource');

        # lock_wait: 0 = do not wait, but a retry right away would not help
        $responseException = $this->requestError($this->createServer($imageStorage, lockFactory: new LockFactory($store), lockWait: 0));

        Assert::same(503, $responseException->getHttpCode());
        Assert::same(1, $responseException->getRetryAfter());
    }

    public function testLockShouldBeReleasedIfGeneratingFails(): void
    {
        $store = new InMemoryStore();
        $imageStorage = $this->createImageStorage();
        $imageStorage->shouldReceive('createResource')->once()->andThrow(new FilesystemException('Unable to create image.'));

        Assert::same(500, $this->requestError($this->createServer($imageStorage, lockFactory: new LockFactory($store)))->getHttpCode());
        $this->assertLockReleased($store);
    }

    protected function tearDown(): void
    {
        if (null !== $this->tmpDir) {
            NetteFileSystem::delete($this->tmpDir);
            $this->tmpDir = null;
        }

        Mockery::close();
    }

    private function assertLockReleased(InMemoryStore $store): void
    {
        Assert::true((new LockFactory($store))->createLock(self::LOCK_KEY)->acquire());
    }

    private function requestError(LocalImageServer $server, string $path = '/' . self::VARIANT): ResponseException
    {
        $response = $server->getImageResponse($this->createRequest($path));
        assert($response instanceof ResponseException);

        return $response;
    }

    private function createServer(
        ImageStorageInterface $imageStorage,
        int $failedVariantTtl = 0,
        ?ResponseFactoryInterface $responseFactory = null,
        ?LockFactory $lockFactory = null,
        int $lockWait = 5,
        int $maxGenerationTime = 30,
    ): LocalImageServer {
        if (null === $responseFactory) {
            # the error response is the exception itself
            $responseFactory = Mockery::mock(ResponseFactoryInterface::class);
            $responseFactory->shouldReceive('createErrorResponse')
                ->andReturnUsing(static fn (ResponseException $e): ResponseException => $e);
        }

        return new LocalImageServer($imageStorage, $responseFactory, $failedVariantTtl, $lockFactory, $lockWait, $maxGenerationTime);
    }

    private function expectImageResponse(): ResponseFactoryInterface
    {
        $responseFactory = Mockery::mock(ResponseFactoryInterface::class);
        $responseFactory->shouldReceive('createImageResponse')
            ->once()
            ->with(Mockery::type(FilesystemOperator::class), 'cache://' . self::VARIANT, Mockery::type(ConfigInterface::class))
            ->andReturn((object) ['type' => 'image']);

        return $responseFactory;
    }

    /**
     * @param array<bool|callable(): bool> $variantExists results of exists() for the variant
     */
    private function createImageStorage(?FilesystemOperator $filesystem = null, array $variantExists = [false], ?MockInterface $variant = null): ImageStorageInterface&MockInterface
    {
        $imageStorage = Mockery::mock(ImageStorageInterface::class);
        $pathInfo = Mockery::mock(PathInfoInterface::class);
        if (null === $variant) {
            $variant = Mockery::mock(PathInfoInterface::class);
            $source = Mockery::mock(PathInfoInterface::class);
            $variant->shouldReceive('withModifiers')->with(null)->andReturn($source);
            $source->shouldReceive('getPath')->andReturn(self::SOURCE);
        }

        $imageStorage->shouldReceive('getConfig')->andReturn($this->createConfig());
        $imageStorage->shouldReceive('getSignatureStrategy')->andReturn(null);
        $imageStorage->shouldReceive('getName')->andReturn('images');
        $imageStorage->shouldReceive('getFilesystem')->andReturn($filesystem ?? $this->createFilesystem());
        $imageStorage->shouldReceive('createPathInfo')->with('path/image.png')->andReturn($pathInfo);
        $imageStorage->shouldReceive('exists')->with($variant)->andReturnUsing(static function () use (&$variantExists): bool {
            $result = 1 < count($variantExists) ? array_shift($variantExists) : $variantExists[0];

            return is_callable($result) ? $result() : $result;
        });

        $pathInfo->shouldReceive('getExtension')->andReturn('png');
        $pathInfo->shouldReceive('withEncodedModifiers')->with('w:100')->andReturn($variant);
        $variant->shouldReceive('getPath')->andReturn(self::VARIANT);

        return $imageStorage;
    }

    private function createImageStorageOfMissingSource(FilesystemOperator $filesystem): ImageStorageInterface&MockInterface
    {
        $variant = Mockery::mock(PathInfoInterface::class);
        $imageStorage = $this->createImageStorage($filesystem, variant: $variant);
        $sourcePathInfo = Mockery::mock(PathInfoInterface::class);

        $imageStorage->shouldReceive('createResource')->once()->andThrow(new FileNotFoundException('path/image.png'));
        $variant->shouldReceive('getModifiers')->andReturn(['w' => 100]);
        $variant->shouldReceive('withModifiers')->with(null)->andReturn($sourcePathInfo);
        $sourcePathInfo->shouldReceive('getPath')->andReturn(self::SOURCE);
        $imageStorage->shouldReceive('resolveNoImage')->andThrow(new InvalidArgumentException('No image.'));

        return $imageStorage;
    }

    private function createConfig(): ConfigInterface
    {
        $config = Mockery::mock(ConfigInterface::class);
        $config->shouldReceive('offsetGet')->with(ConfigInterface::BASE_PATH)->andReturn('');

        return $config;
    }

    private function createRequest(string $path = '/' . self::VARIANT): RequestInterface
    {
        $request = Mockery::mock(RequestInterface::class);
        $request->shouldReceive('getUrlPath')->andReturn($path);

        return $request;
    }

    private function createFilesystem(): MountManager
    {
        return new MountManager([
            'cache' => new Filesystem(new InMemoryFilesystemAdapter()),
            'source' => $this->createSourceFilesystem(),
        ]);
    }

    private function createSourceFilesystem(): Filesystem
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write(self::SOURCE, '... source ...');

        return $filesystem;
    }

    /**
     * "<HTTP code> <size>:<last modified>" of the current source
     */
    private function createMarker(FilesystemOperator $filesystem, int $code): string
    {
        return $code . ' ' . $this->createSourceRevision($filesystem);
    }

    private function createSourceRevision(FilesystemOperator $filesystem): string
    {
        return $filesystem->fileSize('source://' . self::SOURCE) . ':' . $filesystem->lastModified('source://' . self::SOURCE);
    }

    private function createLocalFilesystem(): MountManager
    {
        $this->tmpDir = sys_get_temp_dir() . '/' . uniqid('ImageStorageTest', true);

        return new MountManager([
            'cache' => new Filesystem(new LocalFilesystemAdapter($this->tmpDir)),
            'source' => $this->createSourceFilesystem(),
        ]);
    }
}

(new LocalImageServerFailuresTest())->run();
