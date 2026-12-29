<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\Opaque;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\GeneratedColumn;

/**
 * The rows of an Exponential data type in an SQL database.
 */
final class VersionTableStorage extends BaseVersionTableStorage
{
    private const string CONTENT_COLUMN = 'contentobject_id';

    /**
     * @param non-empty-string $table
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly string $table,
        private readonly string $fieldIdColumn,
        private readonly string $versionColumn
    ) {}

    /**
     * @param int[] $fieldIds
     */
    public function deleteFieldData(
        VersionInfo $versionInfo,
        array $fieldIds
    ): bool {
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

    protected function copyRows(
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
                implode(', ', array_map($this->quote(...), $columns)),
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
        $columns = [];
        foreach ($this->connection->createSchemaManager()->introspectTableColumnsByUnquotedName($this->table) as $column) {
            if (!GeneratedColumn::isGenerated($column)) {
                $columns[] = $column->getObjectName()->getIdentifier()->getValue();
            }
        }

        return $columns;
    }

    private function quote(string $identifier): string
    {
        return $this->connection->quoteSingleIdentifier($identifier);
    }
}
