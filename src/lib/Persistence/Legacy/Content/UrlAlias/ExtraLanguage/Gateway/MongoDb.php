<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage\Gateway;

use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * @internal
 */
final class MongoDb extends Gateway
{
    private const string LOCATION_ACTION = 'eznode:';

    public function __construct(private readonly Storage $storage) {}

    public function find(
        string $table,
        array $filter
    ): array {
        $language = $table === self::TABLE ? 'language_id' : 'lang_mask';

        return array_map(
            $this->convert(...),
            array_values($this->storage->find(
                $table,
                $this->getQuery($filter),
                ['parent' => 1, 'text_md5' => 1, $language => 1]
            ))
        );
    }

    public function insert(array $row): void
    {
        $this->storage->insert(self::TABLE, $row);
    }

    public function update(
        int $parentId,
        string $textMD5,
        int $languageId,
        array $values
    ): void {
        $this->storage->update(
            self::TABLE,
            ['parent' => $parentId, 'text_md5' => $textMD5, 'language_id' => $languageId],
            $values
        );
    }

    public function delete(array $filter): int
    {
        return $this->storage->delete(self::TABLE, $this->getQuery($filter));
    }

    public function deleteWithoutLocation(): int
    {
        $locationIds = [];
        foreach ($this->storage->findColumn(self::TABLE, 'action', ['action_type' => 'eznode']) as $action) {
            $locationIds[(string)$action] = (int)substr((string)$action, strlen(self::LOCATION_ACTION));
        }
        $existing = array_flip($this->storage->findColumn(
            LocationGateway::CONTENT_TREE_TABLE,
            'node_id',
            ['node_id' => ['in' => array_values(array_unique($locationIds))]]
        ));
        $actions = array_keys(array_filter($locationIds, static fn (int $id): bool => !isset($existing[$id])));

        return $this->storage->delete(self::TABLE, ['action_type' => 'eznode', 'action' => ['in' => $actions]]);
    }

    public function deleteWithoutParent(): int
    {
        return $this->deleteWithMissing('parent', ['parent' => ['not' => 0]]);
    }

    public function deleteWithBrokenLink(): int
    {
        return $this->deleteWithMissing('link', ['id' => ['differsFrom' => 'link']]);
    }

    public function deletePlacesWithoutChildren(): int
    {
        $filter = ['action_type' => UrlAliasGateway::NOP];
        $ids = array_unique($this->storage->findColumn(self::MAIN_TABLE, 'id', $filter));
        $parentIds = [];
        foreach ([self::MAIN_TABLE, self::TABLE] as $table) {
            $parentIds[] = $this->storage->findColumn($table, 'parent', ['parent' => ['in' => array_values($ids)]]);
        }

        return $this->storage->delete(
            self::MAIN_TABLE,
            $filter + ['id' => ['in' => array_values(array_diff($ids, ...$parentIds))]]
        );
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function deleteWithMissing(
        string $column,
        array $filter
    ): int {
        $count = 0;
        foreach ([self::MAIN_TABLE, self::TABLE] as $table) {
            $ids = array_flip($this->storage->findColumn(self::MAIN_TABLE, 'id'))
                + array_flip($this->storage->findColumn(self::TABLE, 'id'));
            $used = array_unique($this->storage->findColumn($table, $column, $filter));
            $missing = array_values(array_filter($used, static fn (int $id): bool => !isset($ids[$id])));
            $count += $this->storage->delete($table, ['and' => [$filter, [$column => ['in' => $missing]]]]);
        }

        return $count;
    }

    /**
     * @param array<string, int|string|list<int>|list<string>> $filter
     *
     * @return array<string, mixed>
     */
    private function getQuery(array $filter): array
    {
        return array_map(
            static fn (int | string | array $value): int | string | array => is_array($value)
                ? ['in' => array_values(array_unique($value))]
                : $value,
            $filter
        );
    }
}
