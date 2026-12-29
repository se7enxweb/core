<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\EventListener;

use Ibexa\Core\Persistence\Legacy\SharedDatabase\ChangeCheck;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Looks for changes made in the Exponential kernel that shares the database: for most of them before the request is
 * handled, for the ones that take longer to find after the response was sent.
 */
final class ExponentialChangeListener implements EventSubscriberInterface
{
    /** For the health check of a proxy that answers all other requests from its cache. */
    public const string PATH = '/exponential/check-changes';

    /** @var ChangeCheck */
    private $check;

    public function __construct(ChangeCheck $check)
    {
        $this->check = $check;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // After the siteaccess is known (45), which decides about the caches, and before the routing (32)
            KernelEvents::REQUEST => ['onKernelRequest', 40],
            KernelEvents::TERMINATE => 'onKernelTerminate',
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if ($event->getRequestType() !== HttpKernelInterface::MAIN_REQUEST) {
            return;
        }

        $this->check->checkChanges();
        if ($event->getRequest()->getPathInfo() === self::PATH) {
            $event->setResponse(new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store, private']));
        }
    }

    public function onKernelTerminate(TerminateEvent $event): void
    {
        $this->check->checkContent();
    }
}
