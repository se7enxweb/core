<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\IO\EventListener;

use Ibexa\Bundle\IO\BinaryStreamResponse;
use Ibexa\Core\IO\IOConfigProvider;
use Ibexa\Core\IO\IOServiceInterface;
use Ibexa\Core\IO\Values\MissingBinaryFile;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Streams the SVG images of file fields (icons and logos), which templates address by their path in the storage.
 *
 * The web server configuration of the platform, like the one of Exponential, publishes these images from
 * "original/image". Every other file of file fields needs the permission the download checks and is not answered here.
 */
final class StreamSvgFileListener implements EventSubscriberInterface
{
    private const PATH = '~^/original/(image/[a-z0-9_-]+\.svg)$~iD';

    /** @var \Ibexa\Core\IO\IOServiceInterface */
    private $ioService;

    /** @var \Ibexa\Core\IO\IOConfigProvider */
    private $ioConfigResolver;

    public function __construct(IOServiceInterface $ioService, IOConfigProvider $ioConfigResolver)
    {
        $this->ioService = $ioService;
        $this->ioConfigResolver = $ioConfigResolver;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Before StreamFileListener, which answers "not found" for everything outside of "images"
            KernelEvents::REQUEST => ['onKernelRequest', 43],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if ($event->getRequestType() !== HttpKernelInterface::MASTER_REQUEST) {
            return;
        }

        $request = $event->getRequest();
        $prefix = rtrim($this->ioConfigResolver->getUrlPrefix(), '/');
        $uri = $request->getPathInfo();
        if (strpos($prefix, '://') !== false) {
            $uri = $request->getSchemeAndHttpHost() . $uri;
        } else {
            $prefix = '/' . ltrim($prefix, '/');
        }

        if (strpos($uri, $prefix) !== 0 || !preg_match(self::PATH, substr($uri, strlen($prefix)), $matches)) {
            return;
        }

        $binaryFile = $this->ioService->loadBinaryFile($matches[1]);
        if ($binaryFile instanceof MissingBinaryFile) {
            return;
        }

        // An SVG image opened by itself is a document: it runs nothing and loads nothing
        $event->setResponse(new BinaryStreamResponse($binaryFile, $this->ioService, 200, [
            'Content-Type' => 'image/svg+xml',
            'Content-Security-Policy' => "sandbox; default-src 'none'; style-src 'unsafe-inline'",
            'X-Content-Type-Options' => 'nosniff',
        ]));
    }
}
