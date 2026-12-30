<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Maintenance\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway as ContentTypeGateway;
use Ibexa\Core\Persistence\Legacy\Maintenance\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * @internal
 */
final class MongoDb extends Gateway
{
    /** @var Storage */
    private $storage;

    public function __construct(Storage $storage)
    {
        $this->storage = $storage;
    }

    public function findContentWithManyVersions(
        int $keep,
        ?int $status,
        array $excludedContentTypes
    ): array {
        // Not at one moment: the list can take long, and the command loads the versions of each item again
        $ids = array_column($this->storage->findGroups(
            ContentGateway::CONTENT_VERSION_TABLE,
            ['contentobject_id', 'status'],
            ['status' => $status ?? ['not' => VersionInfo::STATUS_PUBLISHED]],
            $keep
        ), 'contentobject_id');
        if ($ids === []) {
            return [];
        }

        $typeIds = $this->storage->findColumn(
            ContentTypeGateway::CONTENT_TYPE_TABLE,
            'id',
            $excludedContentTypes === [] ? [] : ['identifier' => ['notIn' => array_values($excludedContentTypes)]]
        );
        $existingIds = $this->storage->findColumn(ContentGateway::CONTENT_ITEM_TABLE, 'id', [
            'content_type_id' => ['in' => array_values(array_unique($typeIds))],
            'id' => ['ids' => array_values(array_unique($ids))],
        ]);

        return array_values(array_intersect($ids, $existingIds));
    }

    public function countDates(
        array $fieldTypes,
        ?int $from,
        ?int $to
    ): int {
        $rows = $this->aggregateDates($fieldTypes, $from, $to, [['$count' => 'rows']]);

        return (int)($rows[0]['rows'] ?? 0);
    }

    public function findDates(
        array $fieldTypes,
        ?int $from,
        ?int $to,
        int $offset,
        int $limit
    ): array {
        // The order makes sure that no field is left out or changed twice when the next part is read
        $rows = $this->aggregateDates($fieldTypes, $from, $to, [
            ['$sort' => ['id' => 1, 'version' => 1]],
            ['$skip' => $offset],
            ['$limit' => $limit],
            ['$project' => ['_id' => 0, 'id' => 1, 'version' => 1, 'data_int' => 1]],
        ]);

        return array_map(static fn (array $row): array => [
            'id' => (int)$row['id'],
            'version' => (int)$row['version'],
            'data_int' => (int)$row['data_int'],
        ], $rows);
    }

    public function updateDate(
        int $fieldId,
        int $versionNo,
        int $timestamp
    ): void {
        $this->storage->update(
            ContentGateway::CONTENT_FIELD_TABLE,
            ['id' => $fieldId, 'version' => $versionNo],
            ['data_int' => $timestamp, 'sort_key_int' => $timestamp]
        );
    }

    public function findDuplicateFields(int $limit = 0): array
    {
        return $this->storage->findGroups(
            ContentGateway::CONTENT_FIELD_TABLE,
            ['version', 'content_type_field_definition_id', 'contentobject_id', 'language_id', 'language_code'],
            [],
            1,
            $limit
        );
    }

    public function countDuplicateFields(): int
    {
        return count($this->findDuplicateFields());
    }

    public function findDuplicateFieldIds(array $field): array
    {
        $ids = array_column(
            $this->storage->findColumns(ContentGateway::CONTENT_FIELD_TABLE, ['id'], $field, ['id' => 1]),
            'id'
        );

        return array_slice($ids, 1);
    }

    public function deleteFields(
        array $ids,
        int $versionNo
    ): int {
        return $this->storage->delete(
            ContentGateway::CONTENT_FIELD_TABLE,
            ['id' => ['ids' => $ids], 'version' => $versionNo]
        );
    }

    /**
     * @param string[] $fieldTypes
     * @param array<int, array<string, mixed>> $steps what to do with the fields found
     *
     * @return array<int, array<string, mixed>>
     */
    private function aggregateDates(
        array $fieldTypes,
        ?int $from,
        ?int $to,
        array $steps
    ): array {
        $pipeline = [['$match' => $this->storage->getQuery(
            ContentGateway::CONTENT_FIELD_TABLE,
            ['data_type_string' => ['in' => $fieldTypes], 'data_int' => ['gt' => 0]]
        )]];
        $modified = array_filter(['$gte' => $from, '$lte' => $to], 'is_int');
        if ($modified !== []) {
            $pipeline[] = ['$lookup' => [
                'from' => $this->storage->getCollection(ContentGateway::CONTENT_VERSION_TABLE),
                'let' => ['content' => '$contentobject_id', 'version' => '$version'],
                'pipeline' => [
                    ['$match' => [
                        '$expr' => ['$and' => [
                            ['$eq' => ['$contentobject_id', '$$content']],
                            ['$eq' => ['$version', '$$version']],
                        ]],
                        'modified' => $modified,
                    ]],
                    ['$project' => ['_id' => 1]],
                ],
                'as' => 'versions',
            ]];
            $pipeline[] = ['$match' => ['versions' => ['$ne' => []]]];
        }

        return $this->storage->getConnection()->aggregate(
            $this->storage->getCollection(ContentGateway::CONTENT_FIELD_TABLE),
            array_merge($pipeline, $steps),
            ['allowDiskUse' => true]
        );
    }
}
