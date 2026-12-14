<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Resource;

use Imagick;
use ImagickException;
use Intervention\Image\Exception\ImageException;
use Intervention\Image\Image;
use Intervention\Image\ImageManager;
use League\Flysystem\FilesystemException as LeagueFilesystemException;
use League\Flysystem\FilesystemReader;
use League\Flysystem\UnableToReadFile;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use SixtyEightPublishers\FileStorage\Config\ConfigInterface;
use SixtyEightPublishers\FileStorage\Exception\FileNotFoundException;
use SixtyEightPublishers\FileStorage\Exception\FilesystemException;
use SixtyEightPublishers\FileStorage\PathInfoInterface;
use SixtyEightPublishers\FileStorage\Resource\ResourceFactoryInterface;
use SixtyEightPublishers\FileStorage\Resource\ResourceInterface;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\DriverDetector;
use SixtyEightPublishers\ImageStorage\Bridge\Intervention\Image\ImagickErrors;
use SixtyEightPublishers\ImageStorage\Config\Config;
use SixtyEightPublishers\ImageStorage\Config\ImageLimits;
use SixtyEightPublishers\ImageStorage\Exception\ImageLimitExceededException;
use SixtyEightPublishers\ImageStorage\Exception\UnreadableImageSizeException;
use SixtyEightPublishers\ImageStorage\Modifier\Facade\ModifierFacadeInterface;
use SixtyEightPublishers\ImageStorage\PathInfoInterface as ImagePathInfoInterface;
use SixtyEightPublishers\ImageStorage\Persistence\ImagePersisterInterface;
use Throwable;
use function array_column;
use function array_map;
use function array_sum;
use function constant;
use function defined;
use function error_clear_last;
use function error_get_last;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function filter_var;
use function fopen;
use function fwrite;
use function get_debug_type;
use function getimagesize;
use function implode;
use function is_file;
use function is_string;
use function max;
use function parse_url;
use function sprintf;
use function str_starts_with;
use function stream_context_create;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

final class ResourceFactory implements ResourceFactoryInterface
{
    public function __construct(
        private readonly FilesystemReader $filesystemReader,
        private readonly ImageManager $imageManager,
        private readonly ModifierFacadeInterface $modifierFacade,
        private readonly ConfigInterface $config,
        private readonly ?ImageLimits $limits = null,
    ) {}

    /**
     * @throws FileNotFoundException
     * @throws LeagueFilesystemException
     * @throws FilesystemException
     */
    public function createResource(PathInfoInterface $pathInfo): ResourceInterface
    {
        if ($pathInfo instanceof ImagePathInfoInterface && null !== $pathInfo->getModifiers()) {
            $sourcePathInfo = $pathInfo->withModifiers(null);
        }

        $path = isset($sourcePathInfo) ? $sourcePathInfo->getPath() : $pathInfo->getPath();
        $filesystemPath = ImagePersisterInterface::FILESYSTEM_PREFIX_SOURCE . $path;

        if (false === $this->filesystemReader->fileExists($filesystemPath)) {
            throw new FileNotFoundException($path);
        }

        try {
            $source = $this->filesystemReader->readStream($filesystemPath);
        } catch (UnableToReadFile $e) {
            throw new FilesystemException(sprintf(
                'Unable to read file "%s".',
                $path,
            ), 0, $e);
        } catch (LeagueFilesystemException $e) {
            throw new FilesystemException($e->getMessage(), 0, $e);
        }

        # an interrupted read of a remote source must not look like an undecodable image
        try {
            $expectedSize = $this->filesystemReader->fileSize($filesystemPath);
        } catch (LeagueFilesystemException) {
            $expectedSize = null;
        }

        return $this->createTmpFileResource(
            pathInfo: $pathInfo,
            location: $path,
            source: $source,
            expectedSize: $expectedSize,
        );
    }

