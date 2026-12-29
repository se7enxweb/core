<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler\FieldValue\Handler;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Core\Persistence\Doctrine\LikePattern;
use Ibexa\Core\Persistence\TransformationProcessor;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler\FieldValue\Handler;

/**
 * Content locator gateway implementation using the DoctrineDatabase.
 *
 * Collection value handler is used for creating a filter on a value that is in fact a collection of values,
 * separated by a character.
 * Eg. list of countries, list of Selection options, list of RelationList Content ids
 */
class Collection extends Handler
{
    /**
     * Character separating indexed values.
     *
     * @var string
     */
    protected $separator;

    public function __construct(
        Connection $connection,
        TransformationProcessor $transformationProcessor,
        string $separator
    ) {
        parent::__construct($connection, $transformationProcessor);

        $this->separator = $separator;
    }

    public function handle(
        QueryBuilder $outerQuery,
        QueryBuilder $subQuery,
        Criterion $criterion,
        string $column
    ) {
        switch ($criterion->operator) {
            case Criterion\Operator::LIKE:
            case Criterion\Operator::CONTAINS:
                $expr = $subQuery->expr();
                $value = $this->lowerCase($criterion->value);
                $separator = LikePattern::escape($this->separator);

                if ($criterion->operator === Criterion\Operator::LIKE) {
                    // Allow usage of * as wildcards in ::LIKE
                    $pattern = LikePattern::fromWildcards($value);
                    $isSingleValue = $expr->like(
                        $column,
                        $outerQuery->createNamedParameter($pattern, ParameterType::STRING),
                        LikePattern::ESCAPE
                    );
                } else {
                    $pattern = LikePattern::escape($value);
                    // Compared with the value itself: "=" knows no escape character
                    $isSingleValue = $expr->eq(
                        $column,
                        $outerQuery->createNamedParameter($value, ParameterType::STRING)
                    );
                }

                $filter = $expr->orX(
                    $isSingleValue,
                    $expr->like(
                        $column,
                        $outerQuery->createNamedParameter(
                            '%' . $separator . $pattern,
                            ParameterType::STRING
                        ),
                        LikePattern::ESCAPE
                    ),
                    $expr->like(
                        $column,
                        $outerQuery->createNamedParameter(
                            $pattern . $separator . '%',
                            ParameterType::STRING
                        ),
                        LikePattern::ESCAPE
                    ),
                    $expr->like(
                        $column,
                        $outerQuery->createNamedParameter(
                            '%' . $separator . $pattern . $separator . '%',
                            ParameterType::STRING
                        ),
                        LikePattern::ESCAPE
                    )
                );
                break;

            default:
                $filter = parent::handle($outerQuery, $subQuery, $criterion, $column);
        }

        return $filter;
    }
}

class_alias(Collection::class, 'eZ\Publish\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler\FieldValue\Handler\Collection');
