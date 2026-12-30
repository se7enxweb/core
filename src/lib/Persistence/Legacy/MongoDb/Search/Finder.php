<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * Finds contents and locations.
 *
 * MongoDB cannot join quickly, so what a criterion asks of another table is read first and becomes a list of ids. How
 * this is done depends on the size:
 *
 * - When few items are left after everything that is quickly known, the rest is asked for these items only.
 * - For one page of a large result, the items are read in their order, and the rest is asked for a portion at a time
 *   until the page is full.
 * - When that takes too long, and for the total of a large result, the complete lists are read.
 *
 * @internal
 */
final class Finder
{
    /** So many items are few. */
    private const FEW = 2000;

    private const PORTION = 200;

    /** @var Storage */
    private $storage;

    /** @var CriteriaConverter */
    private $criteriaConverter;

    /** @var SortClauseConverter */
    private $sortClauseConverter;

    /** @var int */
    private $few;

    /**
     * @param int $few only tests change it, to get every way with little content
     */
    public function __construct(
        Storage $storage,
        CriteriaConverter $criteriaConverter,
        SortClauseConverter $sortClauseConverter,
        int $few = self::FEW
    ) {
        $this->storage = $storage;
        $this->criteriaConverter = $criteriaConverter;
        $this->sortClauseConverter = $sortClauseConverter;
        $this->few = $few;
    }

    /**
     * @param Condition $always what is asked in addition to the criterion
     * @param array{languages?: string[], useAlwaysAvailable?: bool} $languageSettings
     */
    public function count(
        Target $target,
        CriterionInterface $criterion,
        Condition $always,
        array $languageSettings = []
    ): int {
        return $this->storage->readAtOnce(
            function () use ($target, $criterion, $always, $languageSettings): int {
                $filter = $this->getFilterForFew($target, $criterion, $always, $languageSettings)
                    ?? $this->getCompleteFilter($target, $criterion, $always, $languageSettings);

                return $this->storage->count($target->getTable(), $filter);
            }
        );
    }

    /**
     * @param Condition $always what is asked in addition to the criterion
     * @param SortClause[] $sortClauses
     * @param int $limit 0 for all
     * @param array{languages?: string[], useAlwaysAvailable?: bool} $languageSettings
     *
     * @return array{count: int|null, rows: array<int, array<string, mixed>>}
     */
    public function find(
        Target $target,
        CriterionInterface $criterion,
        Condition $always,
        array $sortClauses,
        int $offset,
        int $limit,
        array $languageSettings = [],
        bool $doCount = true
    ): array {
        // The criteria are looked up one after the other, and they also say what a user may see
        return $this->storage->readAtOnce(
            function () use (
                $target,
                $criterion,
                $always,
                $sortClauses,
                $offset,
                $limit,
                $languageSettings,
                $doCount
            ): array {
                return $this->findAtOnce(
                    $target,
                    $criterion,
                    $always,
                    $sortClauses,
                    $offset,
                    $limit,
                    $languageSettings,
                    $doCount
                );
            }
        );
    }