    public function createResourceFromFile(PathInfoInterface $pathInfo, string $filename): ResourceInterface
    {
        # the limits are checked in a local file, a data URI or the content itself can not be checked
        if ($this->hasLimits() && !filter_var($filename, FILTER_VALIDATE_URL) && !@is_file($filename)) {
            throw new FilesystemException('Unable to create image from a string that is neither a local file nor a URL when the image limits are set.');
        }

        if (!filter_var($filename, FILTER_VALIDATE_URL)) {
            return new ImageResource(
                pathInfo: $pathInfo,
                image: $this->makeImage(
                    source: $filename,
                    location: $filename,
                    filename: $filename,
                ),
                localFilename: $filename,
                modifierFacade: $this->modifierFacade,
                encodeQuality: (int) ($this->config[Config::ENCODE_QUALITY] ?? 90),
            );
        }

        error_clear_last();

        $headers = [
            "Accept-language: en\r\n",
            "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36\r\n",
        ];

        $parsedUrl = parse_url($filename) ?: [];

        if (isset($parsedUrl['scheme'], $parsedUrl['host'])) {
            $host = $parsedUrl['host'];

            if (isset($parsedUrl['port'])) {
                $host .= ':' . $parsedUrl['port'];
            }

            $headers[] = sprintf(
                "Referer: %s://%s\r\n",
                $parsedUrl['scheme'],
                $host,
            );
        }

        $context = stream_context_create(
            options: [
                'http' => [
                    'method' => 'GET',
                    'protocol_version' => 1.1,
                    'follow_location' => true,
                    'header' => implode('', $headers),
                ],
            ],
        );

        $source = @fopen(
            filename: $filename,
            mode: 'rb',
            context: $context,
        );

        if (false === $source) {
            throw new FilesystemException(
                message: sprintf(
                    'Can not read stream from url "%s". %s',
                    $filename,
                    error_get_last()['message'] ?? '',
                ),
            );
        }

        return $this->createTmpFileResource(
            pathInfo: $pathInfo,
            location: $filename,
            source: $source,
        );
    }

    public function createResourceFromPsrStream(PathInfoInterface $pathInfo, StreamInterface $stream): ResourceInterface
    {
        if ($stream->isSeekable()) {
            try {
                $stream->rewind();
            } catch (RuntimeException $e) {
                # ignore
            }
        }

        $uri = $stream->getMetadata('uri');

        if (is_string($uri) && @is_file($uri)) {
            return new ImageResource(
                pathInfo: $pathInfo,
                image: $this->makeImage(
                    # the checked file is decoded, a decorated stream could contain other bytes
                    source: $this->hasLimits() ? $uri : $stream,
                    location: $uri,
                    filename: $uri,
                ),
                localFilename: $uri,
                modifierFacade: $this->modifierFacade,
                encodeQuality: (int) ($this->config[Config::ENCODE_QUALITY] ?? 90),
            );
        }

        # the stream is copied from its current position (a non-seekable stream may be partially read)
        try {
            $position = $stream->tell();
        } catch (RuntimeException) {
            $position = null;
        }

        $size = $stream->getSize();

        return $this->createTmpFileResource(
            pathInfo: $pathInfo,
            location: get_debug_type($stream),
            source: $stream,
            expectedSize: null !== $size && null !== $position ? $size - $position : null,
        );
    }

    /**
     * @param int|null $expectedSize bytes of the source if known
     *
     * @throws FilesystemException
     */
    private function createTmpFileResource(PathInfoInterface $pathInfo, string $location, mixed $source, ?int $expectedSize = null): TmpFileImageResource
    {
        $tmpFilename = (string) tempnam(sys_get_temp_dir(), '68Publishers_ImageStorage');
        $writtenSize = 0;

        if ($source instanceof StreamInterface) {
            $tmpStream = @fopen($tmpFilename, 'wb');

            if (false === $tmpStream) {
                throw new FilesystemException(
                    message: sprintf(
                        'Unable to open tmp file "%s" for writing.',
                        $tmpFilename,
                    ),
                );
            }

            try {
                while (!$source->eof()) {
                    $chunk = $source->read(8192);

                    if ('' === $chunk) {
                        break;
                    }

                    $writtenSize += (int) fwrite($tmpStream, $chunk);
                }
            } catch (RuntimeException $e) {
                throw new FilesystemException(
                    message: sprintf(
                        'Unable to write tmp file for "%s". %s',
                        $location,
                        $e->getMessage(),
                    ),
                    previous: $e,
                );
            } finally {
                fclose($tmpStream);
            }
        } elseif (false === ($writtenSize = file_put_contents($tmpFilename, $source))) {
            throw new FilesystemException(
                message: sprintf(
                    'Unable to write tmp file for "%s".',
                    $location,
                ),
            );
        }

        if (null !== $expectedSize && $writtenSize !== $expectedSize) {
            @unlink($tmpFilename);

            throw new FilesystemException(sprintf(
                'Unable to read the whole file "%s", %d of %d B read.',
                $location,
                $writtenSize,
                $expectedSize,
            ));
        }

        try {
            $image = $this->makeImage(
                source: $tmpFilename,
                location: $location,
                filename: $tmpFilename,
            );
        } catch (Throwable $e) {
            # the resource would delete it, but there is none
            @unlink($tmpFilename);

            throw $e;
        }

        return new TmpFileImageResource(
            pathInfo: $pathInfo,
            image: $image,
            modifierFacade: $this->modifierFacade,
            encodeQuality: (int) ($this->config[Config::ENCODE_QUALITY] ?? 90),
            tmpFile: new TmpFile($tmpFilename),
        );
    }

