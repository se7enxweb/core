<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\IO\EventListener;

use DateTime;
use Ibexa\Bundle\IO\EventListener\StreamSvgFileListener;
use Ibexa\Core\IO\IOConfigProvider;
use Ibexa\Core\IO\IOServiceInterface;
use Ibexa\Core\IO\Values\BinaryFile;
use Ibexa\Core\IO\Values\MissingBinaryFile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class StreamSvgFileListenerTest extends TestCase
{
    /** @var \Ibexa\Core\IO\IOServiceInterface|\PHPUnit\Framework\MockObject\MockObject */
    private $ioService;

    protected function setUp(): void
    {
        $this->ioService = $this->createMock(IOServiceInterface::class);
    }

    /**
     * @dataProvider provideUrlPrefixes
     */
    public function testStreamsSvgImages(string $urlPrefix): void
    {
        $this->ioService->expects(self::once())->method('loadBinaryFile')->with('image/2356057e.svg')
            ->willReturn(new BinaryFile(['mtime' => new DateTime()]));

        $response = $this->request('/var/site/storage/original/image/2356057e.svg', $urlPrefix)->getResponse();

        self::assertNotNull($response);
        self::assertSame('image/svg+xml', $response->headers->get('Content-Type'));
        self::assertStringContainsString('sandbox', (string)$response->headers->get('Content-Security-Policy'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUrlPrefixes(): iterable
    {
        yield 'path' => ['var/site/storage'];
        yield 'path with slashes' => ['/var/site/storage/'];
        yield 'host' => ['http://localhost/var/site/storage'];
    }

    /**
     * @dataProvider provideOtherPaths
     */
    public function testLeavesOtherFilesAlone(string $path): void
    {
        $this->ioService->expects(self::never())->method('loadBinaryFile');

        self::assertFalse($this->request($path)->hasResponse());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideOtherPaths(): iterable
    {
        yield 'another image format' => ['/var/site/storage/original/image/photo.jpg'];
        yield 'another type of file' => ['/var/site/storage/original/application/report.pdf'];
        yield 'an SVG image of another directory' => ['/var/site/storage/original/text/drawing.svg'];
        yield 'an SVG image below the directory' => ['/var/site/storage/original/image/a/drawing.svg'];
        yield 'a relative path' => ['/var/site/storage/original/image/../application/drawing.svg'];
        yield 'two extensions' => ['/var/site/storage/original/image/report.pdf.svg'];
        yield 'a line break at the end' => ['/var/site/storage/original/image/drawing.svg%0A'];
        yield 'another storage' => ['/var/other/storage/original/image/drawing.svg'];
        yield 'an image field' => ['/var/site/storage/images/drawing.svg'];
    }

    public function testLeavesMissingFilesToOthers(): void
    {
        $this->ioService->method('loadBinaryFile')->willReturn(new MissingBinaryFile());

        self::assertFalse($this->request('/var/site/storage/original/image/gone.svg')->hasResponse());
    }

    private function request(string $path, string $urlPrefix = 'var/site/storage'): RequestEvent
    {
        $configProvider = $this->createMock(IOConfigProvider::class);
        $configProvider->method('getUrlPrefix')->willReturn($urlPrefix);
        $request = new Request([], [], [], [], [], ['REQUEST_URI' => $path, 'HTTP_HOST' => 'localhost']);
        $event = new RequestEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MASTER_REQUEST
        );

        (new StreamSvgFileListener($this->ioService, $configProvider))->onKernelRequest($event);

        return $event;
    }
}
