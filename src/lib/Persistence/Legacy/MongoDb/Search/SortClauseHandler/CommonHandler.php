<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler;

use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause\Target\RandomTarget;
use Ibexa\Core\Persistence\Legacy\Bookmark\Gateway\DoctrineDatabase as BookmarkGateway;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\Section\Gateway as SectionGateway;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway as ContentTypeGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Context;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortKey;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\User\Gateway as UserGateway;

/**
 * Sorts by the content, its section and type, and by the location.
 *
 * @internal
 */
final class CommonHandler implements SortClauseHandler
{
    private const CONTENT_COLUMNS = [
        SortClause\ContentId::class => 'id',
        SortClause\ContentName::class => 'name',
        SortClause\DateModified::class => 'modified',
        SortClause\DatePublished::class => 'published',
    ];

    private const LOCATION_COLUMNS = [
        SortClause\Location\Depth::class => 'depth',
        SortClause\Location\Id::class => 'node_id',
        SortClause\Location\Path::class => 'path_string',
        SortClause\Location\Priority::class => 'priority',
        SortClause\Location\Visibility::class => 'is_invisible',
        SortClause\Trash\DateTrashed::class => 'trashed',
    ];

    /** Column of the content that points to the other table, the table, its key and the column to sort by. */
    private const OTHER_TABLES = [
        SortClause\SectionName::class => ['section_id', SectionGateway::CONTENT_SECTION_TABLE, 'id', 'name'],
        SortClause\Trash\ContentTypeName::class => [
            'content_type_id',
            ContentTypeGateway::CONTENT_TYPE_NAME_TABLE,
            'content_type_id',
            'name',
        ],
        SortClause\Trash\UserLogin::class => ['owner_id', UserGateway::USER_TABLE, 'contentobject_id', 'login'],
    ];

    /** @var PermissionResolver */
    private $permissionResolver;

    public function __construct(PermissionResolver $permissionResolver)
    {
        $this->permissionResolver = $permissionResolver;
    }

    public function getSortKey(
        SortClause $sortClause,
        Context $context
    ): ?SortKey {
        $direction = $sortClause->direction === Query::SORT_ASC ? 1 : -1;
        $storage = $context->getStorage();
        foreach (self::CONTENT_COLUMNS as $class => $column) {
            if ($sortClause instanceof $class) {
                return SortKey::content($column, $direction);
            }
        }
        foreach (self::LOCATION_COLUMNS as $class => $column) {
            if ($sortClause instanceof $class) {
                return $context->getTarget()->isContent()
                    ? $this->getMainLocationKey($storage, $column, $direction)
                    : SortKey::location($column, $direction);
            }
        }
        foreach (self::OTHER_TABLES as $class => $path) {
            if ($sortClause instanceof $class) {
                return $this->getOtherTableKey($storage, $path, $direction);
            }
        }
        if ($sortClause instanceof SortClause\SectionIdentifier) {
            // The search sorts by the id of the section, the filters sort by its identifier
            return $context->getTarget()->isFiltering()
                ? $this->getOtherTableKey(
                    $storage,
                    ['section_id', SectionGateway::CONTENT_SECTION_TABLE, 'id', 'identifier'],
                    $direction
                )
                : SortKey::content('section_id', $direction);
        }
        if ($sortClause instanceof SortClause\Location\IsMainLocation) {
            return $this->getIsMainKey($storage, $direction);
        }
        if ($sortClause instanceof SortClause\Location\Bookmark\Id) {
            return $this->getBookmarkKey($context, $direction);
        }

        if (!$sortClause instanceof SortClause\Random) {
            return null;
        }
        $target = $sortClause->targetData;

        return $this->getRandomKey($target instanceof RandomTarget ? $target->seed : null, $direction);
    }

