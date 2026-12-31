<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Core\Persistence\Cache;

use Ibexa\Contracts\Core\Persistence\TransactionHandler as TransactionHandlerInterface;
use Ibexa\Core\Persistence\TransactionState;

/**
 * Persistence Transaction Cache Handler class.
 */
class TransactionHandler extends AbstractInMemoryPersistenceHandler implements TransactionHandlerInterface, TransactionState
{
    public function isTransactionActive(): bool
    {
        $handler = $this->persistenceHandler->transactionHandler();

        // A handler that cannot tell counts as being in one, as nothing may be repeated or divided then
        return !$handler instanceof TransactionState || $handler->isTransactionActive();
    }

    /**
     * {@inheritdoc}
     */
    public function beginTransaction()
    {
        $this->cache->beginTransaction();

        $this->logger->logCall(__METHOD__);
        $this->persistenceHandler->transactionHandler()->beginTransaction();
    }

    /**
     * {@inheritdoc}
     */
    public function commit()
    {
        $this->logger->logCall(__METHOD__);
        $this->persistenceHandler->transactionHandler()->commit();

        $this->cache->commitTransaction();
    }

    /**
     * {@inheritdoc}
     */
    public function rollback()
    {
        $this->logger->logCall(__METHOD__);
        $this->persistenceHandler->transactionHandler()->rollback();

        $this->cache->rollbackTransaction();
    }
}
