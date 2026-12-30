<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command;

use Doctrine\DBAL\Connection;
use Error;
use Ibexa\Contracts\Core\Persistence\Handler as PersistenceHandler;
use Ibexa\Contracts\Core\Search\Handler as SearchHandler;
use Ibexa\Core\Search\Common\IncrementalIndexer;
use Psr\Log\LoggerInterface;

/**
 * Indexes a portion only as a whole, as a search server does, and fails with chosen items.
 */
final class FaultyIndexer extends IncrementalIndexer
{
    /** @var int[] */
    public array $indexed = [];

    public int $calls = 0;

    public int $commits = 0;

    /** @var int[] */
    private array $logged;

    /** @var int[] */
    private array $broken;

    /**
     * @param int[] $logged
     * @param int[] $broken
     */
    public function __construct(
        LoggerInterface $logger,
        PersistenceHandler $persistenceHandler,
        Connection $connection,
        SearchHandler $searchHandler,
        array $logged,
        array $broken
    ) {
        $this->logged = $logged;
        $this->broken = $broken;
        parent::__construct($logger, $persistenceHandler, $connection, $searchHandler);
    }

    /**
     * @param int[] $contentIds
     * @param bool $commit
     */
    public function updateSearchIndex(
        array $contentIds,
        $commit
    ): void {
        ++$this->calls;
        $documents = [];
        foreach ($contentIds as $contentId) {
            if (in_array($contentId, $this->broken, true)) {
                throw new Error('Broken');
            }
            if (in_array($contentId, $this->logged, true)) {
                $this->logger->error('Unable to index the content', ['contentId' => $contentId]);

                continue;
            }
            $documents[] = $contentId;
        }
        array_push($this->indexed, ...$documents);
        $this->commits += $commit ? 1 : 0;
    }

    public function purge(): void
    {
        $this->indexed = [];
    }

    public function getName(): string
    {
        return 'Faulty';
    }
}
