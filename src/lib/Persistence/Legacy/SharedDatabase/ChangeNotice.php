<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Tells an Exponential that shares the database that something has changed, by giving one entry of its site data a new
 * random value. Exponential compares it with the last one it has seen, and lets what it has cached expire.
 *
 * The entry is written after the outermost commit: whoever sees it then sees the change as well, and editors do not
 * wait for each other. An error is logged and never stops a change that is saved already.
 *
 * @internal
 */
class ChangeNotice
{
    /** The name and the meaning of the value are an agreement with Exponential. */
    public const string NAME = 'exp-platform-changes';

    /** @var SiteData */
    private $siteData;

    /** @var LoggerInterface */
    private $logger;

    /** @var bool */
    private $isPlanned = false;

    /** @var bool */
    private $isDue = false;

    /** @var bool */
    private $isErrorLogged = false;

    public function __construct(
        SiteData $siteData,
        ?LoggerInterface $logger = null
    ) {
        $this->siteData = $siteData;
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Something has changed, maybe in a transaction that is still open.
     */
    public function plan(): void
    {
        $this->isPlanned = true;
    }

    /**
     * The transaction was rolled back. A notice that is late, because it could not be written, stays due.
     */
    public function cancel(): void
    {
        $this->isPlanned = false;
    }

    /**
     * Writes the notice if there is one. Must not be called within a transaction. Never throws; what could not be
     * written is tried again with the next call.
     */
    public function send(): void
    {
        $this->isDue = $this->isDue || $this->isPlanned;
        $this->isPlanned = false;
        if (!$this->isDue) {
            return;
        }

        try {
            $this->siteData->replaceValue(self::NAME, bin2hex(random_bytes(16)));
            $this->isDue = false;
        } catch (Throwable $e) {
            if (!$this->isErrorLogged) {
                $this->isErrorLogged = true;
                $this->logger->error(
                    'Exponential could not be told about a change. The change is saved, but Exponential can go on showing ' .
                    'the old content until its content caches are cleared: ' . $e->getMessage(),
                    ['exception' => $e]
                );
            }

            return;
        }
        if ($this->isErrorLogged) {
            $this->isErrorLogged = false;
            $this->logger->notice('Exponential is told about changes again.');
        }
    }
}
