<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Bundle\IO\EventListener;

use Ibexa\Bundle\IO\BinaryStreamResponse;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\IO\IOConfigProvider;
use Ibexa\Core\IO\IOServiceInterface;
use Ibexa\Core\IO\Values\MissingBinaryFile;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Listens for IO files requests, and streams them.
 */
class StreamFileListener implements EventSubscriberInterface
{
    /**
     * The files of storage/original that Exponential serves without a permission check: its rule in .htaccess_root,
     * case-sensitive like there. All others are downloads, which check the permission.
     */
    private const ORIGINAL_IMAGE = '#^original/image/.+\.(png|jpe?g|gif|webp|svg)$#D';

    /** The headers Exponential's server rules send with SVG images: opened directly, they run and load nothing */
    private const SVG_HEADERS = [
        'Content-Security-Policy' => "sandbox; default-src 'none'; style-src 'unsafe-inline'",
        'X-Content-Type-Options' => 'nosniff',
    ];

    /** @var IOServiceInterface */
    private $ioService;

    /** @var IOConfigProvider */
    private $ioConfigResolver;

    /** @var IOServiceInterface|null */
    private $originalFileIOService;

    /** @var ConfigResolverInterface|null */
    private $configResolver;

    public function __construct(
        IOServiceInterface $ioService,
        IOConfigProvider $ioConfigResolver,
        ?IOServiceInterface $originalFileIOService = null,
        ?ConfigResolverInterface $configResolver = null
    ) {
        $this->ioService = $ioService;
        $this->ioConfigResolver = $ioConfigResolver;
        $this->originalFileIOService = $originalFileIOService;
        $this->configResolver = $configResolver;
    }

    public static function getSubscribedEvents()
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 42],
        ];
    }

    public function onKernelRequest(RequestEvent $event)
    {
        if ($event->getRequestType() !== HttpKernelInterface::MASTER_REQUEST) {
            return;
        }

        $request = $event->getRequest();
        $urlPrefix = $this->ioConfigResolver->getUrlPrefix();
        $pathInfo = $request->getPathInfo();

        if (strpos($urlPrefix, '://') !== false) {
            $uri = $request->getSchemeAndHttpHost() . $pathInfo;
        } else {
            $uri = $pathInfo;
        }

        if (!$this->isIoUri($uri, $urlPrefix)) {
            return;
        }

        // The storage resolves "..", which would lead from the images to files that are not public
        if (preg_match('#(^|[/\\\\])\.\.?([/\\\\]|$)#', $pathInfo) === 1) {
            throw new NotFoundHttpException("Could not find 'BinaryFile' with identifier '$uri'");
        }

        $ioService = $this->ioService;
        $headers = [];
        if ($this->originalFileIOService !== null && $this->isOriginalImage($uri, $urlPrefix)) {
            $ioService = $this->originalFileIOService;
            $headers = substr($uri, -4) === '.svg' ? self::SVG_HEADERS : [];
        }

        $binaryFile = $ioService->loadBinaryFileByUri($uri);
        if ($binaryFile instanceof MissingBinaryFile) {
            throw new NotFoundHttpException("Could not find 'BinaryFile' with identifier '$uri'");
        }

        $event->setResponse(
            new BinaryStreamResponse(
                $binaryFile,
                $ioService,
                Response::HTTP_OK,
                $headers
            )
        );
    }

    /**
     * Tests if $uri is an IO file uri root.
     *
     * @param string $uri
     * @param string $urlPrefix
     *
     * @return bool
     */
    private function isIoUri(
        $uri,
        $urlPrefix
    ) {
        return strpos(ltrim($uri, '/'), $urlPrefix) === 0;
    }

    /**
     * Tests if $uri is an image Exponential serves from storage/original, and its storage is the one in use.
     */
    private function isOriginalImage(
        string $uri,
        string $urlPrefix
    ): bool {
        $path = ltrim(substr(ltrim($uri, '/'), strlen($urlPrefix)), '/');

        return preg_match(self::ORIGINAL_IMAGE, $path) === 1
            && $this->configResolver !== null
            && $this->configResolver->hasParameter('io.serve_original_images')
            && $this->configResolver->getParameter('io.serve_original_images') === true;
    }
}

class_alias(StreamFileListener::class, 'eZ\Bundle\EzPublishIOBundle\EventListener\StreamFileListener');
