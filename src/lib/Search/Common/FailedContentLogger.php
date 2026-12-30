<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Search\Common;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Remembers the content that an indexer logs as not indexed.
 *
 * Indexers go on with the next item after an error and only log it, with the context "contentId". This is the same for
 * all search engines, so none of them has to be changed to tell how many items are missing.
 *
 * @internal
 */
final class FailedContentLogger extends AbstractLogger
{
    /** @var array<int, true> */
    private array $failedContentIds = [];

    private LoggerInterface $logger;

    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    /**
     * @param mixed $level
     * @param string|\Stringable $message
     * @param array<string, mixed> $context
     */
    public function log(
        $level,
        $message,
        array $context = []
    ): void {
        if ($level === LogLevel::ERROR && isset($context['contentId'])) {
            $this->failedContentIds[(int)$context['contentId']] = true;
        }

        $this->logger->log($level, (string)$message, $context);
    }

    /**
     * @return int[] those since the last call
     */
    public function takeFailedContentIds(): array
    {
        $ids = array_keys($this->failedContentIds);
        $this->failedContentIds = [];

        return $ids;
    }
}