    private function getMainLocationKey(
        Storage $storage,
        string $column,
        int $direction
    ): SortKey {
        return SortKey::values([$direction], function (array $contentIds) use ($storage, $column): array {
            $values = array_column($storage->findColumns(
                LocationGateway::CONTENT_TREE_TABLE,
                ['contentobject_id', $column],
                ['contentobject_id' => ['ids' => $contentIds], 'node_id' => ['sameAs' => 'main_node_id']]
            ), $column, 'contentobject_id');

            return $this->pick($contentIds, $values);
        });
    }

    /**
     * @param array{string, string, string, string} $path
     */
    private function getOtherTableKey(
        Storage $storage,
        array $path,
        int $direction
    ): SortKey {
        list($pointer, $table, $key, $column) = $path;

        return SortKey::values([$direction], function (array $contentIds) use (
            $storage,
            $pointer,
            $table,
            $key,
            $column
        ): array {
            $pointers = array_column($storage->findColumns(
                ContentGateway::CONTENT_ITEM_TABLE,
                ['id', $pointer],
                ['id' => ['ids' => array_values(array_unique($contentIds))]]
            ), $pointer, 'id');
            $values = array_column($storage->findColumns(
                $table,
                [$key, $column],
                [$key => ['ids' => array_values(array_unique($pointers))]]
            ), $column, $key);

            return $this->pick(array_map(static function (int $id) use ($pointers): int {
                return $pointers[$id] ?? 0;
            }, $contentIds), $values);
        });
    }

    private function getIsMainKey(
        Storage $storage,
        int $direction
    ): SortKey {
        return SortKey::values([$direction], static function (
            array $contentIds,
            array $keys
        ) use ($storage): array {
            $mainIds = array_flip($storage->findColumn(
                LocationGateway::CONTENT_TREE_TABLE,
                'node_id',
                ['node_id' => ['ids' => $keys, 'sameAs' => 'main_node_id']]
            ));

            return array_map(static function (int $key) use ($mainIds): array {
                return [isset($mainIds[$key]) ? 1 : 0];
            }, $keys);
        });
    }

    private function getBookmarkKey(
        Context $context,
        int $direction
    ): SortKey {
        $userId = $this->permissionResolver->getCurrentUserReference()->getUserId();

        return SortKey::values([$direction], function (
            array $contentIds,
            array $keys
        ) use ($context, $userId): array {
            $storage = $context->getStorage();
            $locationIds = $keys;
            if ($context->getTarget()->isContent()) {
                $mainIds = array_column($storage->findColumns(
                    LocationGateway::CONTENT_TREE_TABLE,
                    ['contentobject_id', 'node_id'],
                    ['contentobject_id' => ['ids' => $contentIds], 'node_id' => ['sameAs' => 'main_node_id']]
                ), 'node_id', 'contentobject_id');
                $locationIds = array_map(static function (int $id) use ($mainIds): int {
                    return $mainIds[$id] ?? 0;
                }, $contentIds);
            }

            return $this->pick($locationIds, array_column($storage->findColumns(
                BookmarkGateway::TABLE_BOOKMARKS,
                ['id', 'node_id'],
                ['user_id' => $userId]
            ), 'id', 'node_id'));
        });
    }

    /**
     * With a seed the order is the same every time, so the pages of a list fit together.
     */
    private function getRandomKey(
        ?int $seed,
        int $direction
    ): SortKey {
        return SortKey::values([$direction], static function (
            array $contentIds,
            array $keys
        ) use ($seed): array {
            return array_map(static function (int $key) use ($seed): array {
                return [$seed === null ? random_int(0, PHP_INT_MAX) : crc32($seed . ':' . $key)];
            }, $keys);
        });
    }

    /**
     * @param int[] $ids
     * @param array<int, mixed> $values
     *
     * @return array<int, array{mixed}>
     */
    private function pick(
        array $ids,
        array $values
    ): array {
        return array_map(static function (int $id) use ($values): array {
            return [$values[$id] ?? null];
        }, $ids);
    }
}
