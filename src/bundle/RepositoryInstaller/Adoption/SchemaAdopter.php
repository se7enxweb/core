<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Adoption;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DBALException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSqlPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\DoctrineSchema\Database\DbPlatform\SqliteDbPlatform;

/**
 * Completes the schema of a database the Exponential kernel created, so that the platform and that kernel can use it
 * together.
 *
 * The target is the schema the installer creates ({@see SchemaBuilderInterface}: the core tables and those of every
 * installed package). Only what is missing is added; nothing that exists is dropped, renamed, altered or written to.
 */
final class SchemaAdopter
{
    private const INTEGER_SIZES = [
        Types::BOOLEAN => 1,
        Types::SMALLINT => 2,
        Types::INTEGER => 3,
        Types::BIGINT => 4,
    ];

    private const TEXT_TYPES = [Types::STRING, Types::TEXT, Types::JSON, 'json_array', Types::ASCII_STRING];

    private const NUMBER_TYPES = [Types::FLOAT, Types::DECIMAL];

    /** The length of a string column without one of its own */
    private const DEFAULT_STRING_LENGTH = 255;

    /** The migrations of version 5.0 rename these indexes, so one that does the same job is not enough */
    private const REQUIRED_INDEXES = ['ezcontentobject_attribute_co_id_ver'];

    /** Why a foreign key is not added. Exponential deletes the bookmarks of a location or a user itself */
    private const FOREIGN_KEY_REASONS = [
        'ezcontentbrowsebookmark_location_fk' => 'Exponential bookmarks its system pages without a location',
        'ezcontentbrowsebookmark_user_fk' => 'Exponential deletes the bookmarks of a user itself',
    ];

    private Connection $connection;

    private SchemaBuilderInterface $schemaBuilder;

    public function __construct(
        Connection $connection,
        SchemaBuilderInterface $schemaBuilder
    ) {
        $this->connection = $connection;
        $this->schemaBuilder = $schemaBuilder;
    }

    public function plan(): AdoptionPlan
    {
        ForeignColumnTypes::register($this->connection);
        $schemaManager = $this->connection->getSchemaManager();
        $existingTables = [];
        foreach ($schemaManager->listTableNames() as $name) {
            $existingTables[strtolower(trim($name, '"`'))] = $name;
        }

        $plan = new AdoptionPlan();
        foreach ($this->schemaBuilder->buildSchema()->getTables() as $table) {
            $existingName = $existingTables[strtolower($table->getName())] ?? null;
            if ($existingName === null) {
                $plan->addTable($table);

                continue;
            }

            $existingTable = $schemaManager->listTableDetails($existingName);
            $this->compareTable($plan, $table, $existingTable);
            $this->compareForeignKeys($plan, $table, $existingTable);
        }

        return $plan;
    }

    /**
     * The statements that add what the plan lists: tables first, then columns, then the indexes on them.
     *
     * @return list<string>
     *
     * @throws DBALException
     */
    public function getSql(AdoptionPlan $plan): array
    {
        $platform = $this->getPlatform();
        $foreignKeys = [];
        $statements = [];
        foreach ($plan->getTables() as $table) {
            if ($platform instanceof SqlitePlatform) {
                // SQLite only knows foreign keys that are part of CREATE TABLE
                $sql = $platform->getCreateTableSQL(
                    $table,
                    AbstractPlatform::CREATE_INDEXES | AbstractPlatform::CREATE_FOREIGNKEYS
                );
            } else {
                $sql = $platform->getCreateTableSQL($table);
                foreach ($table->getForeignKeys() as $foreignKey) {
                    $foreignKeys[] = $platform->getCreateForeignKeySQL($foreignKey, $table);
                }
            }
            array_push($statements, ...array_values($sql));
        }

        foreach ($plan->getColumns() as ['table' => $table, 'column' => $column]) {
            $definition = $column->toArray();
            // MySQL and MariaDB take the character set of the table; one of its own could differ from the other columns
            unset($definition['charset'], $definition['collation']);
            $statements[] = sprintf(
                'ALTER TABLE %s ADD %s',
                $table->getQuotedName($platform),
                $platform->getColumnDeclarationSQL($column->getQuotedName($platform), $definition)
            );
        }

        foreach ($plan->getIndexes() as ['table' => $table, 'index' => $index]) {
            $statements[] = $platform->getCreateIndexSQL($index, $table);
        }

        return array_merge($statements, $foreignKeys);
    }

    /**
     * MySQL and MariaDB commit every statement that changes a table on their own. A run that stops there half way is
     * completed by the next one, which only adds what is still missing.
     */
    public function apply(AdoptionPlan $plan): void
    {
        $statements = $this->getSql($plan);
        $platform = $this->connection->getDatabasePlatform();
        if (!$platform instanceof SqlitePlatform && !$platform instanceof PostgreSqlPlatform) {
            $this->execute($statements);

            return;
        }

        $this->connection->transactional(function () use ($statements): void {
            $this->execute($statements);
        });
    }

