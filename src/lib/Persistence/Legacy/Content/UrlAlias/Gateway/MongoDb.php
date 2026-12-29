<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\UrlAlias\Handler;
use Ibexa\Core\Base\Exceptions\BadStateException;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator as LanguageMaskGenerator;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use RuntimeException;

/**
 * @internal Gateway implementation is considered internal. Use Persistence UrlAlias Handler instead.
 *
 * @see Handler
 */
final class MongoDb extends Gateway
{
    private const string LOCATION_ACTION_TYPE = 'eznode';
    private const string LOCATION_ACTION = self::LOCATION_ACTION_TYPE . ':';

    private const array ALIAS_COLUMNS = [
        'id', 'link', 'is_alias', 'alias_redirects', 'is_original', 'action', 'action_type', 'lang_mask', 'text',
        'parent', 'text_md5',
    ];

    private string $table = self::TABLE;

    public function __construct(
        private readonly Storage $storage,
        private readonly LanguageMaskGenerator $languageMaskGenerator
    ) {}

    public function setTable(string $name): void
    {
        $this->table = $name;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadAllLocationEntries(int $locationId): array
    {
        return $this->findEntries(['action' => self::LOCATION_ACTION . $locationId, 'is_original' => 1]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadLocationEntries(
        int $locationId,
        bool $custom = false,
        ?int $languageId = null
    ): array {
        $entries = $this->findEntries([
            'action' => self::LOCATION_ACTION . $locationId,
            'is_original' => 1,
            'is_alias' => $custom ? 1 : 0,
        ] + ($languageId === null ? [] : ['lang_mask' => ['bits' => $languageId]]));

        return $this->withoutColumns($entries, ['action_type']);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listGlobalEntries(
        ?string $languageCode = null,
        int $offset = 0,
        int $limit = -1
    ): array {
        if ($limit === 0) {
            return [];
        }
        $filter = ['action_type' => 'module', 'is_original' => 1, 'is_alias' => 1];
        if ($languageCode !== null) {
            $filter['lang_mask'] = [
                'bits' => $this->languageMaskGenerator->generateLanguageIndicator($languageCode, false),
            ];
        }
        $entries = $this->storage->find(
            $this->table,
            $filter,
            ['parent' => 1, 'text_md5' => 1],
            $offset,
            max($limit, 0)
        );

        return $this->withoutColumns($entries, ['action_type', 'text']);
    }

    public function isRootEntry(int $id): bool
    {
        $entry = $this->storage->findOne($this->table, ['id' => $id]);

        return $entry !== null && $entry['text'] === '' && $entry['parent'] === 0;
    }

    public function cleanupAfterPublish(
        string $action,
        int $languageId,
        int $newId,
        int $parentId,
        string $textMD5
    ): void {
        // The generated entry of this action and language, but not the new one
        $entry = $this->storage->findOne($this->table, [
            'action' => $action,
            'is_original' => 1,
            'is_alias' => 0,
            'lang_mask' => ['bits' => $languageId],
            'nor' => [['parent' => $parentId, 'text_md5' => $textMD5]],
        ]);
        if ($entry !== null) {
            $this->archiveForDeletedTranslation($entry, $languageId, $newId);
        }
    }

    public function historizeBeforeSwap(
        string $action,
        int $languageMask
    ): void {
        $this->storage->update(
            $this->table,
            ['action' => $action, 'is_original' => 1, 'lang_mask' => ['bits' => $languageMask & ~1]],
            ['is_original' => 0, 'id' => $this->getNextId()]
        );
    }

    public function historizeId(
        int $id,
        int $link
    ): void {
        if ($id === $link) {
            return;
        }

        foreach ($this->findEntries([
            'is_alias' => 0,
            'is_original' => 1,
            'action_type' => self::LOCATION_ACTION_TYPE,
            'link' => $id,
        ]) as $entry) {
            $this->historize($entry, $link);
        }
    }

    public function reparent(
        int $oldParentId,
        int $newParentId
    ): void {
        $this->storage->update($this->table, ['parent' => $oldParentId], ['parent' => $newParentId]);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function updateRow(
        int $parentId,
        string $textMD5,
        array $values
    ): void {
        $this->storage->update($this->table, ['parent' => $parentId, 'text_md5' => $textMD5], $values);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insertRow(array $values): int
    {
        $values['id'] ??= $this->getNextId();
        $values['link'] ??= $values['id'];
        $values['is_original'] ??= $values['id'] == $values['link'] ? 1 : 0;
        $values['is_alias'] ??= 0;
        $values['alias_redirects'] ??= 0;
        if (!isset($values['action_type']) && preg_match('#^(.+):.*#', $values['action'], $matches)) {
            $values['action_type'] = $matches[1];
        }
        if ($values['is_alias'] || $values['action'] === self::NOP_ACTION) {
            $values['is_original'] = 1;
        }

        return (int)$this->storage->insert($this->table, $values);
    }

    public function getNextId(): int
    {
        return $this->storage->getNextId(self::TABLE);
    }

    /**
     * @return array<string, mixed>
     */
    public function loadRow(
        int $parentId,
        string $textMD5
    ): array {
        return $this->storage->findOne($this->table, ['parent' => $parentId, 'text_md5' => $textMD5]) ?? [];
    }

    /**
     * @param string[] $urlHashes
     *
     * @return array<string, mixed>
     */
    public function loadUrlAliasData(array $urlHashes): array
    {
        $data = [];
        $parentId = 0;
        $lastLevel = count($urlHashes) - 1;
        foreach (array_values($urlHashes) as $level => $urlPartHash) {
            $entry = $this->loadRow($parentId, $urlPartHash);
            if ($entry === []) {
                return [];
            }
            $prefix = $level === $lastLevel ? '' : $this->table . $level . '_';
            foreach (self::ALIAS_COLUMNS as $column) {
                $data[$prefix . $column] = $entry[$column];
            }
            $parentId = $entry['link'];
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function loadAutogeneratedEntry(
        string $action,
        ?int $parentId = null
    ): array {
        return $this->storage->findOne(
            $this->table,
            ['action' => $action, 'is_original' => 1, 'is_alias' => 0]
                + ($parentId === null ? [] : ['parent' => $parentId])
        ) ?? [];
    }

    /**
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function loadPathData(int $id): array
    {
        $pathData = [];
        while ($id !== 0) {
            $entries = $this->findEntries(['id' => $id]);
            if ($entries === []) {
                $path = implode('/', array_column(array_column($pathData, 0), 'text'));

                throw new BadStateException(
                    'id',
                    "Unable to load path data, path '{$path}' is broken, alias with ID '{$id}' not found. " .
                    'To fix all broken paths run the ezplatform:urls:regenerate-aliases command'
                );
            }
            array_unshift($pathData, $this->onlyColumns($entries, ['parent', 'lang_mask', 'text']));
            $id = $entries[0]['parent'];
        }

        return $pathData;
    }

    /**
     * @param array<int, array<string, mixed>> $hierarchyData
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function loadPathDataByHierarchy(array $hierarchyData): array
    {
        $conditions = array_map(static fn (array $level): array => [
            'parent' => $level['parent'],
            'action' => $level['action'],
            'id' => $level['id'],
        ], array_values($hierarchyData));

        $entriesByAction = [];
        foreach ($this->onlyColumns(
            $this->findEntries(['or' => $conditions]),
            ['action', 'lang_mask', 'text']
        ) as $entry) {
            $entriesByAction[$entry['action']][] = $entry;
        }
        if (count($entriesByAction) !== count($hierarchyData)) {
            throw new RuntimeException('The path is corrupted.');
        }

        return array_map(
            static fn (array $level): array => $entriesByAction[$level['action']],
            array_values($hierarchyData)
        );
    }

    public function removeCustomAlias(
        int $parentId,
        string $textMD5
    ): bool {
        return $this->storage->delete(
            $this->table,
            ['parent' => $parentId, 'text_md5' => $textMD5, 'is_alias' => 1]
        ) === 1;
    }

    public function remove(
        string $action,
        ?int $id = null
    ): void {
        $this->storage->delete(
            $this->table,
            ['action' => $action] + ($id === null ? [] : ['is_alias' => 0, 'id' => $id])
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadAutogeneratedEntries(
        int $parentId,
        bool $includeHistory = false
    ): array {
        return $this->findEntries(
            ['parent' => $parentId, 'action_type' => self::LOCATION_ACTION_TYPE, 'is_alias' => 0]
                + ($includeHistory ? [] : ['is_original' => 1])
        );
    }

    public function getLocationContentMainLanguageId(int $locationId): int
    {
        $location = $this->storage->findOne(LocationGateway::CONTENT_TREE_TABLE, ['node_id' => $locationId]);
        $content = $location === null
            ? null
            : $this->storage->findOne(ContentGateway::CONTENT_ITEM_TABLE, ['id' => $location['contentobject_id']]);

        return $content['initial_language_id']
            ?? throw new RuntimeException("Could not find Content for Location #{$locationId}");
    }

    public function bulkRemoveTranslation(
        int $languageId,
        array $actions
    ): void {
        $filter = ['action' => ['in' => array_values($actions)]];
        $this->storage->updateBits($this->table, $filter, 'lang_mask', 'and', ~$languageId);
        // What is left without a language goes, whether always available or not
        $this->storage->delete($this->table, $filter + ['lang_mask' => ['in' => [0, 1]]]);
    }

    public function archiveUrlAliasesForDeletedTranslations(
        int $locationId,
        int $parentId,
        array $languageIds
    ): void {
        $action = self::LOCATION_ACTION . $locationId;
        // Entries of the past lead to the present one, if there is one
        $present = $this->loadAutogeneratedEntry($action, $parentId);
        $languageMask = $this->languageMaskGenerator->generateLanguageMaskFromLanguageIds($languageIds, false);

        foreach ($this->findEntries(['action' => $action, 'lang_mask' => ['bits' => $languageMask]]) as $entry) {
            foreach ($languageIds as $languageId) {
                if (($languageId & $entry['lang_mask']) !== 0) {
                    $this->archiveForDeletedTranslation($entry, (int)$languageId, $present['id'] ?? $entry['id']);
                }
            }
        }
    }

    public function deleteUrlAliasesWithoutLocation(): int
    {
        $locationIds = [];
        foreach ($this->storage->findColumn(
            $this->table,
            'action',
            ['action_type' => self::LOCATION_ACTION_TYPE]
        ) as $action) {
            $locationIds[$action] = (int)substr($action, strlen(self::LOCATION_ACTION));
        }
        $existing = array_flip($this->storage->findColumn(
            LocationGateway::CONTENT_TREE_TABLE,
            'node_id',
            ['node_id' => ['in' => array_values(array_unique($locationIds))]]
        ));
        $actions = array_keys(array_filter($locationIds, static fn (int $id): bool => !isset($existing[$id])));

        return $this->storage->delete(
            $this->table,
            ['action_type' => self::LOCATION_ACTION_TYPE, 'action' => ['in' => $actions]]
        );
    }

    public function deleteUrlAliasesWithoutParent(): int
    {
        return $this->storage->delete(
            $this->table,
            ['parent' => ['in' => $this->findMissingIds('parent', ['parent' => ['not' => 0]])]]
        );
    }

    public function deleteUrlAliasesWithBrokenLink(): int
    {
        $filter = ['id' => ['differsFrom' => 'link']];

        return $this->storage->delete(
            $this->table,
            $filter + ['link' => ['in' => $this->findMissingIds('link', $filter)]]
        );
    }

    public function repairBrokenUrlAliasesForLocation(int $locationId): void
    {
        $entries = $this->findEntries(['action' => self::LOCATION_ACTION . $locationId]);
        $parentIds = array_column($entries, 'parent');
        $existing = array_flip($this->storage->findColumn(
            $this->table,
            'id',
            ['id' => ['in' => array_values(array_unique($parentIds))]]
        )) + [0 => true];

        $originals = [];
        foreach ($entries as $entry) {
            if ($entry['is_original'] === 1 && isset($existing[$entry['parent']])) {
                $originals[$entry['lang_mask']] = $entry;
            }
        }

        foreach ($entries as $entry) {
            $original = $originals[$entry['lang_mask']] ?? null;
            if ($entry['is_original'] === 1 || $original === null || $entry['link'] === $original['link']) {
                continue;
            }

            $key = ['parent' => $entry['parent'], 'text_md5' => $entry['text_md5']];
            $parentId = isset($existing[$entry['parent']]) ? $entry['parent'] : $original['parent'];
            if (
                $parentId !== $entry['parent']
                && $this->storage->count($this->table, ['parent' => $parentId] + $key) > 0
            ) {
                // The address leads somewhere else by now, so this part of the past cannot come back. Asked before,
                // because an entry that is there twice would end the transaction
                $this->storage->delete($this->table, $key);
                continue;
            }
            $this->storage->update($this->table, $key, ['link' => $original['link'], 'parent' => $parentId]);
        }
    }

    public function deleteUrlNopAliasesWithoutChildren(): int
    {
        $ids = array_unique($this->storage->findColumn($this->table, 'id', ['action_type' => self::NOP]));
        $withChildren = $this->storage->findColumn(
            $this->table,
            'parent',
            ['parent' => ['in' => array_values($ids)]]
        );

        return $this->storage->delete(
            $this->table,
            ['id' => ['in' => array_values(array_diff($ids, $withChildren))]]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getAllChildrenAliases(int $parentId): array
    {
        return $this->onlyColumns(
            $this->findEntries(['parent' => $parentId, 'is_alias' => 1]),
            ['parent', 'text_md5']
        );
    }

    /**
     * An entry of several languages loses this one; the last language makes the entry a part of the past.
     *
     * @param array<string, mixed> $entry
     */
    private function archiveForDeletedTranslation(
        array $entry,
        int $languageId,
        int $linkId
    ): void {
        if (($entry['lang_mask'] & ~($languageId | 1)) !== 0) {
            $this->storage->updateBits($this->table, $this->getKey($entry), 'lang_mask', 'and', ~$languageId);
        } else {
            $this->historize($entry, $linkId);
        }
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function historize(
        array $entry,
        int $linkId
    ): void {
        $this->storage->update(
            $this->table,
            $this->getKey($entry),
            ['is_original' => 0, 'link' => $linkId, 'id' => $this->getNextId()]
        );
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    private function getKey(array $entry): array
    {
        return ['parent' => $entry['parent'], 'text_md5' => $entry['text_md5']];
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return int[] values of the column that are the id of no entry
     */
    private function findMissingIds(
        string $column,
        array $filter
    ): array {
        $ids = array_flip($this->storage->findColumn($this->table, 'id'));
        $used = array_unique($this->storage->findColumn($this->table, $column, $filter));

        return array_values(array_filter($used, static fn (int $id): bool => !isset($ids[$id])));
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array<int, array<string, mixed>>
     */
    private function findEntries(array $filter): array
    {
        return $this->storage->find($this->table, $filter, ['parent' => 1, 'text_md5' => 1]);
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     * @param string[] $columns
     *
     * @return array<int, array<string, mixed>>
     */
    private function onlyColumns(
        array $entries,
        array $columns
    ): array {
        $columns = array_flip($columns);

        return array_map(static fn (array $entry): array => array_intersect_key($entry, $columns), $entries);
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     * @param string[] $columns
     *
     * @return array<int, array<string, mixed>>
     */
    private function withoutColumns(
        array $entries,
        array $columns
    ): array {
        $columns = array_flip($columns);

        return array_map(static fn (array $entry): array => array_diff_key($entry, $columns), $entries);
    }
}
