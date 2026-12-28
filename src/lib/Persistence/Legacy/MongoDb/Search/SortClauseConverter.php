<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use RuntimeException;

/**
 * @internal
 */
final class SortClauseConverter
{
    public const HANDLER_TAG = 'ibexa.mongodb.search.sort_clause_handler';

    /** @var iterable<\Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler> */
    private $handlers;

    /** @var \Ibexa\Core\Persistence\Legacy\MongoDb\Search\SqlHandlers */
    private $sqlHandlers;

    /**
     * @param iterable<\Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler> $handlers
     */
    public function __construct(
        iterable $handlers,
        ?SqlHandlers $sqlHandlers = null
    ) {
        $this->handlers = $handlers;
        $this->sqlHandlers = $sqlHandlers ?? new SqlHandlers();
    }

    /**
     * @param \Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause[] $sortClauses
     */
    public function getOrder(
        array $sortClauses,
        Context $context
    ): Order {
        $keys = [];
        foreach ($sortClauses as $sortClause) {
            $keys[] = $this->getSortKey($sortClause, $context);
        }

        return new Order($context->getStorage(), $context->getTarget(), $keys);
    }

    private function getSortKey(
        SortClause $sortClause,
        Context $context
    ): SortKey {
        if (!$context->getTarget()->acceptsOrder($sortClause)) {
            throw new RuntimeException('No handler available for Sort Clause: ' . get_class($sortClause));
        }
        $sqlHandler = $this->sqlHandlers->findForSortClause($sortClause, $context->getTarget()->isFiltering());
        foreach ($this->handlers as $handler) {
            if ($sqlHandler !== null && SqlHandlers::isFromCore(get_class($handler))) {
                // Core would sort by something else than the handler written for SQL
                continue;
            }
            $key = $handler->getSortKey($sortClause, $context);
            if ($key !== null) {
                return $key;
            }
        }

        throw MissingHandlerException::create(
            get_class($sortClause),
            SortClauseHandler::class,
            self::HANDLER_TAG,
            $sqlHandler
        );
    }
}
