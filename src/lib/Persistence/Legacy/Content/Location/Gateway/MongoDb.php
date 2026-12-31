<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\Location\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\ContentInfo;
use Ibexa\Contracts\Core\Persistence\Content\Location;
use Ibexa\Contracts\Core\Persistence\Content\Location\CreateStruct;
use Ibexa\Contracts\Core\Persistence\Content\Location\Handler;
use Ibexa\Contracts\Core\Persistence\Content\Location\UpdateStruct;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use Ibexa\Core\Base\Exceptions\NotFoundException as NotFound;
use Ibexa\Core\Persistence\Legacy\Bookmark\Gateway\DoctrineDatabase as BookmarkGateway;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Finder;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Target;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use RuntimeException;

/**
 * @internal Gateway implementation is considered internal. Use Persistence Location Handler instead.
 *
 * @see Handler
 */
final class MongoDb extends Gateway
{
    private const string NODE_ASSIGNMENT_TABLE = 'ibexa_node_assignment';

    /** So many locations are removed in one transaction. MongoDB ends one that takes longer than a minute */
    private const int REMOVED_AT_ONCE = 500;

    private const array IN_TREE_ORDER = ['depth' => 1, 'node_id' => 1];

    private const array LIST_COLUMNS = [
        'node_id', 'priority', 'is_hidden', 'is_invisible', 'remote_id', 'contentobject_id', 'parent_node_id',
        'path_identification_string', 'path_string', 'depth', 'sort_field', 'sort_order',
    ];

