<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Tests\Bridge\Nette\ImageServer;

use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToRetrieveMetadata;
use League\MimeTypeDetection\ExtensionMimeTypeDetector;
use Mockery;
use Nette\Http\IRequest;
use Nette\Http\IResponse;
use Nette\Http\Response;
use Nette\Utils\Helpers;
use SixtyEightPublishers\ImageStorage\Bridge\Nette\ImageServer\ImageResponse;
use Tester\Assert;
use Tester\TestCase;

require __DIR__ . '/../../../bootstrap.php';

final class ImageResponseTest extends TestCase
{
    public function testErrorResponseShouldBeSentIfFileNotExists(): void
    {
        $httpResponse = Mockery::mock(IResponse::class);
        $httpRequest = Mockery::mock(IRequest::class);
        $filesystem = $this->createFilesystem();

        $httpResponse->shouldReceive('setCode')
            ->once()
            ->with(404)
            ->andReturnSelf();

        $this->expectJsonHeaders($httpResponse);

        $response = new ImageResponse($filesystem, 'test/w:100/image.png', 31536000);
        $output = Helpers::capture(static fn () => $response->send($httpRequest, $httpResponse));

        Assert::same('{"code":404,"message":"Not found."}', $output);
    }

    public function testErrorResponseShouldBeSentIfFilesystemExceptionIsThrown(): void
    {
        $httpResponse = Mockery::mock(IResponse::class);
        $httpRequest = Mockery::mock(IRequest::class);
        $filesystem = Mockery::instanceMock($this->createFilesystem([
            'test/w:100/image.png' => '... image content ...',
        ]));

        $filesystem->shouldReceive('mimeType')
            ->once()
            ->with('test/w:100/image.png')
            ->andThrows(UnableToRetrieveMetadata::mimeType('test/w:100/image.png', 'test'));

        $httpResponse->shouldReceive('setCode')
            ->once()
            ->with(500)
            ->andReturnSelf();

        $this->expectJsonHeaders($httpResponse);

        $response = new ImageResponse($filesystem, 'test/w:100/image.png', 31536000);
        $output = Helpers::capture(static fn () => $response->send($httpRequest, $httpResponse));

        Assert::same('{"code":500,"message":"Internal server error."}', $output);
    }

    public function testImageResponseShouldBeSent(): void
    {
        $httpResponse = Mockery::mock(IResponse::class);
        $httpRequest = Mockery::mock(IRequest::class);
        $filesystem = $this->createFilesystem([
            'test/w:100/image.png' => '... image content ...',
        ]);

        $httpResponse->shouldReceive('setHeader')
            ->once()
            ->with('Content-Type', 'image/png')
            ->andReturnSelf();

        $httpResponse->shouldReceive('setHeader')
            ->once()
            ->with('Content-Length', '21')
            ->andReturnSelf();

        $httpResponse->shouldReceive('setHeader')
            ->once()
            ->with('Cache-Control', 'public, max-age=31536000')
            ->andReturnSelf();

        $httpResponse->shouldReceive('setHeader')
            ->once()
            ->with('Expires', Mockery::type('string'))
            ->andReturnSelf();

        $response = new ImageResponse($filesystem, 'test/w:100/image.png', 31536000);
        $output = Helpers::capture(static fn () => $response->send($httpRequest, $httpResponse));

        Assert::match('... image content ...', $output);
    }

    public function testSetCookieHeaderShouldBeRemovedFromPublicImageResponse(): void
    {
        # e.g. Set-Cookie of a session started during the startup of the application
        $httpResponse = Mockery::mock(Response::class);
        $httpRequest = Mockery::mock(IRequest::class);
        $filesystem = $this->createFilesystem([
            'test/w:100/image.png' => '... image content ...',
        ]);
        $headers = ['Set-Cookie' => 'PHPSESSID=secret; path=/; HttpOnly'];

        $httpResponse->shouldReceive('setHeader')
            ->andReturnUsing(static function (string $name, string $value) use (&$headers, $httpResponse): Response {
                $headers[$name] = $value;

                return $httpResponse;
            });

        $httpResponse->shouldReceive('deleteHeader')
            ->once()
            ->with('Set-Cookie')
            ->andReturnUsing(static function (string $name) use (&$headers, $httpResponse): Response {
                unset($headers[$name]);

                return $httpResponse;
            });

        $response = new ImageResponse($filesystem, 'test/w:100/image.png', 31536000);
        $output = Helpers::capture(static fn () => $response->send($httpRequest, $httpResponse));

        Assert::same('... image content ...', $output);
        Assert::false(isset($headers['Set-Cookie']));
        Assert::same('public, max-age=31536000', $headers['Cache-Control']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }

    private function expectJsonHeaders(Mockery\MockInterface $httpResponse): void
    {
        $httpResponse->shouldReceive('setHeader')
            ->once()
            ->with('Content-Type', 'application/json; charset=utf-8')
            ->andReturnSelf();

        $httpResponse->shouldReceive('setHeader')
            ->once()
            ->with('X-Content-Type-Options', 'nosniff')
            ->andReturnSelf();
    }

    private function createFilesystem(array $files = []): Filesystem
    {
        $filesystem = new Filesystem(
            new InMemoryFilesystemAdapter(mimeTypeDetector: new ExtensionMimeTypeDetector()),
        );

        foreach ($files as $filename => $content) {
            $filesystem->write($filename, $content);
        }

        return $filesystem;
    }
}

(new ImageResponseTest())->run();
