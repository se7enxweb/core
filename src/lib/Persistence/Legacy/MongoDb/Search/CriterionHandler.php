<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;

/**
 * Translates a criterion for MongoDB. A site can write its own, its service needs the tag of CriteriaConverter.
 */
interface CriterionHandler
{
    /**
     * @return \Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition|null null for a criterion of another handler
     */
    public function getCondition(
        CriterionInterface $criterion,
        Context $context
    ): ?Condition;
}
