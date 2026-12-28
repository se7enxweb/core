<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * The order of a result. Items that are equal in it are sorted by their id, so the pages of a list fit together.
 *
 * @internal
 */
final class Order
{
    /** @var \Ibexa\Core\Persistence\Legacy\MongoDb\Storage */
    private $storage;

    /** @var \Ibexa\Core\Persistence\Legacy\MongoDb\Search\Target */
    private $target;

    /** @var \Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortKey[] */
    private $keys;

    /**
     * @param \Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortKey[] $keys
     */
    public function __construct(
        Storage $storage,
        Target $target,
        array $keys
    ) {
        $this->storage = $storage;
        $this->target = $target;
        $this->keys = $keys;
    }

    /**
     * The order in columns of the table that is searched, null when it needs something else.
     *
     * @return array<string, int>|null
     */
    public function getColumns(): ?array
    {
        $columns = [];
        foreach ($this->keys as $key) {
            $column = $this->target->isContent() ? $key->getContentColumn() : $key->getLocationColumn();
            if ($column === null && $key->getContentColumn() === 'id') {
                $column = $this->target->getContentKey();
            }
            if ($column === null) {
                return null;
            }
            $columns += [$column => $key->getDirections()[0]];
        }

        return $columns + [$this->target->getKey() => 1];
    }

    /**
     * The order in columns of the content, for locations that are sorted by nothing else.
     *
     * @return array<string, int>|null
     */
    public function getContentColumns(): ?array
    {
        $columns = [];
        foreach ($this->keys as $key) {
            if ($key->getContentColumn() === null) {
                return null;
            }
            $columns += [$key->getContentColumn() => $key->getDirections()[0]];
        }

        return $columns + ['id' => 1];
    }

    /**
     * @param array<int, array<string, int>> $rows with the key and the id of the content
     *
     * @return int[] the keys in the right order
     */
    public function sort(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $keys = array_column($rows, $this->target->getKey());
        $contentIds = array_column($rows, $this->target->getContentKey());

        $values = array_fill(0, count($keys), []);
        $directions = [];
        foreach ($this->keys as $sortKey) {
            array_push($directions, ...$sortKey->getDirections());
            foreach ($this->loadValues($sortKey, $contentIds, $keys) as $i => $parts) {
                array_push($values[$i], ...$parts);
            }
        }
        // As in getContentColumns() and getColumns()
        if ($this->getContentColumns() !== null) {
            $directions[] = 1;
            foreach ($contentIds as $i => $contentId) {
                $values[$i][] = $contentId;
            }
        }
        $directions[] = 1;
        foreach ($keys as $i => $key) {
            $values[$i][] = $key;
        }

        uasort($values, static function (array $a, array $b) use ($directions): int {
            foreach ($directions as $part => $direction) {
                if ($a[$part] === null || $b[$part] === null) {
                    // PHP takes null for the same as 0 and ''
                    $result = ($a[$part] !== null) <=> ($b[$part] !== null);
                } else {
                    $result = is_string($a[$part]) && is_string($b[$part])
                        ? strcmp($a[$part], $b[$part])
                        : $a[$part] <=> $b[$part];
                }
                if ($result !== 0) {
                    return $result * $direction;
                }
            }

            return 0;
        });

        return array_map(static function (int $i) use ($keys): int {
            return $keys[$i];
        }, array_keys($values));
    }

    /**
     * @param int[] $contentIds
     * @param int[] $keys
     *
     * @return array<int, array<int, mixed>|null>
     */
    private function loadValues(
        SortKey $sortKey,
        array $contentIds,
        array $keys
    ): array {
        if ($sortKey->getContentColumn() !== null) {
            return $this->loadColumn(
                ContentGateway::CONTENT_ITEM_TABLE,
                'id',
                $sortKey->getContentColumn(),
                $contentIds
            );
        }

        return $sortKey->getLocationColumn() !== null
            ? $this->loadColumn(
                $this->target->getTable(),
                $this->target->getKey(),
                $sortKey->getLocationColumn(),
                $keys
            )
            : $sortKey->loadValues($contentIds, $keys);
    }

    /**
     * @param int[] $ids
     *
     * @return array<int, array{mixed}>
     */
    private function loadColumn(
        string $table,
        string $key,
        string $column,
        array $ids
    ): array {
        $values = array_column(
            $this->storage->findColumns($table, [$key, $column], [$key => ['ids' => array_values(array_unique($ids))]]),
            $column,
            $key
        );

        return array_map(static function (int $id) use ($values): array {
            return [$values[$id] ?? null];
        }, $ids);
    }
}
