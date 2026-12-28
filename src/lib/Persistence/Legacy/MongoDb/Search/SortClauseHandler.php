<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;

/**
 * Translates a sort clause for MongoDB. A site can write its own, its service needs the tag of SortClauseConverter.
 */
interface SortClauseHandler
{
    /**
     * @return \Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortKey|null null for a sort clause of another handler
     */
    public function getSortKey(
        SortClause $sortClause,
        Context $context
    ): ?SortKey;
}