    public function __construct(
        private readonly Storage $storage,
        private readonly MaskGenerator $languageMaskGenerator,
        private readonly Finder $finder,
        private readonly int $removedAtOnce = self::REMOVED_AT_ONCE
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getBasicNodeData(
        int $nodeId,
        ?array $translations = null,
        bool $useAlwaysAvailable = true
    ): array {
        return $this->findNodes(['node_id' => $nodeId], $translations, $useAlwaysAvailable)[0]
            ?? throw new NotFound('location', $nodeId);
    }

    /**
     * @return iterable<array<string, mixed>>
     */
    public function getNodeDataList(
        array $locationIds,
        ?array $translations = null,
        bool $useAlwaysAvailable = true
    ): iterable {
        return $this->findNodes(['node_id' => ['in' => $locationIds]], $translations, $useAlwaysAvailable);
    }

    /**
     * @return array<string, mixed>
     */
    public function getBasicNodeDataByRemoteId(
        string $remoteId,
        ?array $translations = null,
        bool $useAlwaysAvailable = true
    ): array {
        return $this->findNodes(['remote_id' => $remoteId], $translations, $useAlwaysAvailable)[0]
            ?? throw new NotFound('location', $remoteId);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadLocationDataByContent(
        int $contentId,
        ?int $rootLocationId = null
    ): array {
        return $this->storage->find(
            self::CONTENT_TREE_TABLE,
            $this->getContentBelowFilter($contentId, $rootLocationId),
            ['node_id' => 1]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadLocationDataByTrashContent(
        int $contentId,
        ?int $rootLocationId = null
    ): array {
        return $this->storage->find(
            self::TRASH_TABLE,
            $this->getContentBelowFilter($contentId, $rootLocationId),
            ['node_id' => 1]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadParentLocationsDataForDraftContent(int $contentId): array
    {
        $drafts = $this->storage->count(
            ContentGateway::CONTENT_ITEM_TABLE,
            ['id' => $contentId, 'status' => ContentInfo::STATUS_DRAFT]
        );
        if ($drafts === 0) {
            return [];
        }

        $parentIds = $this->storage->findColumn(
            self::NODE_ASSIGNMENT_TABLE,
            'parent_node',
            ['contentobject_id' => $contentId, 'op_code' => self::NODE_ASSIGNMENT_OP_CODE_CREATE]
        );

        return $this->storage->find(
            self::CONTENT_TREE_TABLE,
            ['node_id' => ['in' => array_values(array_unique($parentIds))]],
            ['node_id' => 1]
        );
    }

    public function getSubtreeContent(int $sourceId): array
    {
        return $this->storage->find(
            self::CONTENT_TREE_TABLE,
            $this->getSubtreeFilter($sourceId),
            self::IN_TREE_ORDER
        );
    }

    public function getSubtreeNodeIdToContentIdMap(int $sourceId): array
    {
        return array_column($this->getSubtreeContent($sourceId), 'contentobject_id', 'node_id');
    }

    public function getSubtreeChildrenDraftContentIds(int $sourceId): array
    {
        $contentIds = $this->storage->findColumn(
            self::NODE_ASSIGNMENT_TABLE,
            'contentobject_id',
            ['parent_node' => $sourceId]
        );
        $drafts = array_flip($this->storage->findColumn(ContentGateway::CONTENT_ITEM_TABLE, 'id', [
            'id' => ['in' => array_values(array_unique($contentIds))],
            'status' => ContentInfo::STATUS_DRAFT,
        ]));

        // One entry per assignment, as an item can wait for several places
        return array_values(array_filter($contentIds, static fn (int $id): bool => isset($drafts[$id])));
    }

    public function findLocationsToRemoveFirst(int $nodeId): array
    {
        // Whoever removes what is found calls this in the transaction that removes it, so all reads fit together there
        $path = (string)$this->getBasicNodeData($nodeId)['path_string'];
        if ($this->getSubtreeSize($path) <= $this->removedAtOnce) {
            return [];
        }
        $rows = $this->storage->findColumns(
            self::CONTENT_TREE_TABLE,
            ['node_id'],
            ['path_string' => ['prefix' => $path], 'node_id' => ['not' => $nodeId]],
            ['depth' => -1, 'node_id' => -1],
            $this->removedAtOnce
        );

        return array_map('intval', array_column($rows, 'node_id'));
    }

    public function findLocationsOfContentToRemoveFirst(int $contentId): array
    {
        $locationIds = $this->storage->findColumn(
            self::CONTENT_TREE_TABLE,
            'node_id',
            ['contentobject_id' => $contentId]
        );
        foreach ($locationIds as $locationId) {
            $first = $this->findLocationsToRemoveFirst((int)$locationId);
            if ($first !== []) {
                return $first;
            }
        }

        return [];
    }

    public function findTrashItemsToDeleteFirst(): array
    {
        if ($this->storage->count(self::TRASH_TABLE) <= $this->removedAtOnce) {
            return [];
        }
        $rows = $this->storage->findColumns(
            self::TRASH_TABLE,
            ['node_id'],
            [],
            ['node_id' => 1],
            $this->removedAtOnce
        );

        return array_map('intval', array_column($rows, 'node_id'));
    }

    public function getSubtreeSize(
        string $path,
        ?int $limit = null
    ): int {
        if ($limit !== null && $limit <= 0) {
            throw new InvalidArgumentException('$limit', 'Limit must be greater than 0');
        }
        $size = $this->storage->count(self::CONTENT_TREE_TABLE, ['path_string' => ['prefix' => $path]]);

        return $limit === null ? $size : min($size, $limit);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getChildren(int $locationId): array
    {
        return $this->storage->find(
            self::CONTENT_TREE_TABLE,
            ['parent_node_id' => $locationId],
            ['node_id' => 1]
        );
    }

    /**
     * @param array<string, mixed> $sourceNodeData
     * @param array<string, mixed> $destinationNodeData
     */
    public function moveSubtreeNodes(
        array $sourceNodeData,
        array $destinationNodeData
    ): void {
        $fromPath = $sourceNodeData['path_string'];
        $oldParentPath = implode('/', array_slice(explode('/', $fromPath), 0, -2)) . '/';
        $oldParentText = implode(
            '/',
            array_slice(explode('/', (string)$sourceNodeData['path_identification_string']), 0, -1)
        );
        $newParentText = rtrim((string)$destinationNodeData['path_identification_string'], '/')
            . ($oldParentText === '' ? '/' : '');
        $isBelowInvisible = $destinationNodeData['is_hidden'] || $destinationNodeData['is_invisible'];
        $isOnlyInvisible = !$sourceNodeData['is_hidden'] && $sourceNodeData['is_invisible'];
        $hiddenNodeIds = !$isBelowInvisible && $isOnlyInvisible
            ? $this->findHiddenNodes(['contentobject_id' => $sourceNodeData['contentobject_id']], 'node_id')
            : [];

        $updates = [];
        foreach ($this->storage->find(self::CONTENT_TREE_TABLE, ['path_string' => ['prefix' => $fromPath]]) as $row) {
            // Prefixing ensures correct replacement when old parent is root node
            $path = str_replace(
                'prefix' . $oldParentPath,
                $destinationNodeData['path_string'],
                'prefix' . $row['path_string']
            );
            $values = [
                'path_string' => $path,
                'path_identification_string' => str_replace(
                    'prefix' . $oldParentText,
                    $newParentText,
                    'prefix' . $row['path_identification_string']
                ),
                'depth' => substr_count($path, '/') - 2,
            ];
            if ($row['path_string'] === $fromPath) {
                $values['parent_node_id'] = (int)implode('', array_slice(explode('/', $path), -3, 1));
            }
            if ($isBelowInvisible) {
                $values['is_invisible'] = 1;
            } elseif ($isOnlyInvisible) {
                $pathIds = array_map('intval', explode('/', trim($path, '/')));
                $values['is_invisible'] = array_intersect($pathIds, $hiddenNodeIds) === [] ? 0 : 1;
            }
            $updates[] = [['node_id' => $row['node_id']], $values];
        }
        $this->storage->updateEach(self::CONTENT_TREE_TABLE, $updates);
    }

    public function hideSubtree(string $pathString): void
    {
        $this->setNodeWithChildrenInvisible($pathString);
        $this->setNodeHidden($pathString);
    }

    public function setNodeWithChildrenInvisible(string $pathString): void
    {
        $this->storage->update(
            self::CONTENT_TREE_TABLE,
            ['path_string' => ['prefix' => $pathString]],
            ['is_invisible' => 1, 'modified_subnode' => time()]
        );
    }

    public function setNodeHidden(string $pathString): void
    {
        $this->storage->update(self::CONTENT_TREE_TABLE, ['path_string' => $pathString], ['is_hidden' => 1]);
    }

    public function unHideSubtree(string $pathString): void
    {
        $this->setNodeUnhidden($pathString);
        $this->setNodeWithChildrenVisible($pathString);
    }

    public function setNodeWithChildrenVisible(string $pathString): void
    {
        $pathIds = array_map('intval', array_filter(explode('/', $pathString)));
        if ($this->findHiddenNodes(['node_id' => ['in' => array_values($pathIds)]], 'node_id') !== []) {
            // Something above is hidden, so nothing becomes visible
            return;
        }

        $stillHidden = array_map(
            static fn (string $path): array => ['path_string' => ['prefix' => $path]],
            $this->findHiddenNodes(['path_string' => ['prefix' => $pathString]], 'path_string')
        );
        $this->storage->update(
            self::CONTENT_TREE_TABLE,
            ['path_string' => ['prefix' => $pathString], 'nor' => $stillHidden],
            ['is_invisible' => 0, 'modified_subnode' => time()]
        );
    }

    public function setNodeUnhidden(string $pathString): void
    {
        $this->storage->update(self::CONTENT_TREE_TABLE, ['path_string' => $pathString], ['is_hidden' => 0]);
    }

    public function swap(
        int $locationId1,
        int $locationId2
    ): bool {
        $nodes = array_column(
            $this->storage->find(self::CONTENT_TREE_TABLE, ['node_id' => ['in' => [$locationId1, $locationId2]]]),
            null,
            'node_id'
        );
        if (!isset($nodes[$locationId1], $nodes[$locationId2])) {
            throw new RuntimeException(sprintf(
                '%s: failed to fetch either Location %d or Location %d',
                __METHOD__,
                $locationId1,
                $locationId2
            ));
        }

        $updates = [];
        foreach ([[$locationId1, $locationId2], [$locationId2, $locationId1]] as list($id, $otherId)) {
            $other = $nodes[$otherId];
            $updates[] = [['node_id' => $id], [
                'contentobject_id' => $other['contentobject_id'],
                'contentobject_version' => $other['contentobject_version'],
                // A main location stays one, at its new place
                'main_node_id' => $other['main_node_id'] === $otherId ? $id : $other['main_node_id'],
            ]];
        }
        $this->storage->updateEach(self::CONTENT_TREE_TABLE, $updates);

        return true;
    }

    public function create(
        CreateStruct $createStruct,
        array $parentNode
    ): Location {
        $location = new Location();
        $location->contentId = $createStruct->contentId;
        $location->depth = $parentNode['depth'] + 1;
        $location->hidden = $createStruct->hidden;
        $location->invisible = $createStruct->invisible;
        $location->parentId = $parentNode['node_id'];
        $location->priority = $createStruct->priority;
        $location->remoteId = $createStruct->remoteId;
        $location->sortField = $createStruct->sortField;
        $location->sortOrder = $createStruct->sortOrder;
        $location->id = (int)$this->storage->insert(self::CONTENT_TREE_TABLE, [
            'contentobject_id' => $location->contentId,
            'contentobject_is_published' => 1,
            'contentobject_version' => $createStruct->contentVersion,
            'depth' => $location->depth,
            'is_hidden' => $location->hidden,
            'is_invisible' => $location->invisible,
            'modified_subnode' => time(),
            'parent_node_id' => $location->parentId,
            'path_string' => '',
            'priority' => $location->priority,
            'remote_id' => $location->remoteId,
            'sort_field' => $location->sortField,
            'sort_order' => $location->sortOrder,
        ]);

        // The path contains the id
        $location->pathString = $parentNode['path_string'] . $location->id . '/';
        $this->storage->update(self::CONTENT_TREE_TABLE, ['node_id' => $location->id], [
            'path_string' => $location->pathString,
            'main_node_id' => $createStruct->mainLocationId === true
                ? $location->id
                : (int)$createStruct->mainLocationId,
        ]);

        return $location;
    }

    public function createNodeAssignment(
        CreateStruct $createStruct,
        int $parentNodeId,
        int $type = self::NODE_ASSIGNMENT_OP_CODE_CREATE_NOP
    ): void {
        $this->storage->insert(self::NODE_ASSIGNMENT_TABLE, [
            'contentobject_id' => $createStruct->contentId,
            'contentobject_version' => $createStruct->contentVersion,
            'from_node_id' => 0,
            'is_main' => $createStruct->mainLocationId === true ? 1 : 0,
            'op_code' => $type,
            'parent_node' => $parentNodeId,
            // The remote id of the location; the one of the assignment itself is not in use
            'parent_remote_id' => $createStruct->remoteId,
            'remote_id' => '0',
            'sort_field' => $createStruct->sortField,
            'sort_order' => $createStruct->sortOrder,
            'priority' => $createStruct->priority,
            'is_hidden' => $createStruct->hidden,
        ]);
    }

    public function isDraftMadeInExponential(
        int $contentId,
        int $versionNo
    ): bool {
        return $this->storage->count(
            self::NODE_ASSIGNMENT_TABLE,
            [
                'contentobject_id' => $contentId,
                'contentobject_version' => $versionNo,
                'from_node_id' => self::NODE_ASSIGNMENT_FROM_NODE_ID_EXPONENTIAL_DRAFT,
            ]
        ) > 0;
    }

    public function deleteNodeAssignment(
        int $contentId,
        ?int $versionNo = null
    ): void {
        $this->storage->delete(
            self::NODE_ASSIGNMENT_TABLE,
            ['contentobject_id' => $contentId]
                + ($versionNo === null ? [] : ['contentobject_version' => $versionNo])
        );
    }

    public function updateNodeAssignment(
        int $contentObjectId,
        int $oldParent,
        int $newParent,
        int $opcode
    ): void {
        $this->storage->update(
            self::NODE_ASSIGNMENT_TABLE,
            ['contentobject_id' => $contentObjectId, 'parent_node' => $oldParent],
            ['parent_node' => $newParent, 'op_code' => $opcode]
        );
    }

    public function createLocationsFromNodeAssignments(
        int $contentId,
        int $versionNo
    ): void {
        $content = $this->storage->findOne(ContentGateway::CONTENT_ITEM_TABLE, ['id' => $contentId]);
        if ($content === null) {
            return;
        }

        $assignments = $this->storage->find(self::NODE_ASSIGNMENT_TABLE, [
            'contentobject_id' => $contentId,
            'contentobject_version' => $versionNo,
            'op_code' => self::NODE_ASSIGNMENT_OP_CODE_CREATE,
        ], ['id' => 1]);
        foreach ($assignments as $assignment) {
            $parent = $this->getBasicNodeData($assignment['parent_node']);
            $this->create(
                new CreateStruct([
                    'contentId' => $contentId,
                    'contentVersion' => $versionNo,
                    // True stands for a new main location
                    'mainLocationId' => $assignment['is_main'] ? true : $this->getMainNodeId($contentId) ?? true,
                    'remoteId' => $assignment['parent_remote_id'],
                    'sortField' => $assignment['sort_field'],
                    'sortOrder' => $assignment['sort_order'],
                    'priority' => $assignment['priority'],
                    'hidden' => $assignment['is_hidden'],
                    'invisible' => $assignment['is_hidden']
                        || $content['is_hidden']
                        || $parent['is_hidden']
                        || $parent['is_invisible'],
                ]),
                $parent
            );
            $this->updateNodeAssignment(
                $contentId,
                $assignment['parent_node'],
                $assignment['parent_node'],
                self::NODE_ASSIGNMENT_OP_CODE_CREATE_NOP
            );
        }
    }

    public function updateLocationsContentVersionNo(
        int $contentId,
        int $versionNo
    ): void {
        $this->storage->update(
            self::CONTENT_TREE_TABLE,
            ['contentobject_id' => $contentId],
            ['contentobject_version' => $versionNo]
        );
    }

    public function update(
        UpdateStruct $location,
        int $locationId
    ): void {
        $this->storage->update(self::CONTENT_TREE_TABLE, ['node_id' => $locationId], [
            'priority' => $location->priority,
            'remote_id' => $location->remoteId,
            'sort_order' => $location->sortOrder,
            'sort_field' => $location->sortField,
        ]);
    }

    public function updatePathIdentificationString(
        int $locationId,
        int $parentLocationId,
        string $text
    ): void {
        $parentText = $this->getBasicNodeData($parentLocationId)['path_identification_string'];
        $this->storage->update(
            self::CONTENT_TREE_TABLE,
            ['node_id' => $locationId],
            ['path_identification_string' => empty($parentText) ? $text : $parentText . '/' . $text]
        );
    }

    public function removeLocation(mixed $locationId): void
    {
        $this->storage->delete(self::CONTENT_TREE_TABLE, ['node_id' => (int)$locationId]);
        // In SQL, a foreign key does this
        $this->storage->delete(BookmarkGateway::TABLE_BOOKMARKS, ['node_id' => (int)$locationId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getFallbackMainNodeData(
        mixed $contentId,
        mixed $locationId
    ): array {
        $location = $this->storage->findOne(
            self::CONTENT_TREE_TABLE,
            ['contentobject_id' => (int)$contentId, 'node_id' => ['not' => (int)$locationId]],
            ['node_id' => 1]
        );

        return $location === null ? [] : [
            'node_id' => $location['node_id'],
            'contentobject_version' => $location['contentobject_version'],
            'parent_node_id' => $location['parent_node_id'],
        ];
    }

    public function trashLocation(int $locationId): void
    {
        $location = $this->getBasicNodeData($locationId);
        $contentId = $location['contentobject_id'];
        unset($location['contentobject_is_published']);
        $this->storage->insert(self::TRASH_TABLE, ['trashed' => time()] + $location);
        $this->removeLocation($locationId);
        $this->setContentStatus($contentId, ContentInfo::STATUS_TRASHED);
    }

    public function untrashLocation(
        int $locationId,
        ?int $newParentId = null
    ): Location {
        $row = $this->loadTrashByLocation($locationId);
        $location = $this->create(
            new CreateStruct([
                'priority' => $row['priority'],
                'hidden' => $row['is_hidden'],
                'invisible' => $row['is_invisible'],
                'remoteId' => $row['remote_id'],
                'contentId' => $row['contentobject_id'],
                'contentVersion' => $row['contentobject_version'],
                // Restored location is always main location
                'mainLocationId' => true,
                'sortField' => $row['sort_field'],
                'sortOrder' => $row['sort_order'],
            ]),
            $this->getBasicNodeData($newParentId ?? $row['parent_node_id'])
        );
        $this->removeElementFromTrash($locationId);
        $this->setContentStatus($row['contentobject_id'], ContentInfo::STATUS_PUBLISHED);

        return $location;
    }

    /**
     * @return array<string, mixed>
     */
    public function loadTrashByLocation(int $locationId): array
    {
        return $this->storage->findOne(self::TRASH_TABLE, ['node_id' => $locationId])
            ?? throw new NotFound('trash', $locationId);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTrashed(
        int $offset,
        ?int $limit,
        ?array $sort = null,
        ?CriterionInterface $criterion = null
    ): array {
        // As in SQL, the offset counts only together with a limit
        return $this->finder->find(
            Target::trash(),
            $criterion ?? new Criterion\MatchAll(),
            new Condition(),
            $sort ?? [],
            $limit === null ? 0 : $offset,
            $limit ?? 0,
            [],
            false
        )['rows'];
    }

    public function countTrashed(?CriterionInterface $criterion = null): int
    {
        // Every content has an id, so this asks only that it is still there
        return $this->finder->count(
            Target::trash(),
            $criterion ?? new Criterion\MatchAll(),
            new Condition(['id' => ['gt' => 0]])
        );
    }

    public function cleanupTrash(): void
    {
        $this->storage->deleteAll(self::TRASH_TABLE);
    }

    public function removeElementFromTrash(int $id): void
    {
        $this->storage->delete(self::TRASH_TABLE, ['node_id' => $id]);
    }

    public function setSectionForSubtree(
        string $pathString,
        int $sectionId
    ): bool {
        $contentIds = $this->storage->findColumn(
            self::CONTENT_TREE_TABLE,
            'contentobject_id',
            ['path_string' => ['prefix' => $pathString]]
        );

        return $contentIds !== [] && $this->storage->update(
            ContentGateway::CONTENT_ITEM_TABLE,
            ['id' => ['in' => array_values(array_unique($contentIds))]],
            ['section_id' => $sectionId]
        ) > 0;
    }

    public function countLocationsByContentId(int $contentId): int
    {
        return $this->storage->count(self::CONTENT_TREE_TABLE, ['contentobject_id' => $contentId]);
    }

    public function changeMainLocation(
        int $contentId,
        int $locationId,
        int $versionNo,
        int $parentLocationId
    ): void {
        $this->storage->update(
            self::CONTENT_TREE_TABLE,
            ['contentobject_id' => $contentId],
            ['main_node_id' => $locationId]
        );

        $assignments = ['contentobject_id' => $contentId, 'contentobject_version' => $versionNo];
        $this->storage->updateEach(self::NODE_ASSIGNMENT_TABLE, [
            [$assignments + ['parent_node' => ['not' => $parentLocationId]], ['is_main' => 0]],
            [$assignments + ['parent_node' => $parentLocationId], ['is_main' => 1]],
        ]);
    }

    public function countAllLocations(): int
    {
        return $this->storage->count(
            self::CONTENT_TREE_TABLE,
            ['node_id' => ['differsFrom' => 'parent_node_id']]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadAllLocationsData(
        int $offset,
        int $limit
    ): array {
        if ($limit === 0) {
            return [];
        }
        $columns = array_flip(self::LIST_COLUMNS);

        return array_map(
            static fn (array $row): array => array_intersect_key($row, $columns),
            $this->storage->find(
                self::CONTENT_TREE_TABLE,
                ['node_id' => ['differsFrom' => 'parent_node_id']],
                self::IN_TREE_ORDER,
                $offset,
                $limit
            )
        );
    }

    /**
     * @param array<string, mixed> $filter
     * @param string[]|null $translations only locations of content in one of these languages, and the root
     *
     * @return array<int, array<string, mixed>>
     */
    private function findNodes(
        array $filter,
        ?array $translations,
        bool $useAlwaysAvailable
    ): array {
        if (empty($translations)) {
            return $this->storage->find(self::CONTENT_TREE_TABLE, $filter, ['node_id' => 1]);
        }

        try {
            $mask = $this->languageMaskGenerator->generateLanguageMaskFromLanguageCodes(
                $translations,
                $useAlwaysAvailable
            );
        } catch (NotFoundException $e) {
            return $this->storage->find(self::CONTENT_TREE_TABLE, $filter, ['node_id' => 1]);
        }
        [$nodes, $translated] = $this->storage->readAtOnce(function () use ($filter, $mask): array {
            $nodes = $this->storage->find(self::CONTENT_TREE_TABLE, $filter, ['node_id' => 1]);

            return [$nodes, array_flip($this->storage->findColumn(ContentGateway::CONTENT_ITEM_TABLE, 'id', [
                'id' => ['in' => array_values(array_unique(array_column($nodes, 'contentobject_id')))],
                'language_mask' => ['bits' => $mask],
            ]))];
        });

        return array_values(array_filter(
            $nodes,
            static fn (array $node): bool => isset($translated[$node['contentobject_id']])
                || $node['node_id'] === $node['parent_node_id']
        ));
    }

    /**
     * Locations that are hidden themselves or whose content is hidden.
     *
     * @param array<string, mixed> $filter
     *
     * @return array<int, mixed> values of $column
     */
    private function findHiddenNodes(
        array $filter,
        string $column
    ): array {
        $contentIds = $this->storage->findColumn(self::CONTENT_TREE_TABLE, 'contentobject_id', $filter);
        $hiddenContentIds = $this->storage->findColumn(ContentGateway::CONTENT_ITEM_TABLE, 'id', [
            'id' => ['in' => array_values(array_unique($contentIds))],
            'is_hidden' => 1,
        ]);

        return $this->storage->findColumn(self::CONTENT_TREE_TABLE, $column, $filter + [
            'or' => [['is_hidden' => 1], ['contentobject_id' => ['in' => $hiddenContentIds]]],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getContentBelowFilter(
        int $contentId,
        ?int $rootLocationId
    ): array {
        return ['contentobject_id' => $contentId]
            + ($rootLocationId === null ? [] : ['path_string' => ['contains' => "/{$rootLocationId}/"]]);
    }

    /**
     * The path of the location leads to the index; without it all paths have to be looked at.
     *
     * @return array<string, mixed>
     */
    private function getSubtreeFilter(int $locationId): array
    {
        $location = $this->storage->findOne(self::CONTENT_TREE_TABLE, ['node_id' => $locationId]);

        return ['path_string' => $location === null
            ? ['contains' => "/{$locationId}/"]
            : ['prefix' => $location['path_string']]];
    }

    private function getMainNodeId(int $contentId): ?int
    {
        $location = $this->storage->findOne(
            self::CONTENT_TREE_TABLE,
            ['contentobject_id' => $contentId, 'node_id' => ['sameAs' => 'main_node_id']]
        );

        return $location['node_id'] ?? null;
    }

    private function setContentStatus(
        int $contentId,
        int $status
    ): void {
        $this->storage->update(ContentGateway::CONTENT_ITEM_TABLE, ['id' => $contentId], ['status' => $status]);
    }
}
