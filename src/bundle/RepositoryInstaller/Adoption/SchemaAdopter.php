<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Adoption;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ColumnEditor;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexedColumn;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\SqlLexicalRules;
use Ibexa\Contracts\DoctrineSchema\Database\Collation\SiteCollationReaderInterface;
use Ibexa\Contracts\DoctrineSchema\Database\DatabasePlatformName;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\SqlTranslator;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\GeneratedColumn;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\TriggerNumbering;
use Ibexa\DoctrineSchema\Database\DbPlatform\SqliteDbPlatform;

/**
 * Completes the schema of a database the Exponential kernel created, so that the platform and that kernel can use it
 * together.
 *
 * The target is the schema the installer creates ({@see SchemaBuilderInterface}: the core tables and those of every
 * installed package). Only what is missing is added; nothing that exists is dropped, renamed, altered or written to.
 * The one exception are the columns in {@see WIDENABLE_COLUMNS}, and only when the caller asks for it.
 *
 * It is compared under the names of the platform; the statements have those of Exponential.
 */
final class SchemaAdopter
{
    /** Databases that undo a change of a table when the transaction fails. The others commit it at once. */
    private const array DATABASES_WITH_TRANSACTIONS_FOR_TABLES = [
        DatabasePlatformName::PostgreSQL,
        DatabasePlatformName::SQLite,
    ];

    private const array INTEGER_SIZES = [
        Types::BOOLEAN => 1,
        Types::SMALLINT => 2,
        Types::INTEGER => 3,
        Types::BIGINT => 4,
    ];

    /** Table => columns in which a longer text is an error that users meet. Widening them keeps every value */
    private const array WIDENABLE_COLUMNS = [
        'ibexa_content_type_field_definition' => ['data_text1'],
    ];

    /** So many digits has the largest number of the type BIGINT */
    private const int BIGINT_DIGITS = 19;

    private const array TEXT_TYPES = [Types::STRING, Types::TEXT, Types::JSON, Types::ASCII_STRING];

    private const array NUMBER_TYPES = [Types::FLOAT, Types::DECIMAL];

    /** Both kernels write to it: Exponential has numbers where the platform has booleans */
    private const string CLUSTER_TABLE = 'ibexa_dfs_file';

    /** The length of a string column without one of its own */
    private const int DEFAULT_STRING_LENGTH = 255;

    private const string INDEX_NAME_ENDING = '_exp';

    /** PostgreSQL has the shortest names */
    private const int LONGEST_INDEX_NAME = 63;

    private const int SQL_SERVER_INDEXED_TEXT_LENGTH = 840;

    private const int ORACLE_INDEXED_TEXT_LENGTH = 3000;

    public function __construct(
        private readonly Connection $connection,
        private readonly SchemaBuilderInterface $schemaBuilder,
        private readonly ?ExponentialNames $names = null,
        private readonly ?SiteCollationReaderInterface $siteCollationReader = null
    ) {}

    /**
     * The columns without a type in tables the platform uses. Doctrine cannot read these tables, so that nothing can be
     * planned before they have one. The tables the platform does not use can stay as they are.
     *
     * @return list<string> "table.column", as they are named in the database
     *
     * @throws Exception
     */
    public function findUntypedColumns(): array
    {
        $untypedTables = array_change_key_case(UntypedTables::find($this->connection));
        if ($untypedTables === []) {
            return [];
        }

        $found = [];
        foreach ($this->getTableNames() as $name) {
            foreach ($untypedTables[$name] ?? [] as $column) {
                $found[] = $name . '.' . $column;
            }
        }

        return $found;
    }

    /**
     * @return list<string> the tables of the platform, as they are named in the database
     */
    public function getTableNames(): array
    {
        $names = [];
        foreach ($this->schemaBuilder->buildSchema()->getTables() as $table) {
            $name = strtolower($this->getName($table));
            $names[] = $this->names?->getStoredTable($name) ?? $name;
        }

        return $names;
    }

