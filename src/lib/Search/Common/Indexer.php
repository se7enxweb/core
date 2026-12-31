<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Core\Search\Common;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Ibexa\Contracts\Core\Persistence\Content\ContentInfo;
use Ibexa\Contracts\Core\Persistence\Handler as PersistenceHandler;
use Ibexa\Contracts\Core\Search\Handler as SearchHandler;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Psr\Log\LoggerInterface;

/**
 * Base class for the Search Engine Indexer Service aimed to recreate Search Engine Index.
 * Each Search Engine has to extend it on its own.
 */
abstract class Indexer
{
    protected LoggerInterface $logger;

    private ?FailedContentLogger $failedContent = null;

    protected PersistenceHandler $persistenceHandler;

    protected Connection $connection;

    protected SearchHandler $searchHandler;

    public function __construct(
        LoggerInterface $logger,
        PersistenceHandler $persistenceHandler,
        Connection $connection,
        SearchHandler $searchHandler
    ) {
        $this->failedContent = new FailedContentLogger($logger);
        $this->logger = $this->failedContent;
        $this->persistenceHandler = $persistenceHandler;
        $this->connection = $connection;
        $this->searchHandler = $searchHandler;
    }

    /**
     * The content that could not be indexed since the last call.
     *
     * @internal
     *
     * @return int[]
     */
    public function takeFailedContentIds(): array
    {
        return $this->failedContent?->takeFailedContentIds() ?? [];
    }

    /**
     * Get DB Statement to fetch metadata about content objects to be indexed.
     *
     * @param array $fields fields to select
     */
    protected function getContentDbFieldsStmt(array $fields): Result
    {
        $query = $this->connection->createQueryBuilder();
        $query
            ->select(...$fields)
            ->from(ContentGateway::CONTENT_ITEM_TABLE)
            ->where($query->expr()->eq('status', (string) ContentInfo::STATUS_PUBLISHED));

        return $query->executeQuery();
    }
}
