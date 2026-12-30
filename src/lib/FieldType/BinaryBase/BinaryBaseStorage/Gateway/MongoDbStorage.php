<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\BinaryBase\BinaryBaseStorage\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Core\FieldType\BinaryBase\BinaryBaseStorage\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * @internal
 */
abstract class MongoDbStorage extends Gateway
{
    public function __construct(protected readonly Storage $storage) {}

    abstract protected function getStorageTable(): string;

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed> what the field type knows in addition to the file
     */
    abstract protected function getAdditionalData(array $row): array;

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    abstract protected function getAdditionalColumns(
        array $data,
        bool $isNew
    ): array;

    public function storeFileReference(
        VersionInfo $versionInfo,
        Field $field
    ): bool {
        $data = $field->value->externalData;
        $stored = $this->getFileReferenceData($field->id, $versionInfo->versionNo);
        if ($stored !== null && array_diff_assoc($stored, $data) === []) {
            return false;
        }

        $values = [
            'filename' => $this->removeMimeFromPath($data['id']),
            'mime_type' => $data['mimeType'],
            'original_filename' => $data['fileName'],
        ] + $this->getAdditionalColumns($data, $stored === null);
        if ($stored === null) {
            $this->storage->insert($this->getStorageTable(), [
                'contentobject_attribute_id' => $field->id,
                'version' => $versionInfo->versionNo,
            ] + $values);
        } else {
            $this->storage->update(
                $this->getStorageTable(),
                $this->getKey([$field->id], $versionInfo->versionNo),
                $values
            );
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getFileReferenceData(
        $fieldId,
        $versionNo
    ): ?array {
        $row = $this->storage->findOne($this->getStorageTable(), $this->getKey([$fieldId], $versionNo));

        return $row === null ? null : [
            'id' => $this->prependMimeToPath($row['filename'], $row['mime_type']),
            'mimeType' => $row['mime_type'],
            'fileName' => $row['original_filename'],
        ] + $this->getAdditionalData($row);
    }

    /**
     * @param array<int, int|string> $fieldIds
     */
    public function removeFileReferences(
        array $fieldIds,
        $versionNo
    ): void {
        if ($fieldIds !== []) {
            $this->storage->delete($this->getStorageTable(), $this->getKey($fieldIds, $versionNo));
        }
    }

    public function removeFileReference(
        $fieldId,
        $versionNo
    ): void {
        $this->removeFileReferences([$fieldId], $versionNo);
    }

    /**
     * @param array<int, int|string> $fieldIds
     *
     * @return string[]
     */
    public function getReferencedFiles(
        array $fieldIds,
        $versionNo
    ): array {
        if ($fieldIds === []) {
            return [];
        }

        return array_map(
            fn (array $row): string => $this->prependMimeToPath($row['filename'], $row['mime_type']),
            $this->storage->findColumns(
                $this->getStorageTable(),
                ['filename', 'mime_type'],
                $this->getKey($fieldIds, $versionNo)
            )
        );
    }

    /**
     * @param string[] $files
     *
     * @return array<string, int>
     */
    public function countFileReferences(array $files): array
    {
        if ($files === []) {
            return [];
        }

        $counts = [];
        foreach ($this->storage->findColumns(
            $this->getStorageTable(),
            ['filename', 'mime_type'],
            ['filename' => ['in' => array_values(array_map([$this, 'removeMimeFromPath'], $files))]]
        ) as $row) {
            $path = $this->prependMimeToPath($row['filename'], $row['mime_type']);
            $counts[$path] = ($counts[$path] ?? 0) + 1;
        }

        return $counts + array_fill_keys($files, 0);
    }

    /**
     * "application/abc.pdf" is stored as "abc.pdf".
     */
    private function removeMimeFromPath(?string $path): string
    {
        $path = (string)$path;

        return substr($path, (int)strpos($path, '/') + 1);
    }

    private function prependMimeToPath(
        string $path,
        string $mimeType
    ): string {
        return substr($mimeType, 0, (int)strpos($mimeType, '/')) . '/' . $path;
    }

    /**
     * @param array<int|string> $fieldIds
     *
     * @return array<string, mixed>
     */
    private function getKey(
        array $fieldIds,
        int | string $versionNo
    ): array {
        return ['contentobject_attribute_id' => ['in' => array_values($fieldIds)], 'version' => (int)$versionNo];
    }
}
