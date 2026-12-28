<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb\Search\Fixtures;

use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Context;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortKey;

final class OwnMongoDbSortClauseHandler implements SortClauseHandler
{
    public function getSortKey(
        SortClause $sortClause,
        Context $context
    ): ?SortKey {
        return $sortClause instanceof OwnSortClause
            ? SortKey::content('modified', $sortClause->direction === Query::SORT_ASC ? 1 : -1)
            : null;
    }
}
