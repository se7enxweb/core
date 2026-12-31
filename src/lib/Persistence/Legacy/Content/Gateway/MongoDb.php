<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\Gateway;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Ibexa\Contracts\Core\Persistence\Content;
use Ibexa\Contracts\Core\Persistence\Content\ContentInfo;
use Ibexa\Contracts\Core\Persistence\Content\CreateStruct;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\Handler;
use Ibexa\Contracts\Core\Persistence\Content\Language\Handler as LanguageHandler;
use Ibexa\Contracts\Core\Persistence\Content\MetadataUpdateStruct;
use Ibexa\Contracts\Core\Persistence\Content\Relation\CreateStruct as RelationCreateStruct;
use Ibexa\Contracts\Core\Persistence\Content\UpdateStruct;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\RelationType;
use Ibexa\Contracts\Core\Repository\Values\Content\VersionInfo as APIVersionInfo;
use Ibexa\Core\Base\Exceptions\BadStateException;
use Ibexa\Core\Base\Exceptions\NotFoundException;
use Ibexa\Core\FieldType\FieldTypeAliasResolverInterface;
use Ibexa\Core\Persistence\Legacy\Content\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\LanguageSet;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator as LanguageMaskGenerator;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldValue;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use RuntimeException;
use Throwable;

/**
 * @internal Gateway implementation is considered internal. Use Persistence Content Handler instead.
 *
 * @see Handler
 */
final class MongoDb extends Gateway
{
    private const int ALWAYS_AVAILABLE = 1;

    /** The bits of all languages: a "language_id" with none of them is that of a language without a bit, and stays 0 */
    private const int LANGUAGE_BITS = PHP_INT_MAX & ~self::ALWAYS_AVAILABLE;

    private const array CONTENT_COLUMNS = [
        'id', 'content_type_id', 'section_id', 'owner_id', 'remote_id', 'current_version', 'initial_language_id',
        'modified', 'published', 'status', 'name', 'language_mask', 'is_hidden',
    ];

    private const array VERSION_COLUMNS = [
        'id', 'version', 'modified', 'creator_id', 'created', 'status', 'language_mask', 'initial_language_id',
    ];

    private const array FIELD_COLUMNS = [
        'id', 'content_type_field_definition_id', 'data_type_string', 'language_code', 'language_id', 'data_float',
        'data_int', 'data_text', 'sort_key_int', 'sort_key_string',
    ];

    private const array RELATION_COLUMNS = [
        'id', 'content_type_field_definition_id', 'from_contentobject_id', 'from_contentobject_version',
        'relation_type', 'to_contentobject_id',
    ];

    /** The order of the index "from", in which SQL copies them */
    private const array ORDER_OF_COPIED_RELATIONS = [
        'from_contentobject_version' => 1,
        'content_type_field_definition_id' => 1,
        'id' => 1,
    ];

    /** The most items and bytes of fields that are kept in memory while a subtree is copied */
    public const int ITEMS_READ_AHEAD = 100;
    public const int BYTES_READ_AHEAD = 4194304;

    /** @var array<int, int> announced version numbers by content id, without those that were read */
    private array $announced = [];

    private ?int $announcedInTransaction = null;

    /** @var array<int, array<int, array<string, mixed>>> what load() returns, by content id */
    private array $rowsReadAhead = [];

    /** @var array<int, array<int, array<string, mixed>>> what loadVersionedNameData() returns, by content id */
    private array $namesReadAhead = [];

    /** @var array<int, array<int, array<string, mixed>>> rows for copyRelations(), by content id */
    private array $relationsReadAhead = [];

    /** @var array<int, int> version number by content id, of everything read ahead */
    private array $versionNumbersReadAhead = [];

    public function __construct(
        private readonly Storage $storage,
        private readonly LanguageHandler $languageHandler,
        private readonly LanguageMaskGenerator $languageMaskGenerator,
        private readonly FieldTypeAliasResolverInterface $fieldTypeAliasResolver,
        private readonly int $itemsReadAhead = self::ITEMS_READ_AHEAD,
        private readonly int $bytesReadAhead = self::BYTES_READ_AHEAD
    ) {}

    public function insertContentObject(
        CreateStruct $struct,
        int $currentVersionNo = 1
    ): int {
        $initialLanguageId = !empty($struct->mainLanguageId) ? $struct->mainLanguageId : $struct->initialLanguageId;
        $initialLanguageCode = $this->languageHandler->load($initialLanguageId)->languageCode;

        return (int)$this->storage->insert(self::CONTENT_ITEM_TABLE, [
            'current_version' => $currentVersionNo,
            'name' => $struct->name[$initialLanguageCode] ?? '',
            'content_type_id' => $struct->typeId,
            'section_id' => $struct->sectionId,
            'owner_id' => $struct->ownerId,
            'initial_language_id' => $initialLanguageId,
            'remote_id' => $struct->remoteId,
            'modified' => 0,
            'published' => 0,
            'status' => ContentInfo::STATUS_DRAFT,
            'language_mask' => $this->languageMaskGenerator->generateLanguageMaskForFields(
                $struct->fields,
                $initialLanguageCode,
                $struct->alwaysAvailable
            ),
        ]);
    }

    public function insertVersion(
        VersionInfo $versionInfo,
        array $fields
    ): int {
        return (int)$this->storage->insert(self::CONTENT_VERSION_TABLE, [
            'version' => $versionInfo->versionNo,
            'modified' => $versionInfo->modificationDate,
            'creator_id' => $versionInfo->creatorId,
            'created' => $versionInfo->creationDate,
            'status' => $versionInfo->status,
            'initial_language_id' => $this->languageHandler->loadByLanguageCode($versionInfo->initialLanguageCode)->id,
            'contentobject_id' => $versionInfo->contentInfo->id,
            'language_mask' => $this->languageMaskGenerator->generateLanguageMaskForFields(
                $fields,
                $versionInfo->initialLanguageCode,
                $versionInfo->contentInfo->alwaysAvailable
            ),
        ]);
    }