    /**
     * @param string $filename local file with the content of the source
     *
     * @throws FilesystemException
     */
    private function makeImage(mixed $source, string $location, string $filename): Image
    {
        $this->assertLimits($filename, $location);

        try {
            return $this->imageManager->make($source);
        } catch (ImageException $e) {
            throw new FilesystemException(
                message: sprintf(
                    'Unable to create image "%s". %s',
                    $location,
                    $e->getMessage(),
                ),
                previous: $e,
            );
        }
    }

    private function hasLimits(): bool
    {
        $limits = $this->limits;

        return null !== $limits && (null !== $limits->maxWidth || null !== $limits->maxHeight || null !== $limits->maxFrames || null !== $limits->maxPixels);
    }

    /**
     * Reads only the header (and frame headers), a decoded image could exhaust the memory before any limit applies.
     * The size of a JPEG frame is read also as libjpeg reads it, the bigger of both sizes is checked.
     *
     * @throws ImageLimitExceededException
     * @throws UnreadableImageSizeException
     */
    private function assertLimits(string $filename, string $location): void
    {
        $limits = $this->limits;

        # each limit is optional, nothing to check without them (the same as without limits)
        if (null === $limits || !$this->hasLimits() || !@is_file($filename)) {
            return;
        }

        $size = @getimagesize($filename);

        if (false === $size) {
            # an image by its signature with a header PHP can't read would be decoded without any check of its size
            if ($this->hasImageSignature($filename)) {
                throw new UnreadableImageSizeException($location);
            }

            # not an image known to PHP, the decoder reports it
            return;
        }

        [$width, $height] = $size;

        # GD and ImageMagick decode the frame libjpeg finds, getimagesize() can read another one (a decoy behind "FF 00")
        if (IMAGETYPE_JPEG === $size[2]) {
            $frameSize = JpegFrameReader::read($filename);

            if (null !== $frameSize) {
                $width = max($width, $frameSize[0]);
                $height = max($height, $frameSize[1]);
            }
        }

        $frames = 1;
        $pixels = $width * $height;

        # GD decodes the first frame only, ImageMagick all frames, each in its own size (can be bigger than the GIF screen)
        if ((new DriverDetector())->isImagick($this->imageManager)) {
            $ping = $this->pingFrames($filename, $location, $limits);

            if (null !== $ping) {
                [$frames, $frameSizes] = $ping;
                # frames are coalesced into the screen size
                $pixels = $frames * $width * $height;

                if (null !== $frameSizes) {
                    $width = max($width, ...array_column($frameSizes, 0));
                    $height = max($height, ...array_column($frameSizes, 1));
                    $pixels = max($pixels, array_sum(array_map(static fn (array $frameSize): float => (float) $frameSize[0] * $frameSize[1], $frameSizes)));
                }
            }
        }

        if (null !== $limits->maxWidth && $width > $limits->maxWidth) {
            throw new ImageLimitExceededException($location, ImageLimitExceededException::LIMIT_WIDTH, $width, $limits->maxWidth);
        }

        if (null !== $limits->maxHeight && $height > $limits->maxHeight) {
            throw new ImageLimitExceededException($location, ImageLimitExceededException::LIMIT_HEIGHT, $height, $limits->maxHeight);
        }

        if (null !== $limits->maxFrames && $frames > $limits->maxFrames) {
            throw new ImageLimitExceededException($location, ImageLimitExceededException::LIMIT_FRAMES, $frames, $limits->maxFrames);
        }

        if (null !== $limits->maxPixels && $pixels > $limits->maxPixels) {
            throw new ImageLimitExceededException($location, ImageLimitExceededException::LIMIT_PIXELS, $pixels, $limits->maxPixels);
        }
    }

