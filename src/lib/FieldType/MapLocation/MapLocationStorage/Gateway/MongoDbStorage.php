<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\MapLocation\MapLocationStorage\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Core\FieldType\MapLocation\MapLocationStorage\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * @internal
 */
final class MongoDbStorage extends Gateway
{
    private const string LOCATIONS = DoctrineStorage::MAP_LOCATION_TABLE;

    public function __construct(private readonly Storage $storage) {}

    public function storeFieldData(
        VersionInfo $versionInfo,
        Field $field
    ): bool {
        $data = $field->value->externalData;
        if ($data === null) {
            $this->deleteFieldData($versionInfo, [$field->id]);
            $field->value->data = ['sortKey' => null, 'hasData' => false];

            return false;
        }

        $key = [
            'contentobject_attribute_id' => (int)$field->id,
            'contentobject_version' => $versionInfo->versionNo,
        ];
        $values = [
            'latitude' => $data['latitude'],
            'longitude' => $data['longitude'],
            'address' => $data['address'],
        ];
        if ($this->storage->update(self::LOCATIONS, $key, $values) === 0) {
            $this->storage->insert(self::LOCATIONS, $key + $values);
        }
        $field->value->data = ['sortKey' => $data['address'], 'hasData' => true];

        return true;
    }

    public function getFieldData(
        VersionInfo $versionInfo,
        Field $field
    ): void {
        $field->value->externalData = $this->storage->findColumns(
            self::LOCATIONS,
            ['latitude', 'longitude', 'address'],
            [
                'contentobject_attribute_id' => (int)$field->id,
                'contentobject_version' => $versionInfo->versionNo,
            ]
        )[0] ?? null;
    }

    /**
     * @param array<int, int|string> $fieldIds
     */
    public function deleteFieldData(
        VersionInfo $versionInfo,
        array $fieldIds
    ): void {
        if ($fieldIds !== []) {
            $this->storage->delete(self::LOCATIONS, [
                'contentobject_attribute_id' => ['in' => array_values($fieldIds)],
                'contentobject_version' => $versionInfo->versionNo,
            ]);
        }
    }
}