    public function updateContent(
        int $contentId,
        MetadataUpdateStruct $struct,
        ?VersionInfo $prePublishVersionInfo = null
    ): void {
        /** @var bool|null $alwaysAvailable null leaves it as it is */
        $alwaysAvailable = $struct->alwaysAvailable;
        /** @var int|null $mainLanguageId null leaves it as it is */
        $mainLanguageId = $struct->mainLanguageId;
        $values = array_filter([
            'name' => $struct->name,
            'initial_language_id' => $mainLanguageId,
            'modified' => $struct->modificationDate,
            'owner_id' => $struct->ownerId,
            'published' => $struct->publicationDate,
            'remote_id' => $struct->remoteId,
            'is_hidden' => $struct->isHidden,
        ], static fn (mixed $value): bool => $value !== null);
        if ($prePublishVersionInfo !== null) {
            $values['language_mask'] = $this->languageMaskGenerator->generateLanguageMaskFromLanguageCodes(
                $prePublishVersionInfo->languageCodes,
                $alwaysAvailable ?? $prePublishVersionInfo->contentInfo->alwaysAvailable
            );
        }
        if ($values !== []) {
            $this->storage->update(self::CONTENT_ITEM_TABLE, ['id' => $contentId], $values);
        }

        // The flag lies in several tables
        if ($alwaysAvailable !== null || $mainLanguageId !== null) {
            $this->updateAlwaysAvailableFlag($contentId, $alwaysAvailable);
        }
    }

    public function updateVersion(
        int $contentId,
        int $versionNo,
        UpdateStruct $struct
    ): void {
        $filter = ['contentobject_id' => $contentId, 'version' => $versionNo];
        $this->storage->update(self::CONTENT_VERSION_TABLE, $filter, [
            'creator_id' => $struct->creatorId,
            'modified' => $struct->modificationDate,
            'initial_language_id' => $struct->initialLanguageId,
        ]);
        $this->storage->updateBits(
            self::CONTENT_VERSION_TABLE,
            $filter,
            'language_mask',
            'or',
            $this->languageMaskGenerator->generateLanguageMaskForFields(
                $struct->fields,
                $this->languageHandler->load($struct->initialLanguageId)->languageCode,
                false
            )
        );
    }

    public function updateAlwaysAvailableFlag(
        int $contentId,
        ?bool $newAlwaysAvailable = null
    ): void {
        $content = $this->loadContentInfo($contentId);
        $versionNo = $content['current_version'];
        $isAlwaysAvailable = $newAlwaysAvailable
            ?? ($content['language_mask'] & self::ALWAYS_AVAILABLE) === self::ALWAYS_AVAILABLE;

        $this->setAlwaysAvailable(self::CONTENT_ITEM_TABLE, ['id' => $contentId], 'language_mask', $isAlwaysAvailable);
        $this->setAlwaysAvailable(
            self::CONTENT_NAME_TABLE,
            ['contentobject_id' => $contentId, 'content_version' => $versionNo, 'language_id' => ['bits' => self::LANGUAGE_BITS]],
            'language_id',
            $isAlwaysAvailable
        );

        $fields = ['contentobject_id' => $contentId, 'version' => $versionNo];
        $fieldsWithBit = $fields + ['language_id' => ['bits' => self::LANGUAGE_BITS]];
        if (!$this->languageMaskGenerator->isLanguageMaskComposite($content['language_mask'])) {
            $this->setAlwaysAvailable(self::CONTENT_FIELD_TABLE, $fieldsWithBit, 'language_id', $isAlwaysAvailable);

            return;
        }
        // With several languages, only the fields in the main language carry the flag
        $this->setAlwaysAvailable(self::CONTENT_FIELD_TABLE, $fields, 'language_id', false);
        if ($isAlwaysAvailable) {
            $this->setAlwaysAvailable(
                self::CONTENT_FIELD_TABLE,
                $fields + ['language_id' => ['bits' => $content['initial_language_id']]],
                'language_id',
                true
            );
        }
    }

    public function setStatus(
        int $contentId,
        int $version,
        int $status
    ): bool {
        if ($status === APIVersionInfo::STATUS_PUBLISHED) {
            $this->setPublishedStatus($contentId, $version);

            return true;
        }

        return $this->setVersionStatus($contentId, $version, $status) > 0;
    }

    public function setPublishedStatus(
        int $contentId,
        int $status
    ): void {
        $versionNo = $status;
        // Two publications at once both write the content item below, so one of them is refused
        $published = $this->storage->count(
            self::CONTENT_VERSION_TABLE,
            ['contentobject_id' => $contentId, 'status' => VersionInfo::STATUS_PUBLISHED]
        );
        if (
            $published > 0
            || $this->setVersionStatus($contentId, $versionNo, VersionInfo::STATUS_PUBLISHED) === 0
        ) {
            throw new BadStateException(
                '$contentId',
                "Someone just published another version of Content item {$contentId}"
            );
        }

        $this->storage->update(
            self::CONTENT_ITEM_TABLE,
            ['id' => $contentId],
            ['status' => ContentInfo::STATUS_PUBLISHED, 'current_version' => $versionNo]
        );
    }

    public function insertNewField(
        Content $content,
        Field $field,
        StorageFieldValue $value
    ): int {
        return (int)$this->storage->insert(
            self::CONTENT_FIELD_TABLE,
            $this->getNewFieldValues($content, $field, $value)
        );
    }

    public function insertExistingField(
        Content $content,
        Field $field,
        StorageFieldValue $value
    ): void {
        $this->storage->insert(
            self::CONTENT_FIELD_TABLE,
            ['id' => $field->id] + $this->getNewFieldValues($content, $field, $value)
        );
    }