    /**
     * The formats getimagesize() reads (JPEG, PNG, GIF, WebP), recognized by the first bytes.
     */
    private function hasImageSignature(string $filename): bool
    {
        $header = @file_get_contents($filename, false, null, 0, 12);

        if (false === $header) {
            return false;
        }

        return str_starts_with($header, "\xFF\xD8\xFF")
            || str_starts_with($header, "\x89PNG\r\n\x1A\n")
            || str_starts_with($header, 'GIF87a')
            || str_starts_with($header, 'GIF89a')
            || (str_starts_with($header, 'RIFF') && 'WEBP' === substr($header, 8, 4));
    }

    /**
     * Pinging reads the headers of all frames, no pixels. The width, height and area resource limits of the process would fail it
     * before the size is known, so they are lifted for the ping and restored.
     *
     * Reading the size of each frame costs time growing with the square of the number of frames (each frame is looked up in the list),
     * so the sizes are read only if the number of frames is limited by max_frames (the list length is limited for the ping too).
     *
     * @return array{int, non-empty-list<array{int, int}>|null}|null the number of frames and the width and height of each frame,
     *                                                               null if ImageMagick can not read the file (the decoder reports it)
     *
     * @throws ImageLimitExceededException
     */
    private function pingFrames(string $filename, string $location, ImageLimits $limits): ?array
    {
        $handle = @fopen($filename, 'rb');

        if (false === $handle) {
            return null;
        }

        $resourceLimits = [Imagick::RESOURCETYPE_AREA => PHP_INT_MAX];

        foreach (['RESOURCETYPE_WIDTH', 'RESOURCETYPE_HEIGHT'] as $constant) {
            if (defined(Imagick::class . '::' . $constant)) {
                $resourceLimits[constant(Imagick::class . '::' . $constant)] = PHP_INT_MAX;
            }
        }

        $maxFrames = $limits->maxFrames;

        $listLength = $limits->getListLengthLimit();

        if (null !== $listLength && defined(Imagick::class . '::RESOURCETYPE_LISTLENGTH')) {
            $resourceLimits[Imagick::RESOURCETYPE_LISTLENGTH] = $listLength;
        }

        $savedLimits = [];

        foreach ($resourceLimits as $type => $limit) {
            $savedLimits[$type] = Imagick::getResourceLimit($type);
            Imagick::setResourceLimit($type, $limit);
        }

        $imagick = new Imagick();

        try {
            # a file handle, so ImageMagick does not interpret a format prefix or a frame suffix in the filename
            $imagick->pingImageFile($handle);
            $frames = $imagick->getNumberImages();

            if (0 >= $frames) {
                return null;
            }

            # also without the list length limit (an older ImageMagick), the frames over the limit are not read
            if (null === $maxFrames || $frames > $maxFrames) {
                return [$frames, null];
            }

            $frameSizes = [];

            foreach ($imagick as $frame) {
                $frameSizes[] = [$frame->getImageWidth(), $frame->getImageHeight()];
            }

            return [$frames, [] !== $frameSizes ? $frameSizes : null];
        } catch (ImagickException $e) {
            $imagickErrors = new ImagickErrors();

            if (null !== $maxFrames && null !== $listLength && $imagickErrors->isListLengthExceeded($e)) {
                # the exact number is not known, at least one frame more than allowed
                throw new ImageLimitExceededException($location, ImageLimitExceededException::LIMIT_FRAMES, $listLength, $maxFrames);
            }

            # e.g. the time limit, the decoder would fail the same way; not an image error
            if ($imagickErrors->isResourceError($e)) {
                throw new FilesystemException(sprintf('Unable to read the image "%s". %s', $location, $e->getMessage()), 0, $e);
            }

            return null;
        } finally {
            $imagick->clear();
            fclose($handle);

            foreach ($savedLimits as $type => $limit) {
                Imagick::setResourceLimit($type, $this->toResourceLimit($limit));
            }
        }
    }

    /**
     * An unlimited resource is reported as a float of 2^63, more than PHP_INT_MAX (a cast to int would overflow).
     */
    private function toResourceLimit(int|float $limit): int
    {
        return $limit >= PHP_INT_MAX ? PHP_INT_MAX : (int) $limit;
    }
}
