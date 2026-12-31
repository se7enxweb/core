<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\Type\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\Type;
use Ibexa\Contracts\Core\Persistence\Content\Type\FieldDefinition;
use Ibexa\Contracts\Core\Persistence\Content\Type\Group;
use Ibexa\Contracts\Core\Persistence\Content\Type\Group\UpdateStruct as GroupUpdateStruct;
use Ibexa\Contracts\Core\Persistence\Content\Type\Handler;
use Ibexa\Contracts\Core\Repository\Exceptions\NotImplementedException;
use Ibexa\Contracts\Core\Repository\Values\ContentType\Query\ContentTypeQuery;
use Ibexa\Contracts\Core\Repository\Values\ContentType\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\ContentType\Query\CriterionInterface;
use Ibexa\Contracts\Core\Repository\Values\ContentType\Query\SortClause;
use Ibexa\Core\Base\Exceptions\NotFoundException;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\Legacy\Content\MultilingualStorageFieldDefinition;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldDefinition;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Throwable;

/**
 * @internal Gateway implementation is considered internal. Use Persistence content type Handler instead.
 *
 * @see Handler
 */
final class MongoDb extends Gateway
{
    private const array TYPE_COLUMNS = [
        'id', 'status', 'serialized_name_list', 'serialized_description_list', 'identifier', 'created', 'modified',
        'modifier_id', 'creator_id', 'remote_id', 'url_alias_name', 'contentobject_name', 'is_container',
        'initial_language_id', 'always_available', 'sort_field', 'sort_order', 'language_mask',
    ];

    private const array FIELD_COLUMNS = [
        'id', 'serialized_name_list', 'serialized_description_list', 'identifier', 'category', 'data_type_string',
        'can_translate', 'is_required', 'is_information_collector', 'is_searchable', 'is_thumbnail', 'placement',
        'data_float1', 'data_float2', 'data_float3', 'data_float4', 'data_int1', 'data_int2', 'data_int3', 'data_int4',
        'data_text1', 'data_text2', 'data_text3', 'data_text4', 'data_text5', 'serialized_data_text',
    ];

    private const array TRANSLATION_COLUMNS = ['name', 'description', 'language_id', 'data_text', 'data_json'];

    public function __construct(
        private readonly Storage $storage,
        private readonly MaskGenerator $languageMaskGenerator
    ) {}

    public function insertGroup(Group $group): int
    {
        return (int)$this->storage->insert(self::CONTENT_TYPE_GROUP_TABLE, [
            'created' => $group->created,
            'creator_id' => $group->creatorId,
            'modified' => $group->modified,
            'modifier_id' => $group->modifierId,
            'name' => $group->identifier,
            'is_system' => (int)$group->isSystem,
        ]);
    }

    public function updateGroup(GroupUpdateStruct $group): void
    {
        $this->storage->update(self::CONTENT_TYPE_GROUP_TABLE, ['id' => $group->id], [
            'modified' => $group->modified,
            'modifier_id' => $group->modifierId,
            'name' => $group->identifier,
            'is_system' => (int)$group->isSystem,
        ]);
    }

    public function countTypes(?ContentTypeQuery $query = null): int
    {
        return count(array_unique($this->storage->findColumn(
            self::CONTENT_TYPE_TABLE,
            'id',
            $this->getFilter($query?->getCriterion())
        )));
    }

    public function countTypesInGroup(int $groupId): int
    {
        return $this->storage->count(self::CONTENT_TYPE_TO_GROUP_ASSIGNMENT_TABLE, ['group_id' => $groupId]);
    }

    public function countGroupsForType(
        int $typeId,
        int $status
    ): int {
        return $this->storage->count(
            self::CONTENT_TYPE_TO_GROUP_ASSIGNMENT_TABLE,
            ['content_type_id' => $typeId, 'content_type_status' => $status]
        );
    }

