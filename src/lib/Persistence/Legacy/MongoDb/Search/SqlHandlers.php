<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Contracts\Core\Repository\Values\Filter\FilteringCriterion;
use Ibexa\Contracts\Core\Repository\Values\Filter\FilteringSortClause;
use ReflectionClass;
use Throwable;

/**
 * Knows for which criteria and sort clauses a site or a package has written its own handler for SQL.
 *
 * Such a handler cannot work on MongoDB. Without this check the search would leave it out without a word, and answer
 * with what the criterion or sort clause means to core.
 *
 * Only the classes are known, not the services: many handlers ask the SQL database when they are created.
 *
 * @internal
 */
final class SqlHandlers
{
    private const CORE = 'Ibexa\\Core\\';
    private const CORE_CONTRACTS = 'Ibexa\\Contracts\\Core\\';

    /** @var class-string[] */
    private $filterCriterionHandlers;

    /** @var class-string[] */
    private $searchCriterionHandlers;

    /** @var class-string[] */
    private $filterSortClauseHandlers;

    /** @var class-string[] */
    private $searchSortClauseHandlers;

    /** @var array<string, string> */
    private $fieldValueHandlers;

    /**
     * @param class-string[] $filterCriterionHandlers
     * @param class-string[] $searchCriterionHandlers
     * @param class-string[] $filterSortClauseHandlers
     * @param class-string[] $searchSortClauseHandlers
     * @param array<string, string> $fieldValueHandlers field type => class of what compares its values in SQL
     */
    public function __construct(
        array $filterCriterionHandlers = [],
        array $searchCriterionHandlers = [],
        array $filterSortClauseHandlers = [],
        array $searchSortClauseHandlers = [],
        array $fieldValueHandlers = []
    ) {
        $this->filterCriterionHandlers = $filterCriterionHandlers;
        $this->searchCriterionHandlers = $searchCriterionHandlers;
        $this->filterSortClauseHandlers = $filterSortClauseHandlers;
        $this->searchSortClauseHandlers = $searchSortClauseHandlers;
        $this->fieldValueHandlers = $fieldValueHandlers;
    }

    /**
     * @param string $class a handler
     */
    public static function isFromCore(string $class): bool
    {
        return strpos(ltrim($class, '\\'), self::CORE) === 0;
    }

    /**
     * @return string|null the class of the handler, null when there is none
     */
    public function findForCriterion(
        CriterionInterface $criterion,
        bool $isFiltering
    ): ?string {
        if (!$isFiltering) {
            return $this->find($this->searchCriterionHandlers, 'accept', $criterion);
        }

        return $criterion instanceof FilteringCriterion
            ? $this->find($this->filterCriterionHandlers, 'accepts', $criterion)
            : null;
    }

    /**
     * @return string|null the class of the handler, null when there is none
     */
    public function findForSortClause(
        SortClause $sortClause,
        bool $isFiltering
    ): ?string {
        if (!$isFiltering) {
            return $this->find($this->searchSortClauseHandlers, 'accept', $sortClause);
        }

        return $sortClause instanceof FilteringSortClause
            ? $this->find($this->filterSortClauseHandlers, 'accepts', $sortClause)
            : null;
    }

    /**
     * @return string|null the class of the handler, null when there is none
     */
    public function findForFieldType(string $fieldType): ?string
    {
        return $this->fieldValueHandlers[$fieldType] ?? null;
    }

    /**
     * @param class-string[] $classes
     */
    private function find(
        array $classes,
        string $method,
        object $asked
    ): ?string {
        foreach ($classes as $class) {
            if (!self::isFromCore($class) && $this->accepts($class, $method, $asked)) {
                return $class;
            }
        }

        return null;
    }

    /**
     * @param class-string $class
     */
    private function accepts(
        string $class,
        string $method,
        object $asked
    ): bool {
        try {
            $handler = (new ReflectionClass($class))->newInstanceWithoutConstructor();

            return (bool)$handler->$method($asked);
        } catch (Throwable $e) {
            // It needs something from its constructor to answer. It was hardly written for what core knows
            return strpos(get_class($asked), self::CORE_CONTRACTS) !== 0;
        }
    }
}