    public function plan(): AdoptionPlan
    {
        $schemaManager = $this->connection->createSchemaManager();
        $unreachableTables = ExponentialDatabase::getUnreachableTableNames($this->connection);
        $namesToSkip = array_flip($unreachableTables);
        $existingTables = [];
        foreach (ExponentialDatabase::getTableNames($this->connection) as $name) {
            $key = strtolower($name);
            // The name is listed once for each of the two tables, and only the one of Exponential counts
            if (isset($namesToSkip[$key])) {
                unset($namesToSkip[$key]);

                continue;
            }
            $existingTables[$key] = $name;
        }

        $plan = new AdoptionPlan();
        $numberedColumns = TriggerNumbering::find($this->connection);
        foreach ($this->schemaBuilder->buildSchema()->getTables() as $table) {
            $table = $this->adjustClusterTable($table);
            if (in_array(strtolower($this->getName($table)), $unreachableTables, true)) {
                $table = $this->renameIndexes($table);
            }
            $existingName = $existingTables[strtolower($this->getName($table))] ?? null;
            if ($existingName === null) {
                $plan->addTable($table);

                continue;
            }

            $this->compareTable(
                $plan,
                $table,
                $schemaManager->introspectTableByQuotedName($existingName),
                $numberedColumns
            );
        }

        return $plan;
    }

    /**
     * The statements that add what the plan lists: tables first, then columns, then the indexes on them.
     *
     * @return list<string>
     *
     * @throws Exception
     */
    public function getSql(AdoptionPlan $plan): array
    {
        $platform = $this->getPlatform();
        $statements = $platform->getCreateTablesSQL($this->followSite(array_values($plan->getTables())));
        foreach ($plan->getColumns() as ['table' => $table, 'column' => $column]) {
            $definition = $column->toArray(true);
            // MySQL and MariaDB take the character set of the table; one of its own could differ from the other columns
            unset($definition['charset'], $definition['collation']);
            $statements[] = sprintf(
                'ALTER TABLE %s ADD %s%s',
                $table->getObjectName()->toSQL($platform),
                $platform->getColumnDeclarationSQL($column->getObjectName()->toSQL($platform), $definition),
                // Doctrine leaves the default out of the declaration for SQL Server only
                $platform instanceof SQLServerPlatform && $column->getDefault() !== null
                    ? $platform->getDefaultValueDeclarationSQL($definition)
                    : ''
            );
        }

        foreach ($plan->getIndexes() as ['table' => $table, 'index' => $index]) {
            $statements[] = $platform->getCreateIndexSQL($index, $table->getObjectName()->toSQL($platform));
        }

        return $this->translate($statements);
    }

    /**
     * The statements that give the short columns of the plan the length of the platform. Everything else about them stays.
     *
     * @return list<string>
     *
     * @throws Exception
     */
    public function getWideningSql(AdoptionPlan $plan): array
    {
        $comparator = $this->connection->createSchemaManager()->createComparator();
        $statements = [];
        foreach ($plan->getShortColumns() as ['existingTable' => $existingTable, 'column' => $column, 'length' => $length]) {
            $widened = $existingTable->edit()->modifyColumn(
                $column->getObjectName(),
                static function (ColumnEditor $editor) use ($length): void {
                    $editor->setLength($length);
                }
            )->create();
            array_push(
                $statements,
                ...$this->getPlatform()->getAlterTableSQL($comparator->compareTables($existingTable, $widened))
            );
        }

        return $this->translate($statements);
    }

    /**
     * @return string|null what to tell about the collation of the new tables when the site has another one than the
     *         options for new tables
     */
    public function getCollationNotice(AdoptionPlan $plan): ?string
    {
        $siteCollation = $plan->getTables() === [] ? null : $this->siteCollationReader?->read($this->connection);
        if ($siteCollation === null) {
            return null;
        }

        foreach ($plan->getTables() as $table) {
            $notice = SiteCollationNotice::get($siteCollation, $table->getOptions());
            if ($notice !== null) {
                return $notice;
            }
        }

        return null;
    }

    /**
     * MySQL and MariaDB refuse to compare texts of two collations, so new tables get the one of the content.
     *
     * @param list<Table> $tables
     *
     * @return list<Table>
     */
    private function followSite(array $tables): array
    {
        $siteCollation = $tables === [] ? null : $this->siteCollationReader?->read($this->connection);
        if ($siteCollation === null) {
            return $tables;
        }

        return array_map(
            static function (Table $table) use ($siteCollation): Table {
                $options = array_merge($table->getOptions(), $siteCollation->toTableOptions());
                // The older key for the collation, which projects still write
                unset($options['collate']);

                return $table->edit()->setOptions($options)->create();
            },
            $tables
        );
    }

