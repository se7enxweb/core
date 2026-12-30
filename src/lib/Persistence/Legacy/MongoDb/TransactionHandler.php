<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\TransactionHandler as TransactionHandlerInterface;
use Ibexa\Core\Persistence\Legacy\Content\Language\CachingHandler;
use Ibexa\Core\Persistence\Legacy\Content\Language\CachingHandler as CachingLanguageHandler;
use Ibexa\Core\Persistence\Legacy\Content\Type\MemoryCachingHandler;
use Ibexa\Core\Persistence\Legacy\Content\Type\MemoryCachingHandler as CachingContentTypeHandler;
use Ibexa\Core\Persistence\TransactionState;
use Ibexa\DoctrineSchema\MongoDb\Connection;

/**
 * @internal
 */
final class TransactionHandler implements TransactionHandlerInterface, TransactionState
{
    /** @var Connection */
    private $connection;

    /** @var MemoryCachingHandler|null */
    private $contentTypeHandler;

    /** @var CachingHandler|null */
    private $languageHandler;

    public function __construct(
        Connection $connection,
        ?CachingContentTypeHandler $contentTypeHandler = null,
        ?CachingLanguageHandler $languageHandler = null
    ) {
        $this->connection = $connection;
        $this->contentTypeHandler = $contentTypeHandler;
        $this->languageHandler = $languageHandler;
    }

    public function isTransactionActive(): bool
    {
        return $this->connection->isTransactionActive();
    }

    public function beginTransaction(): void
    {
        $this->connection->beginTransaction();
    }

    public function commit(): void
    {
        $this->connection->commit();
    }

    public function rollback(): void
    {
        // A commit that was refused has ended the transaction already
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        if ($this->contentTypeHandler !== null) {
            $this->contentTypeHandler->clearCache();
        }
        if ($this->languageHandler !== null) {
            $this->languageHandler->clearCache();
        }
    }
}
