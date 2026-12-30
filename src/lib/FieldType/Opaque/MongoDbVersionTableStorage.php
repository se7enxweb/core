<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\Opaque;

use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;

/**
 * The documents of an Exponential data type in MongoDB. The platform does not know their fields, so they are copied as
 * they are stored.
 */
final class MongoDbVersionTableStorage extends BaseVersionTableStorage
{
    private const string CONTENT_FIELD = 'contentobject_id';
    private const string ID_FIELD = 'id';

    /**
     * @param non-empty-string $collection
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly IdGenerator $idGenerator,
        private readonly string $collection,
        private readonly string $fieldIdField,
        private readonly string $versionField
    ) {}

    /**
     * @param int[] $fieldIds
     */
    public function deleteFieldData(
        VersionInfo $versionInfo,
        array $fieldIds
    ): bool {
        if ($fieldIds !== []) {
            $this->connection->delete($this->collection, [
                $this->fieldIdField => ['$in' => array_values(array_map('intval', $fieldIds))],
                $this->versionField => (int)$versionInfo->versionNo,
            ]);
        }

        return true;
    }

    protected function copyRows(
        VersionInfo $versionInfo,
        Field $field,
        int $sourceFieldId,
        int $sourceVersionNo
    ): void {
        $target = [
            $this->fieldIdField => (int)$field->id,
            $this->versionField => (int)$versionInfo->versionNo,
        ];
        if ($this->connection->findOne($this->collection, $target) !== null) {
            return;
        }

        $documents = $this->connection->find($this->collection, [
            $this->fieldIdField => $sourceFieldId,
            $this->versionField => $sourceVersionNo,
        ]);
        foreach ($documents as $i => $document) {
            $changes = $target;
            if (isset($document[self::CONTENT_FIELD])) {
                $changes[self::CONTENT_FIELD] = (int)$versionInfo->contentInfo->id;
            }
            if (isset($document[self::ID_FIELD])) {
                $changes[self::ID_FIELD] = $this->idGenerator->next($this->collection, self::ID_FIELD);
            }
            $documents[$i] = $changes + $document;
        }
        $this->connection->insertMany($this->collection, $documents);
    }
}
