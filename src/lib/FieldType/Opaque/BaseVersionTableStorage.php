<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\Opaque;

use Ibexa\Contracts\Core\FieldType\ReferenceAwareExternalStorage;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Core\FieldType\NullStorage;

/**
 * Keeps the rows an Exponential data type has in a table of its own, one or more per field and version.
 *
 * Exponential copies them when it creates a version, and shows an empty field when they are missing. The rows are
 * copied in the database only: they are never read into a value.
 */
abstract class BaseVersionTableStorage extends NullStorage implements ReferenceAwareExternalStorage
{
    private const string SOURCE_FIELD_ID = 'fieldId';
    private const string SOURCE_VERSION = 'versionNo';

    /**
     * Does nothing when the field has rows in this version already, or when the data type has no table.
     */
    abstract protected function copyRows(
        VersionInfo $versionInfo,
        Field $field,
        int $sourceFieldId,
        int $sourceVersionNo
    ): void;

    public function hasFieldData(): bool
    {
        return true;
    }

    /**
     * Notes only where the rows are, for a copy of the content item: it is stored as new fields.
     */
    public function getFieldData(
        VersionInfo $versionInfo,
        Field $field
    ): void {
        $field->value->externalData = [
            self::SOURCE_FIELD_ID => (int)$field->id,
            self::SOURCE_VERSION => (int)$versionInfo->versionNo,
        ];
    }

    public function storeFieldData(
        VersionInfo $versionInfo,
        Field $field
    ): bool {
        $source = $field->value->externalData;
        if (is_array($source) && isset($source[self::SOURCE_FIELD_ID], $source[self::SOURCE_VERSION])) {
            $this->copyRows($versionInfo, $field, $source[self::SOURCE_FIELD_ID], $source[self::SOURCE_VERSION]);
        }

        return false;
    }

    public function copyLegacyField(
        VersionInfo $versionInfo,
        Field $field,
        Field $originalField
    ): bool {
        $this->copyRows($versionInfo, $field, (int)$originalField->id, (int)$originalField->versionNo);

        return false;
    }

    public function referenceLegacyField(
        VersionInfo $versionInfo,
        Field $field,
        Field $originalField
    ): ?bool {
        $this->copyRows($versionInfo, $field, (int)$originalField->id, (int)$originalField->versionNo);

        return false;
    }
}
