<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter;

use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\Type\FieldDefinition;
use Ibexa\Core\FieldType\FieldSettings;
use Ibexa\Core\FieldType\Opaque\Type;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldDefinition;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldValue;

/**
 * Carries the database columns of a field and of a field definition through the platform unchanged, see {@see Type}.
 */
final class OpaqueConverter implements Converter
{
    private const array VALUE_PROPERTIES = ['dataFloat', 'dataInt', 'dataText', 'sortKeyInt', 'sortKeyString'];

    private const array DEFINITION_PROPERTIES = [
        'dataFloat1',
        'dataFloat2',
        'dataFloat3',
        'dataFloat4',
        'dataInt1',
        'dataInt2',
        'dataInt3',
        'dataInt4',
        'dataText1',
        'dataText2',
        'dataText3',
        'dataText4',
        'dataText5',
        'serializedDataText',
    ];

    public function toStorageValue(
        FieldValue $value,
        StorageFieldValue $storageFieldValue
    ): void {
        if (!is_array($value->data)) {
            return;
        }

        foreach (self::VALUE_PROPERTIES as $property) {
            if (array_key_exists($property, $value->data)) {
                $storageFieldValue->$property = $value->data[$property];
            }
        }
    }

    public function toFieldValue(
        StorageFieldValue $value,
        FieldValue $fieldValue
    ): void {
        $fieldValue->data = [];
        foreach (self::VALUE_PROPERTIES as $property) {
            $fieldValue->data[$property] = $value->$property;
        }
    }

    public function toStorageFieldDefinition(
        FieldDefinition $fieldDef,
        StorageFieldDefinition $storageDef
    ): void {
        $settings = $fieldDef->fieldTypeConstraints->fieldSettings ?? [];
        foreach (self::DEFINITION_PROPERTIES as $property) {
            if (isset($settings[$property])) {
                $storageDef->$property = $settings[$property];
            }
        }
    }

    public function toFieldDefinition(
        StorageFieldDefinition $storageDef,
        FieldDefinition $fieldDef
    ): void {
        $settings = [];
        foreach (self::DEFINITION_PROPERTIES as $property) {
            $settings[$property] = $storageDef->$property;
        }
        $fieldDef->fieldTypeConstraints->fieldSettings = new FieldSettings($settings);
    }

    public function getIndexColumn(): bool
    {
        return false;
    }
}
