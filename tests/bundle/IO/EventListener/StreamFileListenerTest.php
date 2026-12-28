<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Tests\Bundle\IO\EventListener;

use DateTime;
use Ibexa\Bundle\IO\BinaryStreamResponse;
use Ibexa\Bundle\IO\EventListener\StreamFileListener;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\IO\IOConfigProvider;
use Ibexa\Core\IO\IOServiceInterface;
use Ibexa\Core\IO\Values\BinaryFile;
use Ibexa\Core\IO\Values\MissingBinaryFile;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

class StreamFileListenerTest extends TestCase
{
    /** @var StreamFileListener */
    private $eventListener;

    /** @var IOServiceInterface|MockObject */
    private $ioServiceMock;

    /** @var IOConfigProvider|MockObject */
    private $ioConfigResolverMock;

    protected function setUp(): void
    {
        $this->ioServiceMock = $this->createMock(IOServiceInterface::class);

        $this->ioConfigResolverMock = $this->createMock(IOConfigProvider::class);

        $this->eventListener = new StreamFileListener($this->ioServiceMock, $this->ioConfigResolverMock);
    }

    public function testDoesNotRespondToNonIoUri()
    {
        $request = $this->createRequest('/Not-an-image');
        $event = $this->createEvent($request);

        $this->configureIoUrlPrefix('var/test/storage');
        $this->ioServiceMock
            ->expects($this->never())
            ->method('loadBinaryFileByUri');

        $this->eventListener->onKernelRequest($event);

        self::assertNull($event->getResponse());
    }

    public function testDoesNotRespondToNoIoRequest()
    {
        $request = $this->createRequest('/Not-an-image', 'bar.fr');
        $event = $this->createEvent($request);

        $this->configureIoUrlPrefix('http://foo.com/var/test/storage');
        $this->ioServiceMock
            ->expects($this->never())
            ->method('loadBinaryFileByUri');

        $this->eventListener->onKernelRequest($event);

        self::assertNull($event->getResponse());
    }

    public function testRespondsToIoUri()
    {
        $uri = '/var/test/storage/images/image.png';
        $this->configureIoUrlPrefix(ltrim($uri, '/'));
        $request = $this->createRequest($uri);

        $event = $this->createEvent($request);

        $binaryFile = new BinaryFile(['mtime' => new DateTime()]);

        $this->ioServiceMock
            ->expects($this->once())
            ->method('loadBinaryFileByUri')
            ->with($uri)
            ->will($this->returnValue($binaryFile));

        $this->eventListener->onKernelRequest($event);

        self::assertTrue($event->hasResponse());
        $expectedResponse = new BinaryStreamResponse($binaryFile, $this->ioServiceMock);
        $response = $event->getResponse();
        // since symfony/symfony v3.2.7 Response sets Date header if not explicitly set
        // @see https://github.com/symfony/symfony/commit/e3d90db74773406fb8fdf07f36cb8ced4d187f62
        $expectedResponse->setDate($response->getDate());
        self::assertEquals(
            $expectedResponse,
            $response
        );
    }

    public function testRespondsToIoRequest()
    {
        $uri = '/var/test/storage/images/image.png';
        $host = 'phoenix-rises.fm';
        $urlPrefix = "http://$host/var/test/storage";
        $this->configureIoUrlPrefix($urlPrefix);
        $request = $this->createRequest($uri, $host);

        $event = $this->createEvent($request);

        $binaryFile = new BinaryFile(['mtime' => new DateTime()]);

        $this->ioServiceMock
            ->expects($this->once())
            ->method('loadBinaryFileByUri')
            ->with(sprintf('http://%s%s', $host, $uri))
            ->will($this->returnValue($binaryFile));

        $this->eventListener->onKernelRequest($event);

        self::assertTrue($event->hasResponse());
        $expectedResponse = new BinaryStreamResponse($binaryFile, $this->ioServiceMock);
        $response = $event->getResponse();
        // since symfony/symfony v3.2.7 Response sets Date header if not explicitly set
        // @see https://github.com/symfony/symfony/commit/e3d90db74773406fb8fdf07f36cb8ced4d187f62
        $expectedResponse->setDate($response->getDate());
        self::assertEquals(
            $expectedResponse,
            $response
        );
    }