    /**
     * @param SortClause[] $sortClauses
     * @param array{languages?: string[], useAlwaysAvailable?: bool} $languageSettings
     *
     * @return array{count: int|null, rows: array<int, array<string, mixed>>}
     */
    private function findAtOnce(
        Target $target,
        CriterionInterface $criterion,
        Condition $always,
        array $sortClauses,
        int $offset,
        int $limit,
        array $languageSettings,
        bool $doCount
    ): array {
        $order = $this->sortClauseConverter->getOrder(
            $sortClauses,
            new Context($this->storage, $target, $languageSettings)
        );
        $filter = $this->getFilterForFew($target, $criterion, $always, $languageSettings);
        $isLarge = $filter === null;
        if ($isLarge && $doCount) {
            $filter = $this->getCompleteFilter($target, $criterion, $always, $languageSettings);
        }
        $count = $doCount ? $this->storage->count($target->getTable(), $filter ?? []) : null;
        if ($count !== null && $count <= $offset) {
            return ['count' => $count, 'rows' => []];
        }

        if ($isLarge && $limit > 0 && $offset + $limit < $this->few) {
            $keys = $this->walk($target, $criterion, $always, $languageSettings, $order, $offset + $limit);
            if ($keys !== null) {
                return ['count' => $count, 'rows' => $this->load($target, array_slice($keys, $offset, $limit))];
            }
        }
        $filter = $filter ?? $this->getCompleteFilter($target, $criterion, $always, $languageSettings);

        return ['count' => $count, 'rows' => $this->findSorted($target, $filter, $order, $offset, $limit)];
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array<int, array<string, mixed>>
     */
    private function findSorted(
        Target $target,
        array $filter,
        Order $order,
        int $offset,
        int $limit
    ): array {
        $columns = $order->getColumns();
        if ($columns !== null) {
            return $this->storage->find($target->getTable(), $filter, $columns, $offset, $limit);
        }
        $keys = $order->sort($this->findKeys($target, $filter));

        return $this->load($target, array_slice($keys, $offset, $limit > 0 ? $limit : null));
    }

    /**
     * @param int[] $keys
     *
     * @return array<int, array<string, mixed>> the rows in the order of the keys
     */
    private function load(
        Target $target,
        array $keys
    ): array {
        $rows = array_column(
            $this->storage->find($target->getTable(), [$target->getKey() => ['ids' => $keys]]),
            null,
            $target->getKey()
        );

        return array_values(array_filter(array_map(static function (int $key) use ($rows): ?array {
            return $rows[$key] ?? null;
        }, $keys)));
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, int> $order
     *
     * @return array<int, array<string, int>>
     */
    private function findKeys(
        Target $target,
        array $filter,
        array $order = [],
        int $limit = 0
    ): array {
        return $this->storage->findColumns(
            $target->getTable(),
            array_values(array_unique([$target->getKey(), $target->getContentKey()])),
            $filter,
            $order,
            $limit
        );
    }

    /**
     * @param array{languages?: string[], useAlwaysAvailable?: bool} $languageSettings
     *
     * @return array<string, mixed>|null null when too many items are left
     */
    private function getFilterForFew(
        Target $target,
        CriterionInterface $criterion,
        Condition $always,
        array $languageSettings
    ): ?array {
        $context = new Context($this->storage, $target, $languageSettings, null, $this->few);
        $known = $this->getItemCondition($target, $criterion, $always, $context);
        if ($known->isExact()) {
            return $this->getFilter($target, $known);
        }
        $candidates = $this->findKeys($target, $this->getFilter($target, $known), [], $this->few + 1);

        return count($candidates) > $this->few
            ? null
            : $this->getFilterWithin($target, $criterion, $always, $languageSettings, $candidates);
    }

    /**
     * @param array{languages?: string[], useAlwaysAvailable?: bool} $languageSettings
     *
     * @return array<string, mixed>
     */
    private function getCompleteFilter(
        Target $target,
        CriterionInterface $criterion,
        Condition $always,
        array $languageSettings
    ): array {
        $context = new Context($this->storage, $target, $languageSettings);

        return $this->getFilter($target, $this->getItemCondition($target, $criterion, $always, $context));
    }

    /**
     * @param array{languages?: string[], useAlwaysAvailable?: bool} $languageSettings
     * @param array<int, array<string, int>> $candidates
     *
     * @return array<string, mixed>
     */
    private function getFilterWithin(
        Target $target,
        CriterionInterface $criterion,
        Condition $always,
        array $languageSettings,
        array $candidates
    ): array {
        $contentIds = array_values(array_unique(array_column($candidates, $target->getContentKey())));
        $context = new Context($this->storage, $target, $languageSettings, $contentIds);

        return ['and' => [
            [$target->getKey() => ['ids' => array_column($candidates, $target->getKey())]],
            $this->getFilter($target, $this->getItemCondition($target, $criterion, $always, $context)),
        ]];
    }

    private function getItemCondition(
        Target $target,
        CriterionInterface $criterion,
        Condition $always,
        Context $context
    ): Condition {
        $condition = $this->criteriaConverter->matchAll([
            $always,
            $this->criteriaConverter->getCondition($criterion, $context),
        ]);

        return $target->isContent() ? $condition : $this->criteriaConverter->toLocation($condition, $context);
    }

    /**
     * @return array<string, mixed>
     */
    private function getFilter(
        Target $target,
        Condition $condition
    ): array {
        return $target->isContent() ? $condition->getContent() : $condition->getLocation();
    }

    /**
     * @param array{languages?: string[], useAlwaysAvailable?: bool} $languageSettings
     *
     * @return int[]|null the first keys, null when they were not found quickly
     */
    private function walk(
        Target $target,
        CriterionInterface $criterion,
        Condition $always,
        array $languageSettings,
        Order $order,
        int $wanted
    ): ?array {
        $context = new Context($this->storage, $target, $languageSettings, null, $this->few);
        $columns = $order->getColumns();
        if ($columns !== null) {
            $known = $this->getItemCondition($target, $criterion, $always, $context);
            $items = $this->findKeys($target, $this->getFilter($target, $known), $columns, $this->few);
        } elseif ($order->getContentColumns() !== null) {
            // The locations come in the order of their contents
            $known = $this->criteriaConverter->matchAll([
                $always,
                $this->criteriaConverter->getCondition($criterion, $context),
            ]);
            $items = $this->storage->findColumns(
                ContentGateway::CONTENT_ITEM_TABLE,
                ['id'],
                $known->getContent(),
                $order->getContentColumns(),
                $this->few
            );
        } else {
            return null;
        }

        $keys = [];
        foreach (array_chunk($items, max(1, min(self::PORTION, intdiv($this->few, 2)))) as $portion) {
            if ($columns === null) {
                $position = array_flip(array_column($portion, 'id'));
                $portion = $this->findKeys(
                    $target,
                    ['contentobject_id' => ['ids' => array_column($portion, 'id')]],
                    [$target->getKey() => 1]
                );
                usort($portion, static function (
                    array $a,
                    array $b
                ) use ($position, $target): int {
                    return [$position[$a['contentobject_id']], $a[$target->getKey()]]
                        <=> [$position[$b['contentobject_id']], $b[$target->getKey()]];
                });
            }
            $found = array_flip($this->storage->findColumn(
                $target->getTable(),
                $target->getKey(),
                $this->getFilterWithin($target, $criterion, $always, $languageSettings, $portion)
            ));
            foreach ($portion as $item) {
                if (isset($found[$item[$target->getKey()]])) {
                    $keys[] = $item[$target->getKey()];
                }
            }
            if (count($keys) >= $wanted) {
                return $keys;
            }
        }

        return count($items) < $this->few ? $keys : null;
    }
}