    public function deleteGroup(int $groupId): void
    {
        $this->storage->delete(self::CONTENT_TYPE_GROUP_TABLE, ['id' => $groupId]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadGroupData(array $groupIds): array
    {
        return $this->loadGroups(['id' => ['in' => $groupIds]]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadGroupDataByIdentifier(string $identifier): array
    {
        return $this->loadGroups(['name' => $identifier]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadAllGroupsData(): array
    {
        return $this->loadGroups(['is_system' => 0]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadTypesDataForGroup(
        int $groupId,
        int $status
    ): array {
        $typeIds = $this->storage->findColumn(
            self::CONTENT_TYPE_TO_GROUP_ASSIGNMENT_TABLE,
            'content_type_id',
            ['group_id' => $groupId, 'content_type_status' => $status]
        );

        // Only the group that was asked for, as the condition on the joined table does in SQL
        $rows = array_values(array_filter(
            $this->loadTypes(['id' => ['in' => $typeIds], 'status' => $status]),
            static fn (array $row): bool => $row['content_type_group_assignment_group_id'] === $groupId
        ));
        usort($rows, static fn (array $a, array $b): int => [
            $a['content_type_field_definition_placement'] ?? PHP_INT_MIN,
            $a['content_type_identifier'],
        ] <=> [
            $b['content_type_field_definition_placement'] ?? PHP_INT_MIN,
            $b['content_type_identifier'],
        ]);

        return $rows;
    }

    public function insertType(
        Type $type,
        ?int $typeId = null
    ): int {
        $typeId = (int)$this->storage->insert(
            self::CONTENT_TYPE_TABLE,
            [
                'id' => $typeId ?: null,
                'status' => $type->status,
                'created' => $type->created,
                'creator_id' => $type->creatorId,
            ] + $this->getTypeValues($type)
        );
        $this->insertTypeNames($typeId, $type->status, $this->getStoredTexts($type, $type->name) ?? []);

        return $typeId;
    }

    public function insertGroupAssignment(
        int $groupId,
        int $typeId,
        int $status
    ): void {
        $group = $this->loadGroupData([$groupId])[0] ?? null;
        if ($group === null) {
            throw new NotFoundException('Content type group', $groupId);
        }

        $this->storage->insert(self::CONTENT_TYPE_TO_GROUP_ASSIGNMENT_TABLE, [
            'content_type_id' => $typeId,
            'content_type_status' => $status,
            'group_id' => $groupId,
            'group_name' => $group['name'],
        ]);
    }

    public function deleteGroupAssignment(
        int $groupId,
        int $typeId,
        int $status
    ): void {
        $this->storage->delete(
            self::CONTENT_TYPE_TO_GROUP_ASSIGNMENT_TABLE,
            ['content_type_id' => $typeId, 'content_type_status' => $status, 'group_id' => $groupId]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadFieldDefinition(
        int $id,
        int $status
    ): array {
        $field = $this->storage->findOne(self::FIELD_DEFINITION_TABLE, ['id' => $id, 'status' => $status]);
        if ($field === null) {
            return [];
        }
        $type = $this->storage->findOne(
            self::CONTENT_TYPE_TABLE,
            ['id' => $field['content_type_id'], 'status' => $status]
        );

        $common = $this->prefix('content_type_field_definition_', $field, [...self::FIELD_COLUMNS, 'content_type_id'])
            + ['content_type_initial_language_id' => $type['initial_language_id'] ?? null];
        $rows = [];
        foreach ($this->loadTranslations([$id], [$status])[$id][$status] ?? [null] as $translation) {
            $rows[] = $common + $this->prefixTranslation($translation);
        }

        return $rows;
    }

    public function insertFieldDefinition(
        int $typeId,
        int $status,
        FieldDefinition $fieldDefinition,
        StorageFieldDefinition $storageFieldDef
    ): int {
        $id = (int)$this->storage->insert(
            self::FIELD_DEFINITION_TABLE,
            ['id' => $fieldDefinition->id, 'content_type_id' => $typeId, 'status' => $status]
                + $this->getFieldValues($fieldDefinition, $storageFieldDef)
        );
        foreach ($storageFieldDef->multilingualData as $translation) {
            if ($translation->languageId === 0) {
                // A language without a bit: its name and description are in the lists of the field definition
                continue;
            }

            $this->storeTranslation($id, $status, $translation, false);
        }

        return $id;
    }

    public function deleteFieldDefinition(
        int $typeId,
        int $status,
        int $fieldDefinitionId
    ): void {
        $this->storage->delete(
            self::MULTILINGUAL_FIELD_DEFINITION_TABLE,
            ['content_type_field_definition_id' => $fieldDefinitionId, 'status' => $status]
        );
        $this->storage->delete(self::FIELD_DEFINITION_TABLE, ['id' => $fieldDefinitionId, 'status' => $status]);
    }

    public function updateFieldDefinition(
        int $typeId,
        int $status,
        FieldDefinition $fieldDefinition,
        StorageFieldDefinition $storageFieldDef
    ): void {
        $this->storage->update(
            self::FIELD_DEFINITION_TABLE,
            ['id' => $fieldDefinition->id, 'status' => $status],
            $this->getFieldValues($fieldDefinition, $storageFieldDef)
        );
        foreach ($storageFieldDef->multilingualData as $translation) {
            if ($translation->languageId === 0) {
                // A language without a bit: its name and description are in the lists of the field definition
                continue;
            }

            $this->storeTranslation($fieldDefinition->id, $status, $translation, true);
        }
    }

    public function updateType(
        int $typeId,
        int $status,
        Type $type
    ): void {
        $this->storage->update(
            self::CONTENT_TYPE_TABLE,
            ['id' => $typeId, 'status' => $status],
            $this->getTypeValues($type)
        );
        $this->deleteTypeNames($typeId, $status);
        $this->insertTypeNames($typeId, $status, $this->getStoredTexts($type, $type->name) ?? []);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadTypesListData(array $typeIds): array
    {
        return $this->loadTypes(['id' => ['in' => $typeIds], 'status' => Type::STATUS_DEFINED]);
    }

    public function loadTypesDataByFieldDefinitionIdentifier(string $identifier): array
    {
        $typeIds = $this->storage->findColumn(
            self::FIELD_DEFINITION_TABLE,
            'content_type_id',
            ['data_type_string' => $identifier]
        );

        // Only the fields of this type, as the condition on the joined table does in SQL
        $stored = $this->storage->toStoredValue(self::FIELD_DEFINITION_TABLE, 'data_type_string', $identifier);

        return array_values(array_filter(
            $this->loadTypes(['id' => ['in' => array_values(array_unique($typeIds))]]),
            static fn (array $row): bool => $row['content_type_field_definition_data_type_string'] === $stored
        ));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadTypeData(
        int $typeId,
        int $status
    ): array {
        return $this->loadTypes(['id' => $typeId, 'status' => $status]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadTypeDataByIdentifier(
        string $identifier,
        int $status
    ): array {
        return $this->loadTypes(['identifier' => $identifier, 'status' => $status]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadTypeDataByRemoteId(
        string $remoteId,
        int $status
    ): array {
        return $this->loadTypes(['remote_id' => $remoteId, 'status' => $status]);
    }

    public function countInstancesOfType(int $typeId): int
    {
        return $this->storage->count(ContentGateway::CONTENT_ITEM_TABLE, ['content_type_id' => $typeId]);
    }

    public function delete(
        int $typeId,
        int $status
    ): void {
        $this->deleteGroupAssignmentsForType($typeId, $status);
        $this->deleteFieldDefinitionsForType($typeId, $status);
        $this->deleteTypeNames($typeId, $status);
        $this->deleteType($typeId, $status);
    }

    public function deleteFieldDefinitionsForType(
        int $typeId,
        int $status
    ): void {
        $this->storage->delete(
            self::MULTILINGUAL_FIELD_DEFINITION_TABLE,
            ['content_type_field_definition_id' => ['in' => $this->getFieldIds($typeId)], 'status' => $status]
        );
        $this->storage->delete(self::FIELD_DEFINITION_TABLE, ['content_type_id' => $typeId, 'status' => $status]);
    }

    public function deleteType(
        int $typeId,
        int $status
    ): void {
        $this->storage->delete(self::CONTENT_TYPE_TABLE, ['id' => $typeId, 'status' => $status]);
    }

    public function deleteGroupAssignmentsForType(
        int $typeId,
        int $status
    ): void {
        $this->storage->delete(
            self::CONTENT_TYPE_TO_GROUP_ASSIGNMENT_TABLE,
            ['content_type_id' => $typeId, 'content_type_status' => $status]
        );
    }

    public function publishTypeAndFields(
        int $typeId,
        int $sourceStatus,
        int $targetStatus
    ): void {
        $fieldIds = $this->getFieldIds($typeId);
        foreach ([
            [self::CONTENT_TYPE_TABLE, 'id', 'status'],
            [self::CONTENT_TYPE_TO_GROUP_ASSIGNMENT_TABLE, 'content_type_id', 'content_type_status'],
            [self::FIELD_DEFINITION_TABLE, 'content_type_id', 'status'],
            [self::CONTENT_TYPE_NAME_TABLE, 'content_type_id', 'content_type_status'],
        ] as [$table, $idColumn, $statusColumn]) {
            $this->storage->update(
                $table,
                [$idColumn => $typeId, $statusColumn => $sourceStatus],
                [$statusColumn => $targetStatus]
            );
        }
        $this->storage->update(
            self::MULTILINGUAL_FIELD_DEFINITION_TABLE,
            ['content_type_field_definition_id' => ['in' => $fieldIds], 'status' => $sourceStatus],
            ['status' => $targetStatus]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getSearchableFieldMapData(): array
    {
        $identifiers = [];
        foreach ($this->storage->find(self::CONTENT_TYPE_TABLE) as $type) {
            $identifiers[$type['id']][] = $type['identifier'];
        }

        $rows = [];
        foreach ($this->storage->find(self::FIELD_DEFINITION_TABLE, ['is_searchable' => 1]) as $field) {
            foreach ($identifiers[$field['content_type_id']] ?? [] as $identifier) {
                $rows[] = [
                    'field_definition_identifier' => $field['identifier'],
                    'content_type_identifier' => $identifier,
                    'field_definition_id' => $field['id'],
                    'field_type_identifier' => $field['data_type_string'],
                ];
            }
        }

        return $rows;
    }

    public function removeFieldDefinitionTranslation(
        int $fieldDefinitionId,
        string $languageCode,
        int $status
    ): void {
        $this->storage->delete(self::MULTILINGUAL_FIELD_DEFINITION_TABLE, [
            'content_type_field_definition_id' => $fieldDefinitionId,
            'status' => $status,
            'language_id' => $this->languageMaskGenerator->generateLanguageMaskFromLanguageCodes([$languageCode]),
        ]);
    }

    public function removeByUserAndStatus(
        int $userId,
        int $status
    ): void {
        $typeIds = $this->storage->findColumn(
            self::CONTENT_TYPE_TABLE,
            'id',
            ['or' => [['creator_id' => $userId], ['modifier_id' => $userId]], 'status' => $status]
        );

        $connection = $this->storage->getConnection();
        $connection->beginTransaction();
        try {
            foreach ($typeIds as $typeId) {
                $this->delete($typeId, $status);
            }
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();

            throw $e;
        }
    }

    public function findContentTypes(
        ?ContentTypeQuery $query = null,
        array $prioritizedLanguages = []
    ): array {
        $query ??= new ContentTypeQuery();
        $types = $this->storage->find(self::CONTENT_TYPE_TABLE, $this->getFilter($query->getCriterion()), ['id' => 1]);
        if ($types === []) {
            return ['count' => 0, 'items' => []];
        }

        $names = $this->loadTypeNames(array_column($types, 'id'));
        $language = $prioritizedLanguages === [] ? null : reset($prioritizedLanguages);
        $candidates = [];
        foreach ($types as $type) {
            $typeNames = $names[$type['id']][$type['status']] ?? [];
            if ($language !== null) {
                $typeNames = isset($typeNames[$language]) ? [$typeNames[$language]] : [];
            }
            foreach ($typeNames === [] ? [null] : $typeNames as $name) {
                $candidate = ['c.id' => $type['id'], 'c.identifier' => $type['identifier'], 'n.name' => $name];
                $candidates[serialize($candidate)] = $candidate;
            }
        }
        $sortClauses = $query->getSortClauses();
        $candidates = $this->sort(array_values($candidates), $sortClauses);
        $page = array_slice($candidates, $query->getOffset(), $query->getLimit());

        // Every status and name of the types on this page
        $typeIds = array_values(array_unique(array_column($page, 'c.id')));
        $sortable = [];
        foreach ($this->loadTypes(['id' => ['in' => $typeIds]]) as $row) {
            $typeNames = $names[$row['content_type_id']][$row['content_type_status']] ?? [];
            foreach ($typeNames === [] ? [null] : $typeNames as $name) {
                $sortable[] = [
                    'c.id' => $row['content_type_id'],
                    'c.identifier' => $row['content_type_identifier'],
                    'n.name' => $name,
                    'row' => $row,
                ];
            }
        }

        return [
            'count' => count(array_unique(array_column($types, 'id'))),
            'items' => array_column($this->sort($sortable, $sortClauses), 'row'),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param SortClause[] $sortClauses
     *
     * @return array<int, array<string, mixed>>
     */
    private function sort(
        array $rows,
        array $sortClauses
    ): array {
        usort($rows, static function (
            array $a,
            array $b
        ) use ($sortClauses): int {
            foreach ($sortClauses as $sortClause) {
                $result = $a[$sortClause->target] <=> $b[$sortClause->target];
                if ($result !== 0) {
                    return $sortClause->direction === SortClause::SORT_DESC ? -$result : $result;
                }
            }

            return 0;
        });

        return $rows;
    }

    /**
     * @return array<string, mixed> a filter for the table of content types
     */
    private function getFilter(?CriterionInterface $criterion): array
    {
        if ($criterion === null) {
            return [];
        }
        if ($criterion instanceof Criterion\LogicalAnd || $criterion instanceof Criterion\LogicalOr) {
            return [
                $criterion instanceof Criterion\LogicalAnd ? 'and' : 'or' => array_map(
                    fn (CriterionInterface $part): array => $this->getFilter($part),
                    $criterion->getCriteria()
                ),
            ];
        }
        if ($criterion instanceof Criterion\LogicalNot) {
            $criteria = $criterion->getCriteria();

            return $criteria === [] ? [] : ['nor' => [$this->getFilter($criteria[0])]];
        }

        return match (true) {
            $criterion instanceof Criterion\ContentTypeId => ['id' => ['in' => (array)$criterion->getValue()]],
            $criterion instanceof Criterion\ContentTypeIdentifier => [
                'identifier' => ['in' => (array)$criterion->getValue()],
            ],
            $criterion instanceof Criterion\ContentTypeGroupId => $this->getFilterByGroups(
                (array)$criterion->getValue()
            ),
            $criterion instanceof Criterion\ContentTypeGroupName => $this->getFilterByGroupNames(
                (array)$criterion->getValue()
            ),
            $criterion instanceof Criterion\IsSystem => $this->getFilterByGroups($this->storage->findColumn(
                self::CONTENT_TYPE_GROUP_TABLE,
                'id',
                ['is_system' => (int)$criterion->getValue()]
            )),
            $criterion instanceof Criterion\ContainsFieldDefinitionId => ['id' => ['in' => $this->storage->findColumn(
                self::FIELD_DEFINITION_TABLE,
                'content_type_id',
                ['id' => ['in' => (array)$criterion->getValue()]]
            )]],
            default => throw new NotImplementedException(sprintf('%s on MongoDB', $criterion::class)),
        };
    }

    /**
     * @param int[] $groupIds
     *
     * @return array<string, mixed>
     */
    private function getFilterByGroups(array $groupIds): array
    {
        return ['id' => ['in' => $this->storage->findColumn(
            self::CONTENT_TYPE_TO_GROUP_ASSIGNMENT_TABLE,
            'content_type_id',
            ['group_id' => ['in' => $groupIds]]
        )]];
    }

    /**
     * @param string[] $names
     *
     * @return array<string, mixed>
     */
    private function getFilterByGroupNames(array $names): array
    {
        $names = array_map('strtolower', $names);
        $groupIds = [];
        foreach ($this->storage->find(self::CONTENT_TYPE_GROUP_TABLE) as $group) {
            if (in_array(strtolower($group['name']), $names, true)) {
                $groupIds[] = $group['id'];
            }
        }

        return $this->getFilterByGroups($groupIds);
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadGroups(array $filter): array
    {
        return $this->storage->find(self::CONTENT_TYPE_GROUP_TABLE, $filter, ['id' => 1]);
    }

    /**
     * One row per type, field, group and translation, in the order of the fields.
     *
     * @param array<string, mixed> $filter
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadTypes(array $filter): array
    {
        $types = $this->storage->find(self::CONTENT_TYPE_TABLE, $filter, ['id' => 1, 'status' => 1]);
        if ($types === []) {
            return [];
        }
        $typeIds = array_values(array_unique(array_column($types, 'id')));
        $statuses = array_values(array_unique(array_column($types, 'status')));

        $fields = [];
        $fieldIds = [];
        foreach ($this->storage->find(
            self::FIELD_DEFINITION_TABLE,
            ['content_type_id' => ['in' => $typeIds], 'status' => ['in' => $statuses]],
            ['placement' => 1, 'id' => 1]
        ) as $field) {
            $fields[$field['content_type_id']][$field['status']][] = $field;
            $fieldIds[] = $field['id'];
        }
        $groups = [];
        foreach ($this->storage->find(
            self::CONTENT_TYPE_TO_GROUP_ASSIGNMENT_TABLE,
            ['content_type_id' => ['in' => $typeIds], 'content_type_status' => ['in' => $statuses]],
            ['group_id' => 1]
        ) as $assignment) {
            $groups[$assignment['content_type_id']][$assignment['content_type_status']][] = $assignment['group_id'];
        }
        $translations = $this->loadTranslations(array_values(array_unique($fieldIds)), $statuses);

        $rows = [];
        foreach ($types as $type) {
            [$id, $status] = [$type['id'], $type['status']];
            $typeValues = $this->prefix('content_type_', $type, self::TYPE_COLUMNS);
            foreach ($fields[$id][$status] ?? [null] as $field) {
                $fieldValues = $this->prefix('content_type_field_definition_', $field, self::FIELD_COLUMNS);
                foreach ($groups[$id][$status] ?? [null] as $groupId) {
                    foreach ($translations[$field['id'] ?? 0][$status] ?? [null] as $translation) {
                        $rows[] = $typeValues
                            + $fieldValues
                            + ['content_type_group_assignment_group_id' => $groupId]
                            + $this->prefixTranslation($translation);
                    }
                }
            }
        }
        usort($rows, static fn (array $a, array $b): int => ($a['content_type_field_definition_placement'] ?? PHP_INT_MIN)
            <=> ($b['content_type_field_definition_placement'] ?? PHP_INT_MIN));

        return $rows;
    }

    /**
     * @param int[] $fieldIds
     * @param int[] $statuses
     *
     * @return array<int, array<int, array<int, array<string, mixed>>>> by the id of the field and the status
     */
    private function loadTranslations(
        array $fieldIds,
        array $statuses
    ): array {
        $translations = [];
        foreach ($this->storage->find(
            self::MULTILINGUAL_FIELD_DEFINITION_TABLE,
            ['content_type_field_definition_id' => ['in' => $fieldIds], 'status' => ['in' => $statuses]],
            ['language_id' => 1]
        ) as $row) {
            $translations[$row['content_type_field_definition_id']][$row['status']][] = $row;
        }

        return $translations;
    }

    /**
     * @param int[] $typeIds
     *
     * @return array<int, array<int, array<string, string>>> names by id, status and language
     */
    private function loadTypeNames(array $typeIds): array
    {
        $names = [];
        foreach ($this->storage->find(
            self::CONTENT_TYPE_NAME_TABLE,
            ['content_type_id' => ['in' => array_values(array_unique($typeIds))]],
            ['language_id' => 1]
        ) as $row) {
            $names[$row['content_type_id']][$row['content_type_status']][$row['language_locale']] = $row['name'];
        }

        return $names;
    }

    /**
     * @param array<string, mixed>|null $row null gives every column the value null
     * @param string[] $columns
     *
     * @return array<string, mixed>
     */
    private function prefix(
        string $prefix,
        ?array $row,
        array $columns
    ): array {
        $values = [];
        foreach ($columns as $column) {
            $values[$prefix . $column] = $row[$column] ?? null;
        }

        return $values;
    }

    /**
     * @param array<string, mixed>|null $translation
     *
     * @return array<string, mixed>
     */
    private function prefixTranslation(?array $translation): array
    {
        return $this->prefix(
            'content_type_field_definition_multilingual_',
            $translation,
            self::TRANSLATION_COLUMNS
        );
    }

    /**
     * @return int[] the ids of the fields in every status
     */
    private function getFieldIds(int $typeId): array
    {
        return $this->storage->findColumn(self::FIELD_DEFINITION_TABLE, 'id', ['content_type_id' => $typeId]);
    }

    private function storeTranslation(
        int $fieldId,
        int $status,
        MultilingualStorageFieldDefinition $translation,
        bool $mayExist
    ): void {
        $key = [
            'content_type_field_definition_id' => $fieldId,
            'status' => $status,
            'language_id' => $translation->languageId,
        ];
        $values = [
            'data_text' => $translation->dataText,
            'data_json' => $translation->dataJson,
            'name' => $translation->name,
            'description' => $translation->description,
        ];
        if ($mayExist && $this->storage->count(self::MULTILINGUAL_FIELD_DEFINITION_TABLE, $key) > 0) {
            $this->storage->update(self::MULTILINGUAL_FIELD_DEFINITION_TABLE, $key, $values);
        } else {
            $this->storage->insert(self::MULTILINGUAL_FIELD_DEFINITION_TABLE, $key + $values);
        }
    }

    private function deleteTypeNames(
        int $typeId,
        int $status
    ): void {
        $this->storage->delete(
            self::CONTENT_TYPE_NAME_TABLE,
            ['content_type_id' => $typeId, 'content_type_status' => $status]
        );
    }

    /**
     * Returns the names or descriptions of a type as they are stored, with the always available language.
     *
     * @param array<string, string>|null $texts
     *
     * @return array<string, string>|null
     */
    private function getStoredTexts(
        Type $type,
        ?array $texts
    ): ?array {
        return $this->languageMaskGenerator->addAlwaysAvailableLanguage(
            $texts,
            $this->languageMaskGenerator->getLanguageCode((int)$type->initialLanguageId)
        );
    }

    /**
     * @param array<string, string> $names by language code, and the main language as "always-available"
     */
    private function insertTypeNames(
        int $typeId,
        int $status,
        array $names
    ): void {
        $rows = [];
        foreach ($names as $languageCode => $name) {
            if ($languageCode === 'always-available') {
                continue;
            }
            $languageId = $this->languageMaskGenerator->generateLanguageIndicator(
                $languageCode,
                $this->languageMaskGenerator->isLanguageAlwaysAvailable($languageCode, $names)
            );
            if ($languageId === 0) {
                // A language without a bit, saved by the handler
                continue;
            }

            $rows[] = [
                'content_type_id' => $typeId,
                'content_type_status' => $status,
                'language_id' => $languageId,
                'language_locale' => $languageCode,
                'name' => $name,
            ];
        }
        $this->storage->insertAll(self::CONTENT_TYPE_NAME_TABLE, $rows);
    }

    /**
     * @return array<string, mixed>
     */
    private function getTypeValues(Type $type): array
    {
        $names = $this->getStoredTexts($type, $type->name);

        return [
            'serialized_name_list' => serialize($names),
            'serialized_description_list' => serialize($this->getStoredTexts($type, $type->description)),
            'identifier' => $type->identifier,
            'modified' => $type->modified,
            'modifier_id' => $type->modifierId,
            'remote_id' => $type->remoteId,
            'url_alias_name' => $type->urlAliasSchema,
            'contentobject_name' => $type->nameSchema,
            'is_container' => (int)$type->isContainer,
            'language_mask' => $this->languageMaskGenerator->generateLanguageMaskFromLanguageCodes(
                $type->languageCodes,
                isset($names['always-available'])
            ),
            'initial_language_id' => $type->initialLanguageId,
            'sort_field' => $type->sortField,
            'sort_order' => $type->sortOrder,
            'always_available' => (int)$type->defaultAlwaysAvailable,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getFieldValues(
        FieldDefinition $fieldDefinition,
        StorageFieldDefinition $storageFieldDef
    ): array {
        $mainLanguageCode = $fieldDefinition->mainLanguageCode;
        $names = $this->languageMaskGenerator->addAlwaysAvailableLanguage($fieldDefinition->name, $mainLanguageCode);
        $descriptions = $this->languageMaskGenerator->addAlwaysAvailableLanguage(
            $fieldDefinition->description,
            $mainLanguageCode
        );

        return [
            'serialized_name_list' => serialize($names),
            'serialized_description_list' => serialize($descriptions),
            'serialized_data_text' => serialize($storageFieldDef->serializedDataText),
            'identifier' => $fieldDefinition->identifier,
            'category' => $fieldDefinition->fieldGroup,
            'placement' => $fieldDefinition->position,
            'data_type_string' => $fieldDefinition->fieldType,
            'can_translate' => (int)$fieldDefinition->isTranslatable,
            'is_thumbnail' => (int)$fieldDefinition->isThumbnail,
            'is_required' => (int)$fieldDefinition->isRequired,
            'is_information_collector' => (int)$fieldDefinition->isInfoCollector,
            'is_searchable' => (int)$fieldDefinition->isSearchable,
            'data_float1' => $storageFieldDef->dataFloat1,
            'data_float2' => $storageFieldDef->dataFloat2,
            'data_float3' => $storageFieldDef->dataFloat3,
            'data_float4' => $storageFieldDef->dataFloat4,
            'data_int1' => $storageFieldDef->dataInt1,
            'data_int2' => $storageFieldDef->dataInt2,
            'data_int3' => $storageFieldDef->dataInt3,
            'data_int4' => $storageFieldDef->dataInt4,
            'data_text1' => $storageFieldDef->dataText1,
            'data_text2' => $storageFieldDef->dataText2,
            'data_text3' => $storageFieldDef->dataText3,
            'data_text4' => $storageFieldDef->dataText4,
            'data_text5' => $storageFieldDef->dataText5,
        ];
    }
}
