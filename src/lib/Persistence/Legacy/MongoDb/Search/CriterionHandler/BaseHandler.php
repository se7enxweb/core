<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriterionHandler;

use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion\Operator;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriterionHandler;
use RuntimeException;

/**
 * @internal
 */
abstract class BaseHandler implements CriterionHandler
{
    private const COMPARISONS = [
        Operator::GT => 'gt',
        Operator::GTE => 'gte',
        Operator::LT => 'lt',
        Operator::LTE => 'lte',
    ];

    /**
     * @param mixed $value
     *
     * @return array<string, mixed> the condition of one column, see Storage
     */
    protected function compare(
        string $operator,
        $value
    ): array {
        $values = is_array($value) ? array_values($value) : [$value];
        if ($operator === Operator::IN) {
            return ['in' => $values];
        }
        if ($operator === Operator::EQ) {
            return ['in' => [$values[0]]];
        }
        if ($operator === Operator::BETWEEN) {
            return ['gte' => $values[0], 'lte' => $values[1]];
        }
        if (isset(self::COMPARISONS[$operator])) {
            return [self::COMPARISONS[$operator] => $values[0]];
        }

        throw new RuntimeException(sprintf('Unknown operator "%s"', $operator));
    }

    /**
     * @return array<int, mixed>
     */
    protected function getValues(Criterion $criterion): array
    {
        return array_values((array)$criterion->value);
    }
}