    /**
     * @param list<string> $statements
     */
    private function execute(array $statements): void
    {
        foreach ($statements as $statement) {
            $this->connection->executeStatement($statement);
        }
    }

    private function getPlatform(): AbstractPlatform
    {
        $platform = $this->connection->getDatabasePlatform();
        // As the installer does: no AUTOINCREMENT on composite keys, foreign keys as part of CREATE TABLE
        if ($platform instanceof SqlitePlatform && !$platform instanceof SqliteDbPlatform) {
            return new SqliteDbPlatform();
        }

        return $platform;
    }

    private function compareTable(
        AdoptionPlan $plan,
        Table $table,
        Table $existingTable
    ): void {
        $existingColumns = $this->getColumnsByName($existingTable);
        $columns = $this->getColumnsByName($table);
        if ($this->isWithoutGeneratedKey($table)) {
            foreach ($columns as $column) {
                $column->setAutoincrement(false);
            }
        }

        foreach ($columns as $name => $column) {
            if (!isset($existingColumns[$name])) {
                $this->planColumn($plan, $table, $column);

                continue;
            }

            foreach ($this->getProblems($table, $column, $existingColumns[$name]) as $problem) {
                $plan->addDifference($table->getName(), $column->getName(), $problem);
            }
        }

        foreach ($existingColumns as $name => $existingColumn) {
            if (
                !isset($columns[$name])
                && $existingColumn->getNotnull()
                && $existingColumn->getDefault() === null
                && !$existingColumn->getAutoincrement()
            ) {
                $plan->addDifference(
                    $table->getName(),
                    $existingColumn->getName(),
                    'unknown to the platform, NOT NULL and without a default: the platform cannot add rows'
                );
            }
        }

        $this->compareIndexes($plan, $table, $existingTable);
    }

    /**
     * SQLite generates no number for a column of a composite key, in a new installation either (see
     * {@see SqliteDbPlatform}); the platform assigns it there.
     */
    private function isWithoutGeneratedKey(Table $table): bool
    {
        return $this->connection->getDatabasePlatform() instanceof SqlitePlatform
            && count($this->getIndexColumns($table->getPrimaryKey())) > 1;
    }

    private function planColumn(
        AdoptionPlan $plan,
        Table $table,
        Column $column
    ): void {
        // The Exponential kernel does not know the new column, so its INSERT statements leave it out
        if ($column->getAutoincrement() || ($column->getNotnull() && $column->getDefault() === null)) {
            $plan->addDifference(
                $table->getName(),
                $column->getName(),
                'missing, and not added: NOT NULL without a default would make the Exponential kernel fail to add rows'
            );

            return;
        }

        $plan->addColumn($table, $column);
    }

    private function compareIndexes(
        AdoptionPlan $plan,
        Table $table,
        Table $existingTable
    ): void {
        if ($table->hasPrimaryKey()) {
            $columns = $this->getIndexColumns($table->getPrimaryKey());
            $existingColumns = $existingTable->hasPrimaryKey()
                ? $this->getIndexColumns($existingTable->getPrimaryKey())
                : [];
            if ($columns !== $existingColumns) {
                $plan->addDifference($table->getName(), 'primary key', sprintf(
                    'is (%s), expected (%s)',
                    implode(', ', $existingColumns),
                    implode(', ', $columns)
                ));
            }
        }

        foreach ($table->getIndexes() as $index) {
            if ($index->isPrimary()) {
                continue;
            }
            $isRequired = in_array($index->getName(), self::REQUIRED_INDEXES, true)
                && !$existingTable->hasIndex($index->getName());
            if (!$isRequired && $this->isCovered($index, $existingTable)) {
                continue;
            }
            if ($index->isUnique()) {
                // Duplicates in the existing rows would make it fail, and the Exponential kernel does not expect it
                $plan->addDifference($table->getName(), $index->getName(), sprintf(
                    'missing unique index on (%s), not added',
                    implode(', ', $this->getIndexColumns($index))
                ));

                continue;
            }
            if ($existingTable->hasIndex($index->getName())) {
                $plan->addDifference($table->getName(), $index->getName(), sprintf(
                    'index is on (%s), expected (%s)',
                    implode(', ', $this->getIndexColumns($existingTable->getIndex($index->getName()))),
                    implode(', ', $this->getIndexColumns($index))
                ));

                continue;
            }

            $plan->addIndex($table, $index);
        }
    }

    /**
     * Foreign keys are never added to a table of Exponential: they would forbid rows that are valid there.
     */
    private function compareForeignKeys(
        AdoptionPlan $plan,
        Table $table,
        Table $existingTable
    ): void {
        foreach ($table->getForeignKeys() as $foreignKey) {
            if ($this->hasForeignKey($foreignKey, $existingTable)) {
                continue;
            }

            $reason = self::FOREIGN_KEY_REASONS[$foreignKey->getName()] ?? null;
            $plan->addDifference(
                $table->getName(),
                $foreignKey->getName(),
                'missing foreign key, not added' . ($reason === null ? '' : ': ' . $reason)
            );
        }
    }

