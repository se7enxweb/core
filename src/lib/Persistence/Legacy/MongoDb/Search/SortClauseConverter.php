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
    /** @var iterable<\Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler> */
    private $handlers;

    /**
     * @param iterable<\Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler> $handlers
     */
    public function __construct(iterable $handlers)
    {
        $this->handlers = $handlers;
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
        $handlers = $context->getTarget()->acceptsOrder($sortClause) ? $this->handlers : [];
        foreach ($handlers as $handler) {
            $key = $handler->getSortKey($sortClause, $context);
            if ($key !== null) {
                return $key;
            }
        }

        throw new RuntimeException('No handler available for Sort Clause: ' . get_class($sortClause));
    }
}