    /**
     * @dataProvider provideRelativePaths
     */
    public function testDoesNotResolveRelativePaths(string $path): void
    {
        $this->configureIoUrlPrefix('var/test/storage');
        $this->ioServiceMock->expects(self::never())->method('loadBinaryFileByUri');

        $this->expectException(NotFoundHttpException::class);

        // Not Request::create(), which refuses a backslash; a web server passes it on
        $request = new Request([], [], [], [], [], ['REQUEST_URI' => $path, 'HTTP_HOST' => 'localhost']);
        $this->eventListener->onKernelRequest($this->createEvent($request));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRelativePaths(): iterable
    {
        yield 'parent' => ['/var/test/storage/images/../original/text/file.txt'];
        yield 'parent of a directory' => ['/var/test/storage/images/a/../../original/text/file.txt'];
        yield 'backslashes' => ['/var/test/storage/images/..\\original/text/file.txt'];
        yield 'current directory' => ['/var/test/storage/images/./image.png'];
        yield 'at the end' => ['/var/test/storage/images/..'];
    }

    public function testRespondsToNamesWithDots(): void
    {
        $uri = '/var/test/storage/images/a..b/..image...png';
        $this->configureIoUrlPrefix('var/test/storage');
        $event = $this->createEvent($this->createRequest($uri));
        $this->ioServiceMock
            ->expects(self::once())
            ->method('loadBinaryFileByUri')
            ->with($uri)
            ->willReturn(new BinaryFile(['mtime' => new DateTime()]));

        $this->eventListener->onKernelRequest($event);

        self::assertTrue($event->hasResponse());
    }

    /**
     * @dataProvider provideOriginalImages
     */
    public function testOriginalImagesOfExponentialAreStreamed(
        string $name,
        bool $isSvg
    ): void {
        $uri = '/var/test/storage/original/image/' . $name;
        $originalFileIOService = $this->createMock(IOServiceInterface::class);
        $originalFileIOService
            ->expects(self::once())
            ->method('loadBinaryFileByUri')
            ->with($uri)
            ->willReturn(new BinaryFile(['mtime' => new DateTime()]));
        $this->ioServiceMock->expects(self::never())->method('loadBinaryFileByUri');

        $response = $this->requestOriginal($uri, $originalFileIOService, true)->getResponse();

        self::assertInstanceOf(BinaryStreamResponse::class, $response);
        self::assertSame(
            $isSvg ? "sandbox; default-src 'none'; style-src 'unsafe-inline'" : null,
            $response->headers->get('Content-Security-Policy')
        );
        self::assertSame($isSvg ? 'nosniff' : null, $response->headers->get('X-Content-Type-Options'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideOriginalImages(): iterable
    {
        yield 'svg' => ['logo.svg', true];
        yield 'two extensions, the last one is an image' => ['x.php.svg', true];
        foreach (['png', 'jpg', 'jpeg', 'gif', 'webp'] as $extension) {
            yield $extension => ['photo.' . $extension, false];
        }
    }

    /**
     * @dataProvider provideOtherOriginals
     */
    public function testOtherOriginalsAreNotStreamed(
        string $path,
        bool $isShared = true
    ): void {
        $uri = '/var/test/storage/' . $path;
        $originalFileIOService = $this->createMock(IOServiceInterface::class);
        $originalFileIOService->expects(self::never())->method('loadBinaryFileByUri');
        $this->ioServiceMock->method('loadBinaryFileByUri')->willReturn(new MissingBinaryFile());

        $this->expectException(NotFoundHttpException::class);
        $this->requestOriginal($uri, $originalFileIOService, $isShared);
    }

    /**
     * @return iterable<string, array{0: string, 1?: bool}>
     */
    public static function provideOtherOriginals(): iterable
    {
        yield 'storage not shared' => ['original/image/logo.svg', false];
        yield 'upper case' => ['original/image/logo.SVG'];
        yield 'upper case in part' => ['original/image/photo.Jpg'];
        yield 'image extension is not the last one' => ['original/image/x.svg.txt'];
        yield 'image extension and a dot' => ['original/image/x.svg.'];
        yield 'image extension and a line break' => ['original/image/x.svg%0A'];
        yield 'compressed svg' => ['original/image/x.svgz'];
        yield 'no name' => ['original/image/.svg'];
        yield 'other type' => ['original/image/x.tiff'];
        yield 'file' => ['original/application/protected.pdf'];
        yield 'image in another directory' => ['original/application/protected.svg'];
        yield 'similar directory' => ['original/images/x.svg'];
        yield 'further down' => ['images/original/image/x.svg'];
        yield 'another directory by a relative path' => ['original/image/../application/protected.svg'];
        yield 'another directory by a backslash' => ['original/image/..\\application\\protected.svg'];
    }

    private function requestOriginal(
        string $uri,
        IOServiceInterface $originalFileIOService,
        bool $isShared
    ): RequestEvent {
        $this->configureIoUrlPrefix('var/test/storage');
        $configResolver = $this->createMock(ConfigResolverInterface::class);
        $configResolver->method('hasParameter')->with('io.serve_original_images')->willReturn(true);
        $configResolver->method('getParameter')->with('io.serve_original_images')->willReturn($isShared);
        // Not Request::create(), which refuses a backslash; a web server passes it on
        $event = $this->createEvent(
            new Request([], [], [], [], [], ['REQUEST_URI' => $uri, 'HTTP_HOST' => 'localhost'])
        );

        (new StreamFileListener($this->ioServiceMock, $this->ioConfigResolverMock, $originalFileIOService, $configResolver))
            ->onKernelRequest($event);

        return $event;
    }

    private function configureIoUrlPrefix($urlPrefix)
    {
        $this->ioConfigResolverMock
            ->method('getUrlPrefix')
            ->willReturn($urlPrefix);
    }

    /**
     * @return Request
     */
    protected function createRequest(
        $semanticPath,
        $host = 'localhost'
    ) {
        $request = Request::create(sprintf('http://%s%s', $host, $semanticPath));
        $request->attributes->set('semanticPathinfo', $semanticPath);

        return $request;
    }

    /**
     * @param $request
     *
     * @return RequestEvent
     */
    protected function createEvent($request)
    {
        $event = new RequestEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MASTER_REQUEST
        );

        return $event;
    }
}

class_alias(StreamFileListenerTest::class, 'eZ\Bundle\EzPublishIOBundle\Tests\EventListener\StreamFileListenerTest');