    /**
     * A foreign key under another name does the same job.
     */
    private function hasForeignKey(
        ForeignKeyConstraint $foreignKey,
        Table $existingTable
    ): bool {
        foreach ($existingTable->getForeignKeys() as $existingForeignKey) {
            if (
                strcasecmp($existingForeignKey->getForeignTableName(), $foreignKey->getForeignTableName()) === 0
                && $existingForeignKey->getUnquotedLocalColumns() === $foreignKey->getUnquotedLocalColumns()
                && $existingForeignKey->getUnquotedForeignColumns() === $foreignKey->getUnquotedForeignColumns()
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * An index under another name, or a longer one that starts with the same columns, does the same job.
     */
    private function isCovered(
        Index $index,
        Table $existingTable
    ): bool {
        $columns = $this->getIndexColumns($index);
        foreach ($existingTable->getIndexes() as $existingIndex) {
            $existingColumns = $this->getIndexColumns($existingIndex);
            if ($index->isUnique()) {
                if ($existingIndex->isUnique() && $existingColumns === $columns) {
                    return true;
                }

                continue;
            }
            if (array_slice($existingColumns, 0, count($columns)) === $columns) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function getProblems(
        Table $table,
        Column $column,
        Column $existingColumn
    ): array {
        $type = $column->getType()->getName();
        $existingType = $existingColumn->getType()->getName();
        $problems = [];

        if ($this->getFamily($type) !== $this->getFamily($existingType)) {
            $problems[] = sprintf('is %s, expected %s', $existingType, $type);
        } elseif (isset(self::INTEGER_SIZES[$type], self::INTEGER_SIZES[$existingType])) {
            if (
                self::INTEGER_SIZES[$existingType] < self::INTEGER_SIZES[$type]
                && !$this->connection->getDatabasePlatform() instanceof SqlitePlatform
            ) {
                $problems[] = sprintf('is %s, which holds smaller numbers than %s', $existingType, $type);
            }
        } elseif (
            $existingType === Types::STRING
            && !$this->connection->getDatabasePlatform() instanceof SqlitePlatform
        ) {
            $length = $type === Types::STRING ? $this->getLength($column) : null;
            if ($length === null || $this->getLength($existingColumn) < $length) {
                $problems[] = sprintf(
                    'holds %d characters, expected %s',
                    $this->getLength($existingColumn),
                    $length ?? $type
                );
            }
        }

        if (!$column->getNotnull() && $existingColumn->getNotnull()) {
            $problems[] = 'is NOT NULL, expected to accept NULL';
        }
        if ($column->getAutoincrement() && !$existingColumn->getAutoincrement()) {
            $sequence = $this->getSequence($existingColumn);
            $expectedSequence = sprintf('%s_%s_seq', $table->getName(), $column->getName());
            if ($sequence === null) {
                $problems[] = 'gets no number of its own (no auto-increment or sequence)';
            } elseif ($sequence !== $expectedSequence) {
                $problems[] = sprintf('takes its number from %s, expected %s', $sequence, $expectedSequence);
            }
        }

        return $problems;
    }

    /**
     * The Exponential kernel writes the default of a PostgreSQL key as nextval(('name'::text)::regclass). Doctrine
     * does not recognize a sequence in it and returns the bare name as the default of the integer column.
     */
    private function getSequence(Column $column): ?string
    {
        $default = $column->getDefault();
        if (!is_string($default) || !$this->connection->getDatabasePlatform() instanceof PostgreSqlPlatform) {
            return null;
        }

        return preg_match('/^(?:\w+\.)?([a-z_]\w*)$/i', $default, $match) === 1 ? $match[1] : null;
    }

    private function getFamily(string $type): string
    {
        if (isset(self::INTEGER_SIZES[$type])) {
            // PostgreSQL neither compares nor converts between boolean and integer
            return $type === Types::BOOLEAN && $this->connection->getDatabasePlatform() instanceof PostgreSqlPlatform
                ? Types::BOOLEAN
                : Types::INTEGER;
        }
        if (in_array($type, self::TEXT_TYPES, true)) {
            return Types::TEXT;
        }

        return in_array($type, self::NUMBER_TYPES, true) ? Types::FLOAT : $type;
    }

    private function getLength(Column $column): int
    {
        return $column->getLength() ?? self::DEFAULT_STRING_LENGTH;
    }

    /**
     * @return array<string, Column>
     */
    private function getColumnsByName(Table $table): array
    {
        $columns = [];
        foreach ($table->getColumns() as $column) {
            $columns[strtolower($column->getName())] = $column;
        }

        return $columns;
    }

    /**
     * @return list<string>
     */
    private function getIndexColumns(?Index $index): array
    {
        return $index === null ? [] : array_map('strtolower', array_values($index->getUnquotedColumns()));
    }
}
