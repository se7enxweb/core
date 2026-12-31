<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Core\Persistence\Legacy\URL\Query\CriterionHandler;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Ibexa\Contracts\Core\Repository\Values\URL\Query\Criterion;
use Ibexa\Core\Persistence\Doctrine\LikePattern;
use Ibexa\Core\Persistence\Legacy\URL\Query\CriteriaConverter;
use Ibexa\Core\Persistence\Legacy\URL\Query\CriterionHandler;

class Pattern implements CriterionHandler
{
    public function __construct(
        private readonly Connection $connection
    ) {}

    /**
     * {@inheritdoc}
     */
    public function accept(Criterion $criterion): bool
    {
        return $criterion instanceof Criterion\Pattern;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(
        CriteriaConverter $converter,
        QueryBuilder $queryBuilder,
        Criterion $criterion
    ) {
        /** @var Criterion\Pattern $criterion */
        // The parameter has no name of its own: a second pattern would take the place of the first
        return $queryBuilder->expr()->like(
            'url',
            $queryBuilder->createNamedParameter(
                '%' . LikePattern::escape($criterion->pattern, $this->connection->getDatabasePlatform()) . '%',
                ParameterType::STRING
            ),
            LikePattern::ESCAPE
        );
    }
}
