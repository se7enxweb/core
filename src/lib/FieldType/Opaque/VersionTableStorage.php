<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\Opaque;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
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
final class VersionTableStorage extends NullStorage implements ReferenceAwareExternalStorage
{
    private const CONTENT_COLUMN = 'contentobject_id';
    private const SOURCE_FIELD_ID = 'fieldId';
    private const SOURCE_VERSION = 'versionNo';

    private Connection $connection;

    private string $table;

    private string $fieldIdColumn;

    private string $versionColumn;

    public function __construct(
        Connection $connection,
        string $table,
        string $fieldIdColumn,
        string $versionColumn
    ) {
        $this->connection = $connection;
        $this->table = $table;
        $this->fieldIdColumn = $fieldIdColumn;
        $this->versionColumn = $versionColumn;
    }

    public function hasFieldData()
    {
        return true;
    }

    /**
     * Notes only where the rows are, for a copy of the content item: it is stored as new fields.
     *
     * @param array<mixed> $context
     */
    public function getFieldData(
        VersionInfo $versionInfo,
        Field $field,
        array $context
    ): void {
        $field->value->externalData = [
            self::SOURCE_FIELD_ID => (int)$field->id,
            self::SOURCE_VERSION => (int)$versionInfo->versionNo,
        ];
    }

    /**
     * @param array<mixed> $context
     */
    public function storeFieldData(
        VersionInfo $versionInfo,
        Field $field,
        array $context
    ) {
        $source = $field->value->externalData;
        if (is_array($source) && isset($source[self::SOURCE_FIELD_ID], $source[self::SOURCE_VERSION])) {
            $this->copyRows($versionInfo, $field, $source[self::SOURCE_FIELD_ID], $source[self::SOURCE_VERSION]);
        }

        return false;
    }

    /**
     * @param array<mixed> $context
     */
    public function copyLegacyField(
        VersionInfo $versionInfo,
        Field $field,
        Field $originalField,
        array $context
    ) {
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

    /**
     * @param int[] $fieldIds
     * @param array<mixed> $context
     */
    public function deleteFieldData(
        VersionInfo $versionInfo,
        array $fieldIds,
        array $context
    ) {
        if ($this->getColumns() === []) {
            return false;
        }

        foreach ($fieldIds as $fieldId) {
            $this->connection->delete($this->quote($this->table), [
                $this->quote($this->fieldIdColumn) => (int)$fieldId,
                $this->quote($this->versionColumn) => $versionInfo->versionNo,
            ]);
        }

        return true;
    }

    private function copyRows(
        VersionInfo $versionInfo,
        Field $field,
        int $sourceFieldId,
        int $sourceVersionNo
    ): void {
        $columns = $this->getColumns();
        if ($columns === [] || $this->hasRows((int)$field->id, (int)$versionInfo->versionNo)) {
            return;
        }

        // PostgreSQL takes a parameter in a list of selected columns for text
        $newValues = [
            $this->fieldIdColumn => (int)$field->id,
            $this->versionColumn => (int)$versionInfo->versionNo,
            self::CONTENT_COLUMN => (int)$versionInfo->contentInfo->id,
        ];
        $selected = [];
        foreach ($columns as $column) {
            $selected[] = $newValues[strtolower($column)] ?? $this->quote($column);
        }
        $table = $this->quote($this->table);

        $this->connection->executeStatement(
            sprintf(
                'INSERT INTO %s (%s) SELECT %s FROM %s WHERE %s = ? AND %s = ?',
                $table,
                implode(', ', array_map([$this, 'quote'], $columns)),
                implode(', ', $selected),
                $table,
                $this->quote($this->fieldIdColumn),
                $this->quote($this->versionColumn)
            ),
            [$sourceFieldId, $sourceVersionNo],
            [ParameterType::INTEGER, ParameterType::INTEGER]
        );
    }

    private function hasRows(
        int $fieldId,
        int $versionNo
    ): bool {
        return (int)$this->connection->fetchOne(
            sprintf(
                'SELECT COUNT(*) FROM %s WHERE %s = ? AND %s = ?',
                $this->quote($this->table),
                $this->quote($this->fieldIdColumn),
                $this->quote($this->versionColumn)
            ),
            [$fieldId, $versionNo]
        ) > 0;
    }

    /**
     * The columns to copy, all but a generated ID. None when the extension of the data type is not installed.
     *
     * @return list<string>
     */
    private function getColumns(): array
    {
        $schemaManager = $this->connection->getSchemaManager();
        if (!$schemaManager->tablesExist([$this->table])) {
            return [];
        }

        $columns = [];
        foreach ($schemaManager->listTableColumns($this->table) as $column) {
            if (!$column->getAutoincrement()) {
                $columns[] = $column->getName();
            }
        }

        return $columns;
    }

    private function quote(string $identifier): string
    {
        return $this->connection->quoteIdentifier($identifier);
    }
}