    /**
     * Some databases commit every statement that changes a table on their own. A run that stops there half way is
     * completed by the next one, which only adds what is still missing.
     */
    public function apply(
        AdoptionPlan $plan,
        bool $widensColumns = false
    ): void {
        $statements = $this->getSql($plan);
        if ($widensColumns) {
            array_push($statements, ...$this->getWideningSql($plan));
        }
        if (!in_array($this->getDatabaseName(), self::DATABASES_WITH_TRANSACTIONS_FOR_TABLES, true)) {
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

    private function getDatabaseName(): ?DatabasePlatformName
    {
        return DatabaseCapabilitiesResolver::find($this->connection->getDatabasePlatform())?->getName();
    }

    private function isSqlite(): bool
    {
        return $this->getDatabaseName() === DatabasePlatformName::SQLite;
    }

    private function getPlatform(): AbstractPlatform
    {
        $platform = $this->connection->getDatabasePlatform();
        // As the installer does: no AUTOINCREMENT on composite keys, foreign keys as part of CREATE TABLE
        if ($platform instanceof SQLitePlatform && !$platform instanceof SqliteDbPlatform) {
            return new SqliteDbPlatform();
        }

        return $platform;
    }

    /**
     * @param array<string, list<string>> $numberedColumns see {@see TriggerNumbering::find()}
     */
    private function compareTable(
        AdoptionPlan $plan,
        Table $table,
        Table $existingTable,
        array $numberedColumns
    ): void {
        $existingColumns = $this->getColumnsByName($existingTable);
        $columns = $this->getColumnsByName($table);
        if ($this->isWithoutGeneratedKey($table)) {
            $columns = array_map(
                static fn (Column $column): Column => $column->edit()->setAutoincrement(false)->create(),
                $columns
            );
        }

        foreach ($columns as $name => $column) {
            if (!isset($existingColumns[$name])) {
                $this->planColumn($plan, $table, $column);

                continue;
            }

            $isNumberedByTrigger = $this->isNumberedByTrigger($table, $column, $numberedColumns);
            foreach ($this->getProblems($column, $existingColumns[$name], $isNumberedByTrigger) as $problem) {
                $plan->addDifference($this->getName($table), $this->getColumnName($column), $problem);
            }
            if (
                in_array($name, self::WIDENABLE_COLUMNS[strtolower($this->getName($table))] ?? [], true)
                && $this->isTooShort($column, $existingColumns[$name])
            ) {
                $plan->addShortColumn($table, $existingTable, $existingColumns[$name], $this->getLength($column));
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
                    $this->getName($table),
                    $this->getColumnName($existingColumn),
                    'unknown to the platform, NOT NULL and without a default: the platform cannot add rows'
                );
            }
        }

        $this->compareIndexes($plan, $table, $existingTable);
    }

    /**
     * @param array<string, list<string>> $numberedColumns with the names in the database
     */
    private function isNumberedByTrigger(
        Table $table,
        Column $column,
        array $numberedColumns
    ): bool {
        $tableName = strtolower($this->getName($table));
        $columnName = strtolower($this->getColumnName($column));

        return in_array(
            $this->names?->getStoredColumn($tableName, $columnName) ?? $columnName,
            $numberedColumns[$this->names?->getStoredTable($tableName) ?? $tableName] ?? [],
            true
        );
    }

    /**
     * SQLite generates no number for a column of a composite key, in a new installation either (see
     * {@see SqliteDbPlatform}); the platform assigns it there.
     */
    private function isWithoutGeneratedKey(Table $table): bool
    {
        return $this->isSqlite()
            && count($this->getPrimaryKeyColumns($table)) > 1;
    }

    private function planColumn(
        AdoptionPlan $plan,
        Table $table,
        Column $column
    ): void {
        // The Exponential kernel does not know the new column, so its INSERT statements leave it out
        if ($column->getAutoincrement() || ($column->getNotnull() && $column->getDefault() === null)) {
            $plan->addDifference(
                $this->getName($table),
                $this->getColumnName($column),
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
        $tableName = $this->getName($table);
        $columns = $this->getPrimaryKeyColumns($table);
        if ($columns !== []) {
            $existingColumns = $this->getPrimaryKeyColumns($existingTable);
            if ($columns !== $existingColumns) {
                $plan->addDifference($tableName, 'primary key', sprintf(
                    'is (%s), expected (%s)',
                    implode(', ', $existingColumns),
                    implode(', ', $columns)
                ));
            }
        }

        foreach ($table->getIndexes() as $index) {
            $indexName = $index->getObjectName()->getIdentifier()->getValue();
            if ($this->isPrimaryKey($index, $table) || $this->isCovered($index, $existingTable)) {
                continue;
            }
            if ($index->getType() === IndexType::UNIQUE) {
                // Duplicates in the existing rows would make it fail, and the Exponential kernel does not expect it
                $plan->addDifference($tableName, $indexName, sprintf(
                    'missing unique index on (%s), not added',
                    implode(', ', $this->getIndexColumns($index))
                ));

                continue;
            }
            if ($existingTable->hasIndex($indexName)) {
                $plan->addDifference($tableName, $indexName, sprintf(
                    'index is on (%s), expected (%s)',
                    implode(', ', $this->getIndexColumns($existingTable->getIndex($indexName))),
                    implode(', ', $this->getIndexColumns($index))
                ));

                continue;
            }

            $plan->addIndex($table, $index);
        }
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
            if ($index->getType() === IndexType::UNIQUE) {
                if ($existingIndex->getType() === IndexType::UNIQUE && $existingColumns === $columns) {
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
        Column $column,
        Column $existingColumn,
        bool $isNumberedByTrigger
    ): array {
        $type = $column->getTypeName();
        $existingType = $existingColumn->getTypeName();
        $problems = [];

        if ($this->getFamily($type) !== $this->getFamily($existingType)) {
            $problems[] = sprintf('is %s, expected %s', $existingType, $type);
        } elseif (isset(self::INTEGER_SIZES[$type], self::INTEGER_SIZES[$existingType])) {
            if (
                self::INTEGER_SIZES[$existingType] < self::INTEGER_SIZES[$type]
                && !$this->isSqlite()
                && !$this->isLargeOracleNumber($existingColumn)
            ) {
                $problems[] = sprintf('is %s, which holds smaller numbers than %s', $existingType, $type);
            }
        } elseif ($this->isTooShort($column, $existingColumn)) {
            $problems[] = sprintf(
                'holds %d characters, expected %s',
                $this->getLength($existingColumn),
                $type === Types::STRING ? $this->getLength($column) : $type
            );
        }

        if (!$column->getNotnull() && $existingColumn->getNotnull()) {
            $problems[] = 'is NOT NULL, expected to accept NULL';
        }
        if ($column->getAutoincrement() && !$isNumberedByTrigger && !GeneratedColumn::isGenerated($existingColumn)) {
            $problems[] = 'gets no number of its own (no auto-increment or sequence)';
        }

        return $problems;
    }

    private function isTooShort(
        Column $column,
        Column $existingColumn
    ): bool {
        $type = $column->getTypeName();
        if (
            $existingColumn->getTypeName() !== Types::STRING
            || $this->isSqlite()
            || $this->isLongText($type, $existingColumn)
        ) {
            return false;
        }

        return $type !== Types::STRING || $this->getLength($existingColumn) < $this->getLength($column);
    }

    /**
     * Exponential creates its numbers as INTEGER, which is a NUMBER with 38 digits on Oracle and has no precision in the
     * catalog. Doctrine knows a BIGINT only by its own precision, and calls every other number an integer.
     */
    private function isLargeOracleNumber(Column $existingColumn): bool
    {
        $digits = $existingColumn->getPrecision();

        return $this->getDatabaseName() === DatabasePlatformName::Oracle
            && ($digits === null || $digits >= self::BIGINT_DIGITS);
    }

    /**
     * Doctrine gives NVARCHAR(MAX) the length -1. An indexed text has a length in a new installation too, see
     * SqlServerDbPlatform and OracleDbPlatform.
     */
    private function isLongText(
        string $type,
        Column $existingColumn
    ): bool {
        $length = $existingColumn->getLength();

        return match ($this->getDatabaseName()) {
            DatabasePlatformName::SQLServer => $length === -1
                || ($type !== Types::STRING && $length === self::SQL_SERVER_INDEXED_TEXT_LENGTH),
            DatabasePlatformName::Oracle => $type !== Types::STRING && $length === self::ORACLE_INDEXED_TEXT_LENGTH,
            default => false,
        };
    }

    private function getFamily(string $type): string
    {
        if (isset(self::INTEGER_SIZES[$type])) {
            return $type === Types::BOOLEAN && $this->isBooleanATypeOfItsOwn()
                ? Types::BOOLEAN
                : Types::INTEGER;
        }
        if (in_array($type, self::TEXT_TYPES, true)) {
            return Types::TEXT;
        }

        return in_array($type, self::NUMBER_TYPES, true) ? Types::FLOAT : $type;
    }

    /**
     * PostgreSQL neither compares nor converts between boolean and integer.
     */
    private function isBooleanATypeOfItsOwn(): bool
    {
        return $this->getDatabaseName() === DatabasePlatformName::PostgreSQL;
    }

    private function adjustClusterTable(Table $table): Table
    {
        if (
            $this->names === null
            || $this->getName($table) !== self::CLUSTER_TABLE
            || !$this->isBooleanATypeOfItsOwn()
        ) {
            return $table;
        }

        $editor = $table->edit();
        foreach ($table->getColumns() as $column) {
            if ($column->getTypeName() === Types::BOOLEAN) {
                $editor->modifyColumn(
                    $column->getObjectName(),
                    static function (ColumnEditor $column): void {
                        $column->setTypeName(Types::SMALLINT);
                    }
                );
            }
        }

        return $editor->create();
    }

    /**
     * The table of the platform beside it has the names already, and PostgreSQL, SQLite and Oracle allow an index name
     * only once in a database. On MySQL and MariaDB that is so for foreign keys.
     */
    private function renameIndexes(Table $table): Table
    {
        $indexes = [];
        foreach ($table->getIndexes() as $index) {
            if (!$this->isPrimaryKey($index, $table)) {
                $indexes[] = $index->edit()->setName($this->getOtherName($index->getObjectName()))->create();
            }
        }
        $foreignKeys = [];
        foreach ($table->getForeignKeys() as $foreignKey) {
            $name = $foreignKey->getObjectName();
            $foreignKeys[] = $name === null
                ? $foreignKey
                : $foreignKey->edit()->setName($this->getOtherName($name))->create();
        }

        return $table->edit()->setIndexes(...$indexes)->setForeignKeyConstraints(...$foreignKeys)->create();
    }

    private function getOtherName(UnqualifiedName $name): UnqualifiedName
    {
        $value = $name->getIdentifier()->getValue();
        $length = self::LONGEST_INDEX_NAME - strlen(self::INDEX_NAME_ENDING);
        if (strlen($value) > $length) {
            // Names that differ only at the end stay different
            $hash = '_' . substr(hash('sha256', $value), 0, 8);
            $value = substr($value, 0, $length - strlen($hash)) . $hash;
        }

        return UnqualifiedName::unquoted($value . self::INDEX_NAME_ENDING);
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
            $columns[strtolower($this->getColumnName($column))] = $column;
        }

        return $columns;
    }

    /**
     * @return list<string>
     */
    private function getPrimaryKeyColumns(Table $table): array
    {
        return array_map($this->getColumnKey(...), $table->getPrimaryKeyConstraint()?->getColumnNames() ?? []);
    }

    /**
     * @return list<string>
     */
    private function getIndexColumns(Index $index): array
    {
        return array_map(
            fn (IndexedColumn $column): string => $this->getColumnKey($column->getColumnName()),
            $index->getIndexedColumns()
        );
    }

    private function getColumnKey(UnqualifiedName $name): string
    {
        return strtolower($name->getIdentifier()->getValue());
    }

    /**
     * Doctrine lists the primary key among the indexes too.
     */
    private function isPrimaryKey(
        Index $index,
        Table $table
    ): bool {
        return $index->getType() === IndexType::UNIQUE
            && $this->getIndexColumns($index) === $this->getPrimaryKeyColumns($table);
    }

    private function getName(Table $table): string
    {
        return $table->getObjectName()->getUnqualifiedName()->getValue();
    }

    private function getColumnName(Column $column): string
    {
        return $column->getObjectName()->getIdentifier()->getValue();
    }

    /**
     * The connection would do it as well; an administrator who runs the statements by hand needs them like this.
     *
     * @param list<string> $statements
     *
     * @return list<string>
     */
    private function translate(array $statements): array
    {
        if ($this->names === null) {
            return $statements;
        }

        $capabilities = DatabaseCapabilitiesResolver::find($this->connection->getDatabasePlatform());
        $translator = new SqlTranslator($this->names, $capabilities?->getSqlLexicalRules() ?? new SqlLexicalRules());

        return array_map(static fn (string $sql): string => $translator->translate($sql)->sql, $statements);
    }
}
