<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\ObjectState\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\ObjectState;
use Ibexa\Contracts\Core\Persistence\Content\ObjectState\Group;
use Ibexa\Contracts\Core\Persistence\Content\ObjectState\Handler;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\Legacy\Content\ObjectState\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * @internal Gateway implementation is considered internal. Use Persistence Object State Handler instead.
 *
 * @see Handler
 */
final class MongoDb extends Gateway
{
    public function __construct(
        private readonly Storage $storage,
        private readonly MaskGenerator $maskGenerator
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadObjectStateData(int $stateId): array
    {
        return $this->loadStates(['id' => $stateId]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadObjectStateDataByIdentifier(
        string $identifier,
        int $groupId
    ): array {
        return $this->loadStates(['identifier' => $identifier, 'group_id' => $groupId]);
    }

    /**
     * @return array<int, array<int, array<string, mixed>>> the translations of each
     */
    public function loadObjectStateListData(int $groupId): array
    {
        $rows = [];
        foreach ($this->loadStates(['group_id' => $groupId]) as $row) {
            $rows[$row['ibexa_object_state_id']][] = $row;
        }

        return array_values($rows);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadObjectStateGroupData(int $groupId): array
    {
        return $this->loadGroups(['id' => $groupId]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadObjectStateGroupDataByIdentifier(string $identifier): array
    {
        return $this->loadGroups(['identifier' => $identifier]);
    }

    /**
     * @return array<int, array<int, array<string, mixed>>> the translations of each
     */
    public function loadObjectStateGroupListData(
        int $offset,
        int $limit
    ): array {
        $groups = [];
        foreach ($this->loadGroups([]) as $row) {
            $groups[$row['ibexa_object_state_group_id']][] = $row;
        }

        return $limit > 0 ? array_slice($groups, $offset, $limit) : array_values($groups);
    }

    public function insertObjectState(
        ObjectState $objectState,
        int $groupId
    ): void {
        $last = $this->storage->findOne(self::OBJECT_STATE_TABLE, ['group_id' => $groupId], ['priority' => -1]);

        $objectState->priority = $last === null ? 0 : $last['priority'] + 1;
        $objectState->groupId = $groupId;
        $objectState->id = (int)$this->storage->insert(
            self::OBJECT_STATE_TABLE,
            ['group_id' => $groupId, 'priority' => $objectState->priority] + $this->getCommonValues($objectState)
        );
        $this->insertStateTranslations($objectState);

        // The first state of a group is the state of all content
        if ($last === null) {
            $links = [];
            foreach ($this->storage->findColumn(ContentGateway::CONTENT_ITEM_TABLE, 'id') as $contentId) {
                $links[] = ['contentobject_id' => $contentId, 'contentobject_state_id' => $objectState->id];
            }
            $this->storage->insertAll(self::OBJECT_STATE_LINK_TABLE, $links);
        }
    }

    public function updateObjectState(ObjectState $objectState): void
    {
        $this->storage->update(
            self::OBJECT_STATE_TABLE,
            ['id' => $objectState->id],
            $this->getCommonValues($objectState)
        );
        $this->deleteStateTranslations($objectState->id);
        $this->insertStateTranslations($objectState);
    }

    public function deleteObjectState(int $stateId): void
    {
        $this->deleteStateTranslations($stateId);
        $this->storage->delete(self::OBJECT_STATE_TABLE, ['id' => $stateId]);
    }

    public function updateObjectStateLinks(
        int $oldStateId,
        int $newStateId
    ): void {
        $this->storage->update(
            self::OBJECT_STATE_LINK_TABLE,
            ['contentobject_state_id' => $oldStateId],
            ['contentobject_state_id' => $newStateId]
        );
    }

    public function deleteObjectStateLinks(int $stateId): void
    {
        $this->storage->delete(self::OBJECT_STATE_LINK_TABLE, ['contentobject_state_id' => $stateId]);
    }

    public function insertObjectStateGroup(Group $objectStateGroup): void
    {
        $objectStateGroup->id = (int)$this->storage->insert(
            self::OBJECT_STATE_GROUP_TABLE,
            $this->getCommonValues($objectStateGroup)
        );
        $this->insertGroupTranslations($objectStateGroup);
    }

    public function updateObjectStateGroup(Group $objectStateGroup): void
    {
        $this->storage->update(
            self::OBJECT_STATE_GROUP_TABLE,
            ['id' => $objectStateGroup->id],
            $this->getCommonValues($objectStateGroup)
        );
        $this->deleteGroupTranslations($objectStateGroup->id);
        $this->insertGroupTranslations($objectStateGroup);
    }

    public function deleteObjectStateGroup(int $groupId): void
    {
        $this->deleteGroupTranslations($groupId);
        $this->storage->delete(self::OBJECT_STATE_GROUP_TABLE, ['id' => $groupId]);
    }

    public function setContentState(
        int $contentId,
        int $groupId,
        int $stateId
    ): void {
        $assigned = $this->loadLinks($contentId, $groupId)[0]['contentobject_state_id'] ?? null;
        if ($assigned === null) {
            $this->storage->insert(
                self::OBJECT_STATE_LINK_TABLE,
                ['contentobject_id' => $contentId, 'contentobject_state_id' => $stateId]
            );
        } elseif ($assigned !== $stateId) {
            $this->storage->update(
                self::OBJECT_STATE_LINK_TABLE,
                ['contentobject_id' => $contentId, 'contentobject_state_id' => $assigned],
                ['contentobject_state_id' => $stateId]
            );
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadObjectStateDataForContent(
        int $contentId,
        int $stateGroupId
    ): array {
        return $this->storage->readAtOnce(function () use ($contentId, $stateGroupId): array {
            $stateIds = array_column($this->loadLinks($contentId, $stateGroupId), 'contentobject_state_id');

            return $stateIds === [] ? [] : $this->loadStates(['id' => ['in' => $stateIds]]);
        });
    }

    public function getContentCount(int $stateId): int
    {
        return $this->storage->count(self::OBJECT_STATE_LINK_TABLE, ['contentobject_state_id' => $stateId]);
    }

    public function updateObjectStatePriority(
        int $stateId,
        int $priority
    ): void {
        $this->storage->update(self::OBJECT_STATE_TABLE, ['id' => $stateId], ['priority' => $priority]);
    }

    /**
     * @return array<int, array<string, mixed>> the links of the content item to the states of the group
     */
    private function loadLinks(
        int $contentId,
        int $groupId
    ): array {
        $stateIds = $this->storage->findColumn(self::OBJECT_STATE_TABLE, 'id', ['group_id' => $groupId]);

        return $this->storage->find(
            self::OBJECT_STATE_LINK_TABLE,
            ['contentobject_id' => $contentId, 'contentobject_state_id' => ['in' => $stateIds]]
        );
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array<int, array<string, mixed>> one row per translation
     */
    private function loadStates(array $filter): array
    {
        // A state left out here would not limit anything any more
        [$states, $translations] = $this->storage->readAtOnce(function () use ($filter): array {
            $states = $this->storage->find(self::OBJECT_STATE_TABLE, $filter, ['priority' => 1, 'id' => 1]);

            return [$states, $this->loadTranslations(
                self::OBJECT_STATE_LANGUAGE_TABLE,
                'contentobject_state_id',
                array_column($states, 'id')
            )];
        });

        $rows = [];
        foreach ($states as $state) {
            foreach ($translations[$state['id']] ?? [] as $translation) {
                $rows[] = [
                    'ibexa_object_state_default_language_id' => $state['default_language_id'],
                    'ibexa_object_state_group_id' => $state['group_id'],
                    'ibexa_object_state_id' => $state['id'],
                    'ibexa_object_state_identifier' => $state['identifier'],
                    'ibexa_object_state_language_mask' => $state['language_mask'],
                    'ibexa_object_state_priority' => $state['priority'],
                    'ibexa_object_state_language_description' => $translation['description'],
                    'ibexa_object_state_language_language_id' => $translation['language_id'],
                    'ibexa_object_state_language_name' => $translation['name'],
                ];
            }
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array<int, array<string, mixed>> one row per translation
     */
    private function loadGroups(array $filter): array
    {
        [$groups, $translations] = $this->storage->readAtOnce(function () use ($filter): array {
            $groups = $this->storage->find(self::OBJECT_STATE_GROUP_TABLE, $filter, ['id' => 1]);

            return [$groups, $this->loadTranslations(
                self::OBJECT_STATE_GROUP_LANGUAGE_TABLE,
                'contentobject_state_group_id',
                array_column($groups, 'id')
            )];
        });

        $rows = [];
        foreach ($groups as $group) {
            foreach ($translations[$group['id']] ?? [] as $translation) {
                $rows[] = [
                    'ibexa_object_state_group_default_language_id' => $group['default_language_id'],
                    'ibexa_object_state_group_id' => $group['id'],
                    'ibexa_object_state_group_identifier' => $group['identifier'],
                    'ibexa_object_state_group_language_mask' => $group['language_mask'],
                    'ibexa_object_state_group_language_description' => $translation['description'],
                    'ibexa_object_state_group_language_language_id' => $translation['language_id'],
                    'ibexa_object_state_group_language_real_language_id' => $translation['real_language_id'],
                    'ibexa_object_state_group_language_name' => $translation['name'],
                ];
            }
        }

        return $rows;
    }

    /**
     * @param int[] $ids
     *
     * @return array<int, array<int, array<string, mixed>>> by the id of the state or group
     */
    private function loadTranslations(
        string $table,
        string $idColumn,
        array $ids
    ): array {
        // only the translations of groups have a language without the flag for "always available"
        $languageColumn = $table === self::OBJECT_STATE_GROUP_LANGUAGE_TABLE ? 'real_language_id' : 'language_id';

        $translations = [];
        foreach ($this->storage->find($table, [$idColumn => ['in' => $ids]], [$languageColumn => 1]) as $row) {
            $translations[$row[$idColumn]][] = $row;
        }

        return $translations;
    }

    /**
     * @return array<string, mixed>
     */
    private function getCommonValues(ObjectState | Group $item): array
    {
        return [
            'default_language_id' => $this->maskGenerator->generateLanguageIndicator($item->defaultLanguage, false),
            'identifier' => $item->identifier,
            'language_mask' => $this->maskGenerator->generateLanguageMaskFromLanguageCodes($item->languageCodes, true),
        ];
    }

    private function insertStateTranslations(ObjectState $objectState): void
    {
        $rows = [];
        foreach ($objectState->languageCodes as $languageCode) {
            $languageId = $this->maskGenerator->generateLanguageIndicator(
                $languageCode,
                $languageCode === $objectState->defaultLanguage
            );
            if ($languageId === 0) {
                // A language without a bit, saved by the handler
                continue;
            }

            $rows[] = [
                'contentobject_state_id' => $objectState->id,
                'description' => $objectState->description[$languageCode],
                'name' => $objectState->name[$languageCode],
                'language_id' => $languageId,
            ];
        }
        $this->storage->insertAll(self::OBJECT_STATE_LANGUAGE_TABLE, $rows);
    }

    private function insertGroupTranslations(Group $group): void
    {
        $rows = [];
        foreach ($group->languageCodes as $languageCode) {
            $languageId = $this->maskGenerator->generateLanguageIndicator(
                $languageCode,
                $languageCode === $group->defaultLanguage
            );
            if ($languageId === 0) {
                // A language without a bit, saved by the handler
                continue;
            }

            $rows[] = [
                'contentobject_state_group_id' => $group->id,
                'description' => $group->description[$languageCode],
                'name' => $group->name[$languageCode],
                'language_id' => $languageId,
                'real_language_id' => $languageId & ~1,
            ];
        }
        $this->storage->insertAll(self::OBJECT_STATE_GROUP_LANGUAGE_TABLE, $rows);
    }

    private function deleteStateTranslations(int $stateId): void
    {
        $this->storage->delete(self::OBJECT_STATE_LANGUAGE_TABLE, ['contentobject_state_id' => $stateId]);
    }

    private function deleteGroupTranslations(int $groupId): void
    {
        $this->storage->delete(
            self::OBJECT_STATE_GROUP_LANGUAGE_TABLE,
            ['contentobject_state_group_id' => $groupId]
        );
    }
}
