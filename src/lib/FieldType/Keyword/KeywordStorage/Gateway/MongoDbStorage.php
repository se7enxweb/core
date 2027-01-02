<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\Keyword\KeywordStorage\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Core\FieldType\Keyword\KeywordStorage\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway as ContentTypeGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use RuntimeException;

/**
 * What is stored or deleted here is part of the transaction that stores or deletes the content, so the reads before a
 * change need no readAtOnce().
 *
 * @internal
 */
final class MongoDbStorage extends Gateway
{
    private const string KEYWORDS = DoctrineStorage::KEYWORD_TABLE;
    private const string LINKS = DoctrineStorage::KEYWORD_ATTRIBUTE_LINK_TABLE;

    /**
     * Version number of the links written by the Exponential kernel sharing the database: it keeps one list of
     * keywords for all versions of a field and does not store the version.
     */
    private const int ALL_VERSIONS = 0;

    public function __construct(private readonly Storage $storage) {}

    /**
     * @param int $contentTypeId
     */
    public function storeFieldData(
        Field $field,
        $contentTypeId
    ): void {
        $keywords = array_values(array_unique(array_map('strval', $field->value->externalData ?? [])));
        if ($keywords === []) {
            if ($this->assignSharedKeywordsToOtherVersions((int)$field->id, (int)$field->versionNo)) {
                $this->deleteUnusedKeywords($this->deleteLinks((int)$field->id, self::ALL_VERSIONS));
            }
            $this->deleteFieldData((int)$field->id, (int)$field->versionNo);

            return;
        }

        $this->assignSharedKeywordsToOtherVersions((int)$field->id, (int)$field->versionNo);

        $ids = array_column($this->storage->findColumns(
            self::KEYWORDS,
            ['id', 'keyword'],
            ['keyword' => ['in' => $keywords], 'class_id' => (int)$contentTypeId]
        ), 'id', 'keyword');
        $links = [];
        foreach ($keywords as $keyword) {
            $links[] = [
                'keyword_id' => $ids[$keyword]
                    ?? $this->storage->insert(self::KEYWORDS, ['class_id' => $contentTypeId, 'keyword' => $keyword]),
                'objectattribute_id' => $field->id,
                'version' => $field->versionNo,
            ];
        }
        $oldIds = $this->deleteLinks((int)$field->id, (int)$field->versionNo);
        $this->storage->insertAll(self::LINKS, $links);
        $this->deleteUnusedKeywords($oldIds);
    }

    public function getFieldData(Field $field): void
    {
        $field->value->externalData = $this->storage->readAtOnce(function () use ($field): array {
            $ids = $this->findAssignedKeywordIds((int)$field->id, (int)$field->versionNo);

            return $ids === [] ? [] : array_column(
                $this->storage->findColumns(self::KEYWORDS, ['keyword'], ['id' => ['ids' => $ids]], ['id' => 1]),
                'keyword'
            );
        });
    }

    public function getContentTypeId(Field $field): int
    {
        $ids = $this->storage->findColumn(
            ContentTypeGateway::FIELD_DEFINITION_TABLE,
            'content_type_id',
            ['id' => $field->fieldDefinitionId]
        );

        return $ids[0] ?? throw new RuntimeException(sprintf(
            'Content type ID cannot be retrieved based on the Field definition ID "%s"',
            $field->fieldDefinitionId
        ));
    }

    /**
     * @param int $fieldId
     * @param int $versionNo
     */
    public function deleteFieldData(
        $fieldId,
        $versionNo
    ): void {
        $ids = $this->deleteLinks((int)$fieldId, (int)$versionNo);
        if ($this->findOtherVersions((int)$fieldId, (int)$versionNo) === []) {
            array_push($ids, ...$this->deleteLinks((int)$fieldId, self::ALL_VERSIONS));
        }
        $this->deleteUnusedKeywords($ids);
    }

    /**
     * A version without links of its own has all keywords linked to the field if Exponential linked any of them.
     *
     * @return int[]
     */
    private function findAssignedKeywordIds(
        int $fieldId,
        int $versionNo
    ): array {
        $ids = $this->findKeywordIds($fieldId, $versionNo);
        if ($ids !== [] || $this->findKeywordIds($fieldId, self::ALL_VERSIONS) === []) {
            return $ids;
        }

        return array_values(array_unique(
            $this->storage->findColumn(self::LINKS, 'keyword_id', ['objectattribute_id' => $fieldId])
        ));
    }

    /**
     * Gives each version but the given one links of its own to the keywords it has, as long as it has them only from
     * links for all versions. Otherwise it would also show the keywords the given version gets.
     *
     * The links for all versions stay: an Exponential that knows no keywords of single versions needs them for the
     * versions it makes.
     *
     * @return bool whether there are links for all versions
     */
    private function assignSharedKeywordsToOtherVersions(
        int $fieldId,
        int $versionNo
    ): bool {
        if ($this->findKeywordIds($fieldId, self::ALL_VERSIONS) === []) {
            return false;
        }

        $filter = ['objectattribute_id' => $fieldId];
        $ids = array_unique($this->storage->findColumn(self::LINKS, 'keyword_id', $filter));
        $linkedVersions = $this->storage->findColumn(self::LINKS, 'version', $filter);
        $unlinkedVersions = array_diff($this->findOtherVersions($fieldId, $versionNo), $linkedVersions);
        // The order is that of the ids the links get, as on SQL databases
        sort($ids);
        sort($unlinkedVersions);
        $links = [];
        foreach ($unlinkedVersions as $otherVersionNo) {
            foreach ($ids as $id) {
                $links[] = ['keyword_id' => $id, 'objectattribute_id' => $fieldId, 'version' => $otherVersionNo];
            }
        }
        $this->storage->insertAll(self::LINKS, $links);

        return true;
    }

    /**
     * @return int[]
     */
    private function findOtherVersions(
        int $fieldId,
        int $versionNo
    ): array {
        return array_values(array_unique($this->storage->findColumn(
            ContentGateway::CONTENT_FIELD_TABLE,
            'version',
            ['id' => $fieldId, 'version' => ['not' => $versionNo]]
        )));
    }

    /**
     * @return int[]
     */
    private function findKeywordIds(
        int $fieldId,
        int $versionNo
    ): array {
        return $this->storage->findColumn(
            self::LINKS,
            'keyword_id',
            ['objectattribute_id' => $fieldId, 'version' => $versionNo]
        );
    }

    /**
     * @return int[] ids of the keywords that were linked
     */
    private function deleteLinks(
        int $fieldId,
        int $versionNo
    ): array {
        $ids = $this->findKeywordIds($fieldId, $versionNo);
        if ($ids !== []) {
            $this->storage->delete(self::LINKS, ['objectattribute_id' => $fieldId, 'version' => $versionNo]);
        }

        return $ids;
    }

    /**
     * Only keywords that just lost a link can have become unused, so the others are not looked at.
     *
     * @param int[] $ids
     */
    private function deleteUnusedKeywords(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $usedIds = $this->storage->findColumn(self::LINKS, 'keyword_id', ['keyword_id' => ['ids' => $ids]]);
        $unusedIds = array_values(array_diff($ids, $usedIds));
        if ($unusedIds !== []) {
            $this->storage->delete(self::KEYWORDS, ['id' => ['ids' => $unusedIds]]);
        }
    }
}
