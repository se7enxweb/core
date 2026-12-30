<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\Image\ImageStorage\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Core\FieldType\Image\ImageStorage\Gateway;
use Ibexa\Core\IO\UrlRedecoratorInterface;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * @internal
 */
final class MongoDbStorage extends Gateway
{
    use FilesInXml;

    private const string FILES = DoctrineStorage::IMAGE_FILE_TABLE;
    private const string FIELDS = ContentGateway::CONTENT_FIELD_TABLE;

    public function __construct(
        private readonly UrlRedecoratorInterface $redecorator,
        private readonly Storage $storage
    ) {}

    public function getNodePathString(VersionInfo $versionInfo): string
    {
        return (string)($this->storage->findColumn(LocationGateway::CONTENT_TREE_TABLE, 'path_identification_string', [
            'contentobject_id' => $versionInfo->contentInfo->id,
            'contentobject_version' => $versionInfo->versionNo,
            'node_id' => ['sameAs' => 'main_node_id'],
        ])[0] ?? '');
    }

    public function storeImageReference(
        string $uri,
        mixed $fieldId
    ): void {
        $this->storage->insert(self::FILES, [
            'contentobject_attribute_id' => $fieldId,
            'filepath' => $this->getPath($uri),
        ]);
    }

    /**
     * @param int[] $fieldIds
     *
     * @return array<int, string|null>
     */
    public function getXmlForImages(
        int $versionNo,
        array $fieldIds
    ): array {
        return array_column($this->storage->findColumns(
            self::FIELDS,
            ['id', 'data_text'],
            ['version' => $versionNo, 'id' => ['in' => array_values($fieldIds)]]
        ), 'data_text', 'id');
    }

    /**
     * @return array<int, array{version: int, data_text: string|null}>
     */
    public function getAllVersionsImageXmlForFieldId(int $fieldId): array
    {
        /** @var array<int, array{version: int, data_text: string|null}> $rows */
        $rows = $this->storage->findColumns(self::FIELDS, ['version', 'data_text'], ['id' => $fieldId]);

        return $rows;
    }

    public function removeImageReferences(
        string $uri,
        int $versionNo,
        mixed $fieldId
    ): void {
        // Another version can still show the same file. Content is stored or deleted in the same transaction
        $files = ['contentobject_attribute_id' => (int)$fieldId];
        if ($this->storage->findOne(self::FILES, $files) === null) {
            return;
        }
        foreach ($this->storage->findColumn(
            self::FIELDS,
            'data_text',
            ['id' => (int)$fieldId, 'version' => ['not' => $versionNo]]
        ) as $xml) {
            if (($this->extractFilesFromXml($xml)['original'] ?? null) === $uri) {
                return;
            }
        }
        $this->storage->delete(self::FILES, $files + ['filepath' => ['prefix' => $this->getPath($uri)]]);
    }

    public function countImageReferences(string $uri): int
    {
        return $this->storage->count(self::FILES, ['filepath' => $this->getPath($uri)]);
    }

    public function isImageReferenced(string $uri): bool
    {
        return $this->storage->findOne(self::FILES, ['filepath' => $this->getPath($uri)]) !== null;
    }

    public function countDistinctImagesData(): int
    {
        return $this->storage->count(self::FILES);
    }

    /**
     * @return array<int, array{contentobject_attribute_id: int, filepath: string}>
     */
    public function getImagesData(
        int $offset,
        int $limit
    ): array {
        // The same file can be there twice for a field; it is listed once
        $collection = $this->storage->getCollection(self::FILES);
        $rows = $this->storage->getConnection()->aggregate($collection, [
            ['$group' => ['_id' => ['id' => '$contentobject_attribute_id', 'path' => '$filepath']]],
            ['$sort' => ['_id.id' => 1, '_id.path' => 1]],
            ['$skip' => $offset],
            ['$limit' => $limit],
            ['$project' => ['_id' => 0, 'contentobject_attribute_id' => '$_id.id', 'filepath' => '$_id.path']],
        ], ['allowDiskUse' => true]);

        return array_map(static fn (array $row): array => [
            'contentobject_attribute_id' => (int)$row['contentobject_attribute_id'],
            'filepath' => (string)$row['filepath'],
        ], $rows);
    }

    public function updateImageData(
        int $fieldId,
        int $versionNo,
        string $xml
    ): void {
        $this->storage->update(self::FIELDS, ['id' => $fieldId, 'version' => $versionNo], ['data_text' => $xml]);
    }

    public function updateImagePath(
        int $fieldId,
        string $oldPath,
        string $newPath
    ): void {
        $this->storage->update(
            self::FILES,
            ['contentobject_attribute_id' => $fieldId, 'filepath' => $oldPath],
            ['filepath' => $newPath]
        );
    }

    public function hasImageReference(
        string $uri,
        int $fieldId
    ): bool {
        $filter = ['contentobject_attribute_id' => $fieldId, 'filepath' => $this->getPath($uri)];

        return $this->storage->findOne(self::FILES, $filter) !== null;
    }

    /**
     * The path is stored without a slash at the beginning.
     */
    private function getPath(string $uri): string
    {
        return $this->redecorator->redecorateFromSource($uri);
    }
}