    public function updateField(
        Field $field,
        StorageFieldValue $value
    ): void {
        $this->storage->update(
            self::CONTENT_FIELD_TABLE,
            ['id' => $field->id, 'version' => $field->versionNo],
            $this->getFieldValues($value)
        );
    }

    public function updateNonTranslatableField(
        Field $field,
        StorageFieldValue $value,
        int $contentId
    ): void {
        $this->storage->update(
            self::CONTENT_FIELD_TABLE,
            [
                'contentobject_id' => $contentId,
                'version' => $field->versionNo,
                'content_type_field_definition_id' => $field->fieldDefinitionId,
            ],
            $this->getFieldValues($value)
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function load(
        int $contentId,
        ?int $version = null,
        ?array $translations = null
    ): array {
        if ($version !== null && $translations === null && ($this->announced[$contentId] ?? null) === $version) {
            $this->readNextBlock($contentId);
        }

        return ($translations === null ? $this->takeReadAhead($this->rowsReadAhead, $contentId, $version) : null)
            ?? $this->loadWithFields([$contentId], $version, $translations);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadContentList(
        array $contentIds,
        ?array $translations = null
    ): array {
        return $this->loadWithFields($contentIds, null, $translations);
    }

    /**
     * @return array<string, mixed>
     */
    public function loadContentInfo(int $contentId): array
    {
        return $this->loadInfos(['id' => $contentId])[0]
            ?? throw new NotFoundException('content', "id: $contentId");
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadContentInfoList(array $contentIds): array
    {
        return $this->loadInfos(['id' => ['in' => $contentIds]]);
    }

    /**
     * @return array<string, mixed>
     */
    public function loadContentInfoByRemoteId(string $remoteId): array
    {
        return $this->loadInfos(['remote_id' => $remoteId])[0]
            ?? throw new NotFoundException('content', "remote_id: $remoteId");
    }

    /**
     * @return array<string, mixed>
     */
    public function loadContentInfoByLocationId(int $locationId): array
    {
        $location = $this->storage->findOne(LocationGateway::CONTENT_TREE_TABLE, ['node_id' => $locationId]);
        $content = $location === null
            ? null
            : $this->storage->findOne(self::CONTENT_ITEM_TABLE, ['id' => $location['contentobject_id']]);
        if ($content === null) {
            throw new NotFoundException('content', "node_id: $locationId");
        }

        return $content + ['content_tree_main_node_id' => $location['main_node_id']];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadVersionInfo(
        int $contentId,
        ?int $versionNo = null
    ): array {
        if ($versionNo === null) {
            return $this->loadVersionInfoList([$contentId]);
        }

        return $this->loadVersions(['contentobject_id' => $contentId, 'version' => $versionNo]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadVersionInfoList(array $contentIds): array
    {
        // Pairs of content and version that do not belong together are taken out afterwards
        $versionNumbers = array_values(array_unique($this->storage->findColumn(
            self::CONTENT_ITEM_TABLE,
            'current_version',
            ['id' => ['in' => $contentIds]]
        )));

        return array_values(array_filter(
            $this->loadVersions([
                'contentobject_id' => ['in' => $contentIds],
                'version' => ['in' => $versionNumbers],
            ]),
            static fn (array $row): bool => $row['content_version_version'] === $row['content_current_version']
        ));
    }

    public function loadVersionNoArchivedWithin(
        int $contentId,
        int $seconds
    ): array {
        $since = time() - $seconds;
        if ($since < 0) {
            return [];
        }

        return $this->loadVersions([
            'contentobject_id' => $contentId,
            'status' => VersionInfo::STATUS_ARCHIVED,
            'modified' => ['gt' => $since],
        ], ['modified' => -1, 'id' => 1]);
    }

    public function countVersionsForUser(
        int $userId,
        int $status = VersionInfo::STATUS_DRAFT
    ): int {
        $contentIds = $this->storage->findColumn(
            self::CONTENT_VERSION_TABLE,
            'contentobject_id',
            ['creator_id' => $userId, 'status' => $status]
        );
        $counted = array_flip($this->storage->findColumn(self::CONTENT_ITEM_TABLE, 'id', [
            'id' => ['in' => array_values(array_unique($contentIds))],
            'status' => ['not' => ContentInfo::STATUS_TRASHED],
        ]));

        return count(array_filter($contentIds, static fn (int $id): bool => isset($counted[$id])));
    }

    public function listVersionsForUser(
        int $userId,
        int $status = VersionInfo::STATUS_DRAFT
    ): array {
        return $this->loadVersions(['creator_id' => $userId, 'status' => $status], ['id' => 1]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadVersionsForUser(
        int $userId,
        int $status = VersionInfo::STATUS_DRAFT,
        int $offset = 0,
        int $limit = -1
    ): array {
        $rows = array_filter(
            $this->loadVersions(['creator_id' => $userId, 'status' => $status], ['modified' => -1, 'id' => -1]),
            static fn (array $row): bool => $row['content_status'] !== ContentInfo::STATUS_TRASHED
        );

        return array_slice($rows, $offset, $limit > 0 ? $limit : null);
    }

    public function listVersions(
        int $contentId,
        ?int $status = null,
        int $limit = -1
    ): array {
        return $this->loadVersions(
            ['contentobject_id' => $contentId] + ($status === null ? [] : ['status' => $status]),
            ['id' => 1],
            max($limit, 0)
        );
    }

    public function listVersionNumbers(int $contentId): array
    {
        $numbers = array_unique($this->storage->findColumn(
            self::CONTENT_VERSION_TABLE,
            'version',
            ['contentobject_id' => $contentId]
        ));
        sort($numbers);

        return $numbers;
    }

    public function getLastVersionNumber(int $contentId): int
    {
        $last = $this->storage->findOne(
            self::CONTENT_VERSION_TABLE,
            ['contentobject_id' => $contentId],
            ['version' => -1]
        );

        return $last['version'] ?? 0;
    }

    public function getLastVersionNumberForUpdate(int $contentId): int
    {
        $this->storage->lock(self::CONTENT_ITEM_TABLE, ['id' => $contentId], 'current_version');

        return $this->getLastVersionNumber($contentId);
    }

    public function getAllLocationIds(int $contentId): array
    {
        return $this->storage->findColumn(
            LocationGateway::CONTENT_TREE_TABLE,
            'node_id',
            ['contentobject_id' => $contentId]
        );
    }

    public function getFieldIdsByType(
        int $contentId,
        ?int $versionNo = null,
        ?string $languageCode = null
    ): array {
        $filter = ['contentobject_id' => $contentId];
        if ($versionNo !== null) {
            $filter['version'] = $versionNo;
        }
        if (!empty($languageCode)) {
            $filter['language_code'] = $languageCode;
        }

        $ids = [];
        foreach ($this->storage->find(self::CONTENT_FIELD_TABLE, $filter, ['id' => 1, 'version' => 1]) as $field) {
            $ids[$field['data_type_string']][] = $field['id'];
        }

        return $ids;
    }

    public function deleteRelations(
        int $contentId,
        ?int $versionNo = null
    ): void {
        $this->storage->delete(self::CONTENT_RELATION_TABLE, $versionNo === null
            ? ['or' => [['from_contentobject_id' => $contentId], ['to_contentobject_id' => $contentId]]]
            : ['from_contentobject_id' => $contentId, 'from_contentobject_version' => $versionNo]);
    }

    public function removeReverseFieldRelations(int $contentId): void
    {
        $relations = $this->storage->find(self::CONTENT_RELATION_TABLE, [
            'to_contentobject_id' => $contentId,
            'relation_type' => ['bits' => RelationType::FIELD->value | RelationType::ASSET->value],
        ]);
        foreach ($relations as $relation) {
            $fields = $this->storage->find(self::CONTENT_FIELD_TABLE, [
                'contentobject_id' => $relation['from_contentobject_id'],
                'version' => $relation['from_contentobject_version'],
                'content_type_field_definition_id' => $relation['content_type_field_definition_id'],
            ]);
            foreach ($fields as $field) {
                $values = match ($this->fieldTypeAliasResolver->resolveIdentifier($field['data_type_string'])) {
                    'ibexa_object_relation' => ['data_int' => null, 'sort_key_int' => 0],
                    'ibexa_object_relation_list' => [
                        'data_text' => $this->removeFromRelationList($contentId, (string)$field['data_text']),
                    ],
                    'ibexa_image_asset' => ['data_text' => null, 'data_int' => null, 'sort_key_int' => 0],
                    default => null,
                };
                if ($values !== null) {
                    $this->storage->update(
                        self::CONTENT_FIELD_TABLE,
                        ['id' => $field['id'], 'version' => $field['version']],
                        $values
                    );
                }
            }
        }
    }

    public function removeRelationsByFieldDefinitionId(int $fieldDefinitionId): void
    {
        $this->storage->delete(
            self::CONTENT_RELATION_TABLE,
            ['content_type_field_definition_id' => $fieldDefinitionId]
        );
    }

    public function deleteField(int $fieldId): void
    {
        $this->storage->delete(self::CONTENT_FIELD_TABLE, ['id' => $fieldId]);
    }

    public function deleteFields(
        int $contentId,
        ?int $versionNo = null
    ): void {
        $this->deleteOfContent(self::CONTENT_FIELD_TABLE, 'version', $contentId, $versionNo);
    }

    public function deleteVersions(
        int $contentId,
        ?int $versionNo = null
    ): void {
        $this->deleteOfContent(self::CONTENT_VERSION_TABLE, 'version', $contentId, $versionNo);
    }

    public function deleteNames(
        int $contentId,
        ?int $versionNo = null
    ): void {
        $this->deleteOfContent(self::CONTENT_NAME_TABLE, 'content_version', $contentId, $versionNo);
    }

    public function setName(
        int $contentId,
        int $version,
        string $name,
        string $languageCode
    ): void {
        $language = $this->languageHandler->loadByLanguageCode($languageCode);
        $languageId = LanguageSet::isExtraId($language->id) ? 0 : $language->id;
        $content = $this->storage->findOne(self::CONTENT_ITEM_TABLE, ['id' => $contentId]);
        $isMainLanguage = $content !== null
            && $content['initial_language_id'] === $languageId
            && ($content['language_mask'] & $languageId) !== 0;

        $key = [
            'contentobject_id' => $contentId,
            'content_version' => $version,
            'content_translation' => $language->languageCode,
        ];
        $values = [
            'name' => $name,
            // Without the content there is no language, and the name is refused
            'language_id' => match (true) {
                $content === null => null,
                $isMainLanguage => $languageId | self::ALWAYS_AVAILABLE,
                default => $languageId,
            },
            'real_translation' => $language->languageCode,
        ];
        if ($this->storage->count(self::CONTENT_NAME_TABLE, $key) > 0) {
            $this->storage->update(self::CONTENT_NAME_TABLE, $key, $values);
        } else {
            $this->storage->insert(self::CONTENT_NAME_TABLE, $key + $values);
        }
    }

    public function deleteContent(int $contentId): void
    {
        $this->storage->delete(self::CONTENT_ITEM_TABLE, ['id' => $contentId]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadRelations(
        int $contentId,
        ?int $contentVersionNo = null,
        ?int $relationType = null
    ): array {
        return $this->prefixRelations($this->findRelations($contentId, $contentVersionNo, $relationType));
    }

    public function countRelations(
        int $contentId,
        ?int $contentVersionNo = null,
        ?int $relationType = null
    ): int {
        return count($this->findRelations($contentId, $contentVersionNo, $relationType));
    }

    public function listRelations(
        int $contentId,
        int $limit,
        int $offset = 0,
        ?int $contentVersionNo = null,
        ?int $relationType = null
    ): array {
        return $this->prefixRelations(array_slice(
            $this->findRelations($contentId, $contentVersionNo, $relationType),
            $offset,
            $limit
        ));
    }

    public function countReverseRelations(
        int $toContentId,
        ?int $relationType = null
    ): int {
        return count($this->findReverseRelations($toContentId, $relationType));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadReverseRelations(
        int $toContentId,
        ?int $relationType = null
    ): array {
        return $this->prefixRelations($this->findReverseRelations($toContentId, $relationType));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listReverseRelations(
        int $toContentId,
        int $offset = 0,
        int $limit = -1,
        ?int $relationType = null
    ): array {
        return $this->prefixRelations(array_slice(
            $this->findReverseRelations($toContentId, $relationType),
            $offset,
            $limit > 0 ? $limit : null
        ));
    }

    public function insertRelation(RelationCreateStruct $createStruct): int
    {
        return (int)$this->storage->insert(self::CONTENT_RELATION_TABLE, [
            'content_type_field_definition_id' => (int)$createStruct->sourceFieldDefinitionId,
            'from_contentobject_id' => $createStruct->sourceContentId,
            'from_contentobject_version' => $createStruct->sourceContentVersionNo,
            'relation_type' => $createStruct->type,
            'to_contentobject_id' => $createStruct->destinationContentId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function loadRelation(int $relationId): array
    {
        return $this->prefixRelations($this->storage->find(self::CONTENT_RELATION_TABLE, ['id' => $relationId]))[0]
            ?? throw new NotFoundException('Relation', $relationId);
    }

    public function deleteRelation(
        int $relationId,
        int $type
    ): void {
        $relation = $this->storage->findOne(self::CONTENT_RELATION_TABLE, ['id' => $relationId]);
        if ($relation === null) {
            return;
        }

        // One row can stand for several types, one bit each
        if ($relation['relation_type'] === $type) {
            $this->storage->delete(self::CONTENT_RELATION_TABLE, ['id' => $relationId]);
        } elseif (($relation['relation_type'] & $type) !== 0) {
            $this->storage->updateBits(
                self::CONTENT_RELATION_TABLE,
                ['id' => $relationId],
                'relation_type',
                'and',
                ~$type
            );
        }
    }

    public function getContentIdsByContentTypeId(int $contentTypeId): array
    {
        return $this->storage->findColumn(self::CONTENT_ITEM_TABLE, 'id', ['content_type_id' => $contentTypeId]);
    }

    /**
     * @param array<int, array{id: int|string, version: int|string}> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadVersionedNameData(array $rows): array
    {
        $row = count($rows) === 1 ? reset($rows) : null;
        $names = $row !== null
            ? $this->takeReadAhead($this->namesReadAhead, (int)$row['id'], (int)$row['version'])
            : null;
        if ($names !== null) {
            return $names;
        }

        $wanted = [];
        foreach ($rows as $row) {
            $wanted[(int)$row['id']][(int)$row['version']] = true;
        }

        return $this->loadNames($wanted);
    }

    /**
     * @param array<int, array<int, true>> $wanted by content id and version number
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadNames(array $wanted): array
    {
        $names = [];
        foreach ($this->storage->find(
            self::CONTENT_NAME_TABLE,
            ['contentobject_id' => ['in' => array_keys($wanted)]],
            ['contentobject_id' => 1, 'content_version' => 1, 'content_translation' => 1]
        ) as $name) {
            if (isset($wanted[$name['contentobject_id']][$name['content_version']])) {
                $names[] = $this->prefix(
                    'content_name_',
                    $name,
                    ['contentobject_id', 'content_version', 'name', 'content_translation']
                );
            }
        }

        return $names;
    }

    public function copyRelations(
        int $originalContentId,
        int $copiedContentId,
        ?int $versionNo = null
    ): void {
        $filter = ['from_contentobject_id' => $originalContentId]
            + ($versionNo ? ['from_contentobject_version' => $versionNo] : []);
        $relations = $this->takeReadAhead($this->relationsReadAhead, $originalContentId, $versionNo)
            ?? $this->storage->find(self::CONTENT_RELATION_TABLE, $filter, self::ORDER_OF_COPIED_RELATIONS);
        foreach ($relations as $relation) {
            $this->storage->insert(
                self::CONTENT_RELATION_TABLE,
                ['id' => null, 'from_contentobject_id' => $copiedContentId] + $relation
            );
        }
    }

    public function deleteTranslationFromContent(
        int $contentId,
        string $languageCode
    ): void {
        $languageId = $this->languageHandler->loadByLanguageCode($languageCode)->id;
        if (LanguageSet::isExtraId($languageId)) {
            // It has no bit in the masks
            $this->replaceInitialLanguage($contentId, $languageId);
            $this->deleteTranslationFromNames($contentId, $languageCode);

            return;
        }
        $this->inTransaction(function () use ($contentId, $languageCode, $languageId): void {
            $this->deleteTranslationFromVersions($contentId, $languageId);
            $this->deleteTranslationFromNames($contentId, $languageCode);

            $content = $this->storage->findOne(self::CONTENT_ITEM_TABLE, ['id' => $contentId]);
            $mask = ($content['language_mask'] ?? 0) & ~$languageId;
            $this->assertLanguageRemains($mask);
            $this->storage->update(
                self::CONTENT_ITEM_TABLE,
                ['id' => $contentId],
                ['language_mask' => $mask, 'modified' => time()]
            );
        });
    }

    public function deleteTranslatedFields(
        string $languageCode,
        int $contentId,
        ?int $versionNo = null
    ): void {
        $this->storage->delete(
            self::CONTENT_FIELD_TABLE,
            ['contentobject_id' => $contentId, 'language_code' => $languageCode]
                + ($versionNo === null ? [] : ['version' => $versionNo])
        );
    }

    public function deleteTranslationFromVersion(
        int $contentId,
        int $versionNo,
        string $languageCode
    ): void {
        $languageId = $this->languageHandler->loadByLanguageCode($languageCode)->id;
        if (LanguageSet::isExtraId($languageId)) {
            // It has no bit in the masks
            $this->replaceInitialLanguage($contentId, $languageId, $versionNo);
            $this->deleteTranslationFromNames($contentId, $languageCode, $versionNo);

            return;
        }
        $this->inTransaction(function () use ($contentId, $versionNo, $languageCode, $languageId): void {
            $this->deleteTranslationFromVersions($contentId, $languageId, $versionNo);
            $this->deleteTranslationFromNames($contentId, $languageCode, $versionNo);
        });
    }

    /**
     * Versions that have only this language stay as they are; it is an error when that is true for all of them.
     */
    private function deleteTranslationFromVersions(
        int $contentId,
        int $languageId,
        ?int $versionNo = null
    ): void {
        $content = $this->storage->findOne(self::CONTENT_ITEM_TABLE, ['id' => $contentId]);
        $filter = ['contentobject_id' => $contentId] + ($versionNo === null ? [] : ['version' => $versionNo]);
        $updates = [];
        foreach ($this->storage->find(self::CONTENT_VERSION_TABLE, $filter) as $version) {
            $mask = $version['language_mask'] & ~$languageId;
            if ($mask <= self::ALWAYS_AVAILABLE) {
                continue;
            }
            $values = ['language_mask' => $mask, 'modified' => time()];
            if ($content !== null && $version['initial_language_id'] === $languageId) {
                $values['initial_language_id'] = $content['initial_language_id'];
            }
            $updates[] = [['id' => $version['id']], $values];
        }
        $this->assertLanguageRemains($updates === [] ? 0 : PHP_INT_MAX);
        $this->storage->updateEach(self::CONTENT_VERSION_TABLE, $updates);
    }

    /**
     * Gives versions that were made for a language the main language instead. Imports of Exponential write the id of a
     * language without a bit there.
     */
    private function replaceInitialLanguage(
        int $contentId,
        int $languageId,
        ?int $versionNo = null
    ): void {
        $this->storage->update(
            self::CONTENT_VERSION_TABLE,
            ['contentobject_id' => $contentId, 'initial_language_id' => $languageId]
                + ($versionNo === null ? [] : ['version' => $versionNo]),
            ['initial_language_id' => $this->loadContentInfo($contentId)['initial_language_id']]
        );
    }

    private function deleteTranslationFromNames(
        int $contentId,
        string $languageCode,
        ?int $versionNo = null
    ): void {
        $this->storage->delete(
            self::CONTENT_NAME_TABLE,
            ['contentobject_id' => $contentId, 'real_translation' => $languageCode]
                + ($versionNo === null ? [] : ['content_version' => $versionNo])
        );
    }

    private function assertLanguageRemains(int $languageMask): void
    {
        if ($languageMask <= self::ALWAYS_AVAILABLE) {
            throw new BadStateException(
                '$languageCode',
                'The provided translation is the only translation in this version'
            );
        }
    }

    /**
     * @param callable(): void $call
     */
    private function inTransaction(callable $call): void
    {
        $connection = $this->storage->getConnection();
        $connection->beginTransaction();
        try {
            $call();
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function setAlwaysAvailable(
        string $table,
        array $filter,
        string $column,
        bool $isAlwaysAvailable
    ): void {
        $this->storage->updateBits(
            $table,
            $filter,
            $column,
            $isAlwaysAvailable ? 'or' : 'and',
            $isAlwaysAvailable ? self::ALWAYS_AVAILABLE : ~self::ALWAYS_AVAILABLE
        );
    }

    private function setVersionStatus(
        int $contentId,
        int $versionNo,
        int $status
    ): int {
        return $this->storage->update(
            self::CONTENT_VERSION_TABLE,
            ['contentobject_id' => $contentId, 'version' => $versionNo],
            ['status' => $status, 'modified' => time()]
        );
    }

    private function deleteOfContent(
        string $table,
        string $versionColumn,
        int $contentId,
        ?int $versionNo
    ): void {
        $this->storage->delete(
            $table,
            ['contentobject_id' => $contentId] + ($versionNo === null ? [] : [$versionColumn => $versionNo])
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getNewFieldValues(
        Content $content,
        Field $field,
        StorageFieldValue $value
    ): array {
        $contentInfo = $content->versionInfo->contentInfo;

        return [
            'contentobject_id' => $contentInfo->id,
            'content_type_field_definition_id' => $field->fieldDefinitionId,
            'data_type_string' => $field->type,
            'language_code' => $field->languageCode,
            'version' => $field->versionNo,
            'language_id' => $this->languageMaskGenerator->generateLanguageIndicator(
                $field->languageCode,
                $contentInfo->alwaysAvailable && $contentInfo->mainLanguageCode === $field->languageCode
            ),
        ] + $this->getFieldValues($value);
    }

    /**
     * @return array<string, mixed>
     */
    private function getFieldValues(StorageFieldValue $value): array
    {
        return [
            'data_float' => $value->dataFloat,
            'data_int' => $value->dataInt,
            'data_text' => $value->dataText,
            'sort_key_int' => $value->sortKeyInt,
            'sort_key_string' => mb_substr((string)$value->sortKeyString, 0, 255),
        ];
    }

    private function removeFromRelationList(
        int $contentId,
        string $xml
    ): string {
        $document = new DOMDocument('1.0', 'utf-8');
        $document->loadXML($xml);
        $expression = "//related-objects/relation-list/relation-item[@contentobject-id='{$contentId}']";
        $items = (new DOMXPath($document))->query($expression);
        if ($items === false) {
            throw new RuntimeException('Invalid XPath: ' . $expression);
        }
        foreach ($items as $item) {
            if ($item instanceof DOMElement && $item->parentNode !== null) {
                $item->parentNode->removeChild($item);
            }
        }

        return (string)$document->saveXML();
    }

    /**
     * Outside of a transaction nothing is read ahead: others could change it before it is used.
     */
    public function readAhead(array $versionNumbers): void
    {
        $this->announcedInTransaction = $this->storage->getConnection()->getTransactionNumber();
        $this->announced = $this->announcedInTransaction === null ? [] : $versionNumbers;
        $this->rowsReadAhead = $this->namesReadAhead = $this->relationsReadAhead = [];
        $this->versionNumbersReadAhead = [];
    }

    /**
     * Reads this item and those announced after it. What is left of the block before is dropped.
     */
    private function readNextBlock(int $firstContentId): void
    {
        $transaction = $this->announcedInTransaction;
        $position = array_search($firstContentId, array_keys($this->announced), true);
        $announced = array_slice($this->announced, (int)$position, null, true);
        $this->readAhead([]);
        if ($transaction === null || $transaction !== $this->storage->getConnection()->getTransactionNumber()) {
            return;
        }

        $block = $this->limitBlock(array_slice($announced, 0, max(1, $this->itemsReadAhead), true));
        $this->announcedInTransaction = $transaction;
        $this->announced = array_slice($announced, count($block), null, true);
        $this->versionNumbersReadAhead = $block;
        $this->rowsReadAhead = $this->namesReadAhead = $this->relationsReadAhead = array_fill_keys(
            array_keys($block),
            []
        );

        foreach ($this->loadWithFields(array_keys($block), $block, null) as $row) {
            $this->rowsReadAhead[$row['content_id']][] = $row;
        }
        $wanted = array_map(static fn (int $versionNo): array => [$versionNo => true], $block);
        foreach ($this->loadNames($wanted) as $name) {
            $this->namesReadAhead[$name['content_name_contentobject_id']][] = $name;
        }
        foreach ($this->storage->find(self::CONTENT_RELATION_TABLE, [
            'from_contentobject_id' => ['in' => array_keys($block)],
            'from_contentobject_version' => ['in' => array_values(array_unique($block))],
        ], self::ORDER_OF_COPIED_RELATIONS) as $relation) {
            $contentId = $relation['from_contentobject_id'];
            if ($relation['from_contentobject_version'] === $block[$contentId]) {
                $this->relationsReadAhead[$contentId][] = $relation;
            }
        }
    }

    /**
     * As many of the first items as fit into the limit, one at least. The sizes are known before the texts are read.
     *
     * @param array<int, int> $versionNumbers
     *
     * @return array<int, int>
     */
    private function limitBlock(array $versionNumbers): array
    {
        if (count($versionNumbers) < 2) {
            return $versionNumbers;
        }

        $sizes = $this->storage->findSizes(self::CONTENT_FIELD_TABLE, 'contentobject_id', [
            'contentobject_id' => ['in' => array_keys($versionNumbers)],
            'version' => ['in' => array_values(array_unique($versionNumbers))],
        ]);
        $number = $bytes = 0;
        foreach (array_keys($versionNumbers) as $contentId) {
            $bytes += $sizes[$contentId] ?? 0;
            if ($number > 0 && $bytes > $this->bytesReadAhead) {
                break;
            }
            ++$number;
        }

        return array_slice($versionNumbers, 0, $number, true);
    }

    /**
     * Each part is handed out once, and only in the transaction that has read it.
     *
     * @param array<int, array<int, array<string, mixed>>> $parts
     *
     * @return array<int, array<string, mixed>>|null null when it was not read ahead
     */
    private function takeReadAhead(
        array &$parts,
        int $contentId,
        ?int $versionNo
    ): ?array {
        if (
            $versionNo === null
            || !isset($parts[$contentId])
            || $this->versionNumbersReadAhead[$contentId] !== $versionNo
            || $this->announcedInTransaction !== $this->storage->getConnection()->getTransactionNumber()
        ) {
            return null;
        }
        $part = $parts[$contentId];
        unset($parts[$contentId]);

        return $part;
    }

    /**
     * One row per field, only of content that has fields in this version.
     *
     * @param int[] $contentIds
     * @param int|array<int, int>|null $versionNo one for all, one for each content id, or null for the current ones
     * @param string[]|null $translations
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadWithFields(
        array $contentIds,
        int | array | null $versionNo,
        ?array $translations
    ): array {
        return $this->storage->readAtOnce(
            fn (): array => $this->findWithFields($contentIds, $versionNo, $translations)
        );
    }

    /**
     * @param int[] $contentIds
     * @param int|array<int, int>|null $versionNo
     * @param string[]|null $translations
     *
     * @return array<int, array<string, mixed>>
     */
    private function findWithFields(
        array $contentIds,
        int | array | null $versionNo,
        ?array $translations
    ): array {
        $contents = [];
        foreach ($this->storage->find(self::CONTENT_ITEM_TABLE, ['id' => ['in' => $contentIds]], ['id' => 1]) as $row) {
            $contents[$row['id']] = $row;
        }
        if ($contents === []) {
            return [];
        }

        $wanted = match (true) {
            is_array($versionNo) => $versionNo,
            $versionNo !== null => array_fill_keys(array_keys($contents), $versionNo),
            default => array_column($contents, 'current_version', 'id'),
        };
        $isWanted = static fn (array $row): bool => $row['version'] === $wanted[$row['contentobject_id']];
        $versionNumbers = array_values(array_unique($wanted));
        $filter = ['contentobject_id' => ['in' => array_keys($contents)], 'version' => ['in' => $versionNumbers]];

        $fields = [];
        foreach ($this->storage->find(
            self::CONTENT_FIELD_TABLE,
            $filter + (empty($translations) ? [] : ['language_code' => ['in' => array_values($translations)]]),
            ['id' => 1]
        ) as $field) {
            if ($isWanted($field)) {
                $fields[$field['contentobject_id']][] = $this->prefix('content_field_', $field, self::FIELD_COLUMNS);
            }
        }
        $mainNodeIds = $this->loadMainNodeIds(array_keys($contents));

        $rows = [];
        foreach ($this->storage->find(self::CONTENT_VERSION_TABLE, $filter, ['contentobject_id' => 1]) as $version) {
            if (!$isWanted($version)) {
                continue;
            }
            $contentId = $version['contentobject_id'];
            $common = $this->prefix('content_', $contents[$contentId], self::CONTENT_COLUMNS)
                + $this->prefix('content_version_', $version, self::VERSION_COLUMNS)
                + ['content_tree_main_node_id' => $mainNodeIds[$contentId] ?? null];
            foreach ($fields[$contentId] ?? [] as $field) {
                $rows[] = $common + $field;
            }
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadInfos(array $filter): array
    {
        $contents = $this->storage->find(self::CONTENT_ITEM_TABLE, $filter, ['id' => 1]);
        $mainNodeIds = $this->loadMainNodeIds(array_column($contents, 'id'));

        return array_map(
            static fn (array $row): array => $row + ['content_tree_main_node_id' => $mainNodeIds[$row['id']] ?? null],
            $contents
        );
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, int> $order
     *
     * @return array<int, array<string, mixed>> versions whose content item exists
     */
    private function loadVersions(
        array $filter,
        array $order = ['id' => 1],
        int $limit = 0
    ): array {
        return $this->storage->readAtOnce(
            fn (): array => $this->findVersions($filter, $order, $limit)
        );
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, int> $order
     *
     * @return array<int, array<string, mixed>>
     */
    private function findVersions(
        array $filter,
        array $order,
        int $limit
    ): array {
        $versions = $this->storage->find(self::CONTENT_VERSION_TABLE, $filter, $order, 0, $limit);
        $contentIds = array_values(array_unique(array_column($versions, 'contentobject_id')));
        $contents = [];
        foreach ($this->loadInfos(['id' => ['in' => $contentIds]]) as $content) {
            $contents[$content['id']] = $this->prefix('content_', $content, self::CONTENT_COLUMNS)
                + ['content_tree_main_node_id' => $content['content_tree_main_node_id']];
        }

        $rows = [];
        foreach ($versions as $version) {
            if (isset($contents[$version['contentobject_id']])) {
                $rows[] = $contents[$version['contentobject_id']]
                    + $this->prefix('content_version_', $version, [...self::VERSION_COLUMNS, 'contentobject_id']);
            }
        }

        return $rows;
    }

    /**
     * @param int[] $contentIds
     *
     * @return array<int, int> main location by content
     */
    private function loadMainNodeIds(array $contentIds): array
    {
        $nodeIds = [];
        foreach ($this->storage->find(
            LocationGateway::CONTENT_TREE_TABLE,
            ['contentobject_id' => ['in' => $contentIds]]
        ) as $location) {
            if ($location['node_id'] === $location['main_node_id']) {
                $nodeIds[$location['contentobject_id']] = $location['main_node_id'];
            }
        }

        return $nodeIds;
    }

    /**
     * Relations to published content, the newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    private function findRelations(
        int $contentId,
        ?int $versionNo,
        ?int $relationType
    ): array {
        if ($versionNo === null) {
            $content = $this->storage->findOne(self::CONTENT_ITEM_TABLE, ['id' => $contentId]);
            if ($content === null) {
                return [];
            }
            $versionNo = $content['current_version'];
        }

        $relations = $this->storage->find(
            self::CONTENT_RELATION_TABLE,
            ['from_contentobject_id' => $contentId, 'from_contentobject_version' => $versionNo]
                + $this->getRelationTypeFilter($relationType),
            ['id' => -1]
        );
        $published = $this->loadPublishedVersionNumbers(array_column($relations, 'to_contentobject_id'));

        return array_values(array_filter(
            $relations,
            static fn (array $relation): bool => isset($published[$relation['to_contentobject_id']])
        ));
    }

    /**
     * Relations from the current version of published content, the newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    private function findReverseRelations(
        int $contentId,
        ?int $relationType
    ): array {
        $relations = $this->storage->find(
            self::CONTENT_RELATION_TABLE,
            ['to_contentobject_id' => $contentId] + $this->getRelationTypeFilter($relationType),
            ['id' => -1]
        );
        $published = $this->loadPublishedVersionNumbers(array_column($relations, 'from_contentobject_id'));

        return array_values(array_filter(
            $relations,
            static fn (array $relation): bool => $relation['from_contentobject_version']
                === ($published[$relation['from_contentobject_id']] ?? null)
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function getRelationTypeFilter(?int $relationType): array
    {
        return $relationType === null ? [] : ['relation_type' => ['bits' => $relationType]];
    }

    /**
     * @param int[] $contentIds
     *
     * @return array<int, int> number of the current version by content
     */
    private function loadPublishedVersionNumbers(array $contentIds): array
    {
        return array_column($this->storage->find(self::CONTENT_ITEM_TABLE, [
            'id' => ['in' => array_values(array_unique($contentIds))],
            'status' => ContentInfo::STATUS_PUBLISHED,
        ]), 'current_version', 'id');
    }

    /**
     * @param array<int, array<string, mixed>> $relations
     *
     * @return array<int, array<string, mixed>>
     */
    private function prefixRelations(array $relations): array
    {
        return array_map(
            fn (array $relation): array => $this->prefix('content_link_', $relation, self::RELATION_COLUMNS),
            $relations
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param string[] $columns
     *
     * @return array<string, mixed>
     */
    private function prefix(
        string $prefix,
        array $row,
        array $columns
    ): array {
        $values = [];
        foreach ($columns as $column) {
            $values[$prefix . $column] = $row[$column];
        }

        return $values;
    }
}
