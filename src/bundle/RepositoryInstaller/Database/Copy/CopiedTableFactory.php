<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database\Copy;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\DefaultExpression;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexedColumn;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\Contracts\DoctrineSchema\Database\DefaultTableOptions;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\GeneratedColumn;
use LogicException;

/**
 * Describes the tables of a database for another product.
 *
 * A database does not tell everything about a column: a boolean of MySQL is a small number, and SQLite takes any value
 * in any column. For the tables the platform knows, the types therefore come from its own schema, as in a new
 * installation. For the others they come from what Doctrine reads. Nothing the old database has is left out silently:
 * {@see getNotes()} names it.
 *
 * @internal
 */
final class CopiedTableFactory
{
    private const array INTEGERS = [Types::SMALLINT => 1, Types::INTEGER => 2, Types::BIGINT => 3];

    /** Both kernels write to it: Exponential has numbers where the platform has booleans */
    private const string CLUSTER_TABLE = 'ibexa_dfs_file';

    /** MySQL and MariaDB index at most 3072 bytes, four for each character */
    private const int MYSQL_INDEXED_CHARACTERS = 768;

    /**
     * A row of MySQL and MariaDB has at most 65535 bytes, apart from its long texts. SQL Server and Oracle have no longer
     * texts with a length.
     */
    private const int MAXIMUM_CHARACTERS = 4000;

    /** SQL Server indexes no text without a length. The platform gives it this one, see SqlServerDbPlatform */
    private const int SQL_SERVER_INDEXED_CHARACTERS = 840;

    /** Oracle indexes no long text either. The platform gives it this type, see OracleDbPlatform */
    private const string ORACLE_INDEXED_TEXT = 'VARCHAR2(3000 BYTE)';

    private const int ORACLE_INDEXED_BYTES = 3000;

    private const int ORACLE_BINARY_BYTES = 2000;

    /** The digits of an exact number on SQL Server and Oracle */
    private const int MAXIMUM_PRECISION = 38;

    /** The part of a longer text that is indexed there */
    private const int MYSQL_INDEXED_PART = 191;

    /** PostgreSQL has the shortest names */
    private const int NAME_LENGTH = 63;

    /** @var array<string, Table> tables of the platform by their name in the database */
    private array $knownTables = [];

    /** @var array<string, true> */
    private array $usedIndexNames = [];

    /** @var list<string> */
    private array $notes = [];

    /**
     * @param ExponentialNames|null $names when the tables have the names of Exponential
     */
    public function __construct(
        private readonly AbstractPlatform $source,
        private readonly AbstractPlatform $target,
        Schema $schemaOfThePlatform,
        private readonly bool $isSourceEmptyNull,
        private readonly ?ExponentialNames $names = null
    ) {
        foreach ($schemaOfThePlatform->getTables() as $table) {
            $name = strtolower($table->getObjectName()->getUnqualifiedName()->getValue());
            $this->knownTables[$names?->getStoredTable($name) ?? $name] = $table;
        }
    }

    /**
     * @return list<string>
     */
    public function getNotes(): array
    {
        return $this->notes;
    }

    public function create(Table $source): CopiedTable
    {
        $name = $source->getObjectName()->getUnqualifiedName()->getValue();
        $source = $this->restoreColumnNames($name, $source);
        $known = $this->knownTables[strtolower($name)] ?? null;
        $primaryKey = $source->getPrimaryKeyConstraint();
        $primaryKeyColumns = $primaryKey === null ? [] : $this->getNames($primaryKey->getColumnNames());

        $indexedColumns = $primaryKeyColumns;
        foreach ($source->getIndexes() as $index) {
            array_push($indexedColumns, ...$this->getIndexedNames($index));
        }

        $columns = [];
        foreach ($source->getColumns() as $column) {
            $columns[] = $this->createColumn($name, $column, $known, $primaryKeyColumns, $indexedColumns);
        }
        $editor = Table::editor()->setQuotedName($name)->setColumns(...$columns);
        if ($this->target instanceof AbstractMySQLPlatform) {
            $editor->setOptions(DefaultTableOptions::AS_ARRAY);
        }
        if ($primaryKeyColumns !== []) {
            $editor->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setQuotedColumnNames(...$primaryKeyColumns)->create()
            );
        }

        $columnsByName = $this->getColumnsByName($columns);
        $indexes = [];
        foreach ($source->getIndexes() as $index) {
            $index = $this->createIndex($name, $index, $columnsByName, $known, $primaryKeyColumns);
            if ($index?->getType() === IndexType::UNIQUE) {
                $editor->addIndex($index);
            } elseif ($index !== null) {
                $indexes[] = $index;
            }
        }
        if ($this->target instanceof OraclePlatform) {
            $indexes = $this->removeRepeatedIndexes($indexes, $source, $primaryKeyColumns);
        } elseif ($this->source instanceof OraclePlatform && $known !== null) {
            array_push($indexes, ...$this->restoreRepeatedIndexes($source, $known, $columnsByName, $primaryKeyColumns));
        }

        $foreignKeys = [];
        foreach ($source->getForeignKeys() as $foreignKey) {
            $foreignKeys[] = $this->createForeignKey($name, $foreignKey, $known);
        }
        if ($foreignKeys !== [] && $this->target instanceof SQLitePlatform) {
            // They can only be made together with the table there. Doctrine adds an index for each that has none.
            foreach ($indexes as $index) {
                $editor->addIndex($index);
            }
            $editor->setForeignKeyConstraints(...$foreignKeys);
            $indexes = [];
            $foreignKeys = [];
        }

        return new CopiedTable($name, $editor->create(), $indexes, $foreignKeys);
    }

    /**
     * Exponential has other names for some columns on SQL Server and Oracle. The connection that writes gives them again,
     * see SqlServerMiddleware and OracleMiddleware.
     */
    private function restoreColumnNames(
        string $name,
        Table $source
    ): Table {
        $renamed = DatabaseCapabilitiesResolver::find($this->source)?->getExponentialColumnNames()[strtolower($name)] ?? [];
        foreach ($source->getColumns() as $column) {
            $stored = $column->getObjectName();
            $common = array_search(strtolower($stored->getIdentifier()->getValue()), $renamed, true);
            if ($common === false) {
                continue;
            }
            if ($common === '') {
                throw new LogicException(sprintf('The common name of the column %s.%s is empty.', $name, $stored->toString()));
            }
            $source = $source->edit()->renameColumn($stored, UnqualifiedName::quoted($common))->create();
        }

        return $source;
    }

    /**
     * @param list<non-empty-string> $primaryKeyColumns
     * @param list<string> $indexedColumns
     */
    private function createColumn(
        string $table,
        Column $source,
        ?Table $known,
        array $primaryKeyColumns,
        array $indexedColumns
    ): Column {
        if ($source->getLength() === -1) {
            // How Doctrine reads NVARCHAR(MAX) and VARBINARY(MAX)
            $source = $source->edit()
                ->setTypeName($source->getTypeName() === Types::BINARY ? Types::BLOB : Types::TEXT)
                ->setLength(null)
                ->create();
        }
        $default = $source->getDefault();
        if ($this->source instanceof SQLServerPlatform && is_string($default) && preg_match("/^N'(.*)'$/s", $default, $text) === 1) {
            // Doctrine only takes the quotes from a text without the N, and would make them part of the value
            $source = $source->edit()->setDefaultValue(str_replace("''", "'", $text[1]))->create();
        }
        $name = $source->getObjectName()->getIdentifier()->getValue();
        $knownColumn = $this->findKnownColumn($known, $name);
        $model = $knownColumn ?? $source;
        $type = $this->getType(
            $source,
            $knownColumn,
            strtolower($table) === $this->names?->getStoredTable(self::CLUSTER_TABLE)
        );
        $length = $this->getLength($type, $source, $knownColumn);
        if ($type === Types::TEXT && $this->target instanceof SQLServerPlatform && in_array($name, $indexedColumns, true)) {
            $type = Types::STRING;
            $length = self::SQL_SERVER_INDEXED_CHARACTERS;
        }
        $isIndexedTextOfOracle = $type === Types::TEXT
            && $this->target instanceof OraclePlatform
            && in_array($name, $indexedColumns, true);
        if ($type === Types::TEXT && $this->target instanceof OraclePlatform) {
            // The others have no limit there
            $length = $isIndexedTextOfOracle ? self::ORACLE_INDEXED_BYTES : null;
        }
        $isNumbered = $knownColumn === null
            ? GeneratedColumn::isGenerated($source)
            : $knownColumn->getAutoincrement();
        // SQLite numbers only a key of one column, and the platform does it itself there
        $isNumbered = $isNumbered
            && isset(self::INTEGERS[$type])
            && in_array($name, $primaryKeyColumns, true)
            && ($primaryKeyColumns === [$name] || !$this->target instanceof SQLitePlatform);
        // On Oracle every column for texts takes NULL, whatever the schema says
        $isNotNull = $source->getNotnull() || ($this->isSourceEmptyNull && $model->getNotnull());

        $editor = Column::editor()
            ->setQuotedName($name)
            ->setTypeName($type)
            ->setLength($length)
            ->setPrecision($this->getPrecision($model))
            ->setScale($model->getScale())
            ->setFixed($model->getFixed())
            ->setValues($model->getValues())
            ->setNotNull($isNumbered || in_array($name, $primaryKeyColumns, true) || ($isNotNull && $model->getNotnull()))
            ->setAutoincrement($isNumbered);
        if (!$isNumbered) {
            $editor->setDefaultValue($this->getDefault($table, $name, $type, $model));
        }
        if ($isIndexedTextOfOracle) {
            $editor->setColumnDefinition(self::ORACLE_INDEXED_TEXT);
        }
        if ($knownColumn !== null || $this->target instanceof AbstractMySQLPlatform) {
            $editor->setUnsigned($model->getUnsigned());
        }
        if ($this->target instanceof AbstractMySQLPlatform) {
            // A text that tells "a" from "A" on purpose. MariaDB stores JSON in such a column, MySQL has a type for it
            if (
                in_array($type, [Types::STRING, Types::TEXT, Types::ENUM], true)
                && str_ends_with((string)$source->getCollation(), '_bin')
            ) {
                $editor->setCharset(DefaultTableOptions::CHARSET)->setCollation(DefaultTableOptions::CHARSET . '_bin');
            }
        }

        return $editor->create();
    }

    private function getType(
        Column $source,
        ?Column $known,
        bool $isClusterTable
    ): string {
        $sourceType = $source->getTypeName();
        if ($known !== null) {
            $type = $known->getTypeName();
            if (
                $type === Types::BOOLEAN
                && $isClusterTable
            ) {
                return Types::SMALLINT;
            }
            if (isset(self::INTEGERS[$type], self::INTEGERS[$sourceType])) {
                return self::INTEGERS[$sourceType] > self::INTEGERS[$type] && !$this->source instanceof SQLitePlatform
                    ? $sourceType
                    : $type;
            }

            return $type === Types::STRING && $sourceType === Types::TEXT && !$this->source instanceof SQLitePlatform
                ? $sourceType
                : $type;
        }

        if ($sourceType === Types::BOOLEAN && $this->names !== null) {
            // What Doctrine takes for a boolean on MySQL and SQLite is a number for Exponential
            return $this->source instanceof PostgreSQLPlatform ? $sourceType : Types::SMALLINT;
        }
        if (in_array($sourceType, [Types::STRING, Types::BINARY], true)) {
            $length = $source->getLength();
            $isTooLong = $length === null || (
                $length > self::MAXIMUM_CHARACTERS
                && (
                    $this->target instanceof AbstractMySQLPlatform
                    || $this->target instanceof SQLServerPlatform
                    || $this->target instanceof OraclePlatform
                )
            ) || (
                $sourceType === Types::BINARY
                && $length > self::ORACLE_BINARY_BYTES
                && $this->target instanceof OraclePlatform
            );

            // SQLite and PostgreSQL need no length
            return match (true) {
                !$isTooLong => $sourceType,
                $sourceType === Types::STRING => Types::TEXT,
                default => Types::BLOB,
            };
        }
        if ($sourceType === Types::INTEGER && $this->source instanceof OraclePlatform && !$this->isSmallNumber($source)) {
            return Types::BIGINT;
        }
        if ($source->getUnsigned() && !$this->target instanceof AbstractMySQLPlatform) {
            // The numbers go up to twice as high
            return [Types::SMALLINT => Types::INTEGER, Types::INTEGER => Types::BIGINT][$sourceType] ?? $sourceType;
        }

        return $sourceType;
    }

    /**
     * To Doctrine, every whole number of Oracle is an integer that is not one of its own types. INTEGER has 38 digits.
     */
    private function isSmallNumber(Column $source): bool
    {
        $precision = $source->getPrecision();

        return $precision !== null && $precision <= 10;
    }

    private function getPrecision(Column $model): ?int
    {
        $precision = $model->getPrecision();

        return $precision !== null && ($this->target instanceof SQLServerPlatform || $this->target instanceof OraclePlatform)
            ? min($precision, self::MAXIMUM_PRECISION)
            : $precision;
    }

    private function getLength(
        string $type,
        Column $source,
        ?Column $known
    ): ?int {
        if (in_array($type, [Types::TEXT, Types::BLOB], true)) {
            // Without a length, or with 0, it is the largest type there is
            $length = (int)$known?->getLength();
            $sourceLength = (int)$source->getLength();
            $isSourceLargest = $this->source instanceof AbstractMySQLPlatform
                && $sourceLength === 0
                && in_array($source->getTypeName(), [Types::TEXT, Types::BLOB], true);

            return $length === 0 || $isSourceLargest ? null : max($length, $sourceLength);
        }
        if ($known === null) {
            return $source->getLength();
        }
        if ($type !== Types::STRING) {
            return $known->getLength();
        }

        $length = $known->getLength() ?? 255;

        return $source->getTypeName() === Types::STRING ? max($length, $source->getLength() ?? 0) : $length;
    }

    private function getDefault(
        string $table,
        string $column,
        string $type,
        Column $model
    ): mixed {
        $default = $model->getDefault();
        if ($default === null || $default instanceof DefaultExpression || is_int($default) || is_float($default) || is_bool($default)) {
            return $default;
        }

        $default = (string)$default;
        $isTextOnMySql = $this->target instanceof AbstractMySQLPlatform
            && in_array($type, [Types::TEXT, Types::BLOB, Types::JSON], true);
        $isUsable = !$isTextOnMySql && match (true) {
            isset(self::INTEGERS[$type]), $type === Types::FLOAT, $type === Types::DECIMAL => is_numeric($default),
            $type === Types::BOOLEAN => in_array(strtolower($default), ['0', '1', 'true', 'false'], true),
            // A call or a word of the product, for example now()
            in_array($type, [Types::STRING, Types::TEXT, Types::GUID, Types::ENUM], true) => true,
            default => preg_match('/^\d{4}-\d\d-\d\d|^\d\d:\d\d/', $default) === 1,
        };
        if (!$isUsable) {
            $this->notes[] = sprintf('The column %s.%s has no default value in the new database.', $table, $column);

            return null;
        }

        return $default;
    }

    /**
     * @param array<string, Column> $columns
     * @param list<non-empty-string> $primaryKeyColumns
     */
    private function createIndex(
        string $table,
        Index $source,
        array $columns,
        ?Table $known,
        array $primaryKeyColumns
    ): ?Index {
        $names = $this->getIndexedNames($source);
        if ($source->getType() === IndexType::UNIQUE && $names === $primaryKeyColumns) {
            return null;
        }

        $name = $source->getObjectName()->getIdentifier()->getValue();
        if (
            !in_array($source->getType(), [IndexType::REGULAR, IndexType::UNIQUE], true)
            || ($source->getPredicate() !== null && $this->source::class !== $this->target::class)
        ) {
            $this->notes[] = sprintf('The index %s of the table %s is of a kind that is not copied.', $name, $table);

            return null;
        }

        if (array_diff($names, array_keys($columns)) !== []) {
            $this->notes[] = sprintf('The index %s of the table %s is on a calculation, and is not copied.', $name, $table);

            return null;
        }

        $editor = Index::editor()->setQuotedName($this->getFreeIndexName($table, $name))->setType($source->getType());
        $lengths = $this->target instanceof AbstractMySQLPlatform
            ? $this->getIndexLengths($source, $names, $columns, $known)
            : [];
        foreach ($names as $i => $column) {
            $editor->addQuotedColumnName($column, $lengths[$i] ?? null);
        }
        if ($source->getPredicate() !== null) {
            $editor->setPredicate($source->getPredicate());
        }

        return $editor->create();
    }

    /**
     * Oracle refuses a second index on the same columns. The first does its work.
     *
     * @param list<Index> $indexes
     * @param list<string> $primaryKeyColumns
     *
     * @return list<Index>
     */
    private function removeRepeatedIndexes(
        array $indexes,
        Table $source,
        array $primaryKeyColumns
    ): array {
        $known = [$primaryKeyColumns];
        foreach ($source->getIndexes() as $index) {
            if ($index->getType() === IndexType::UNIQUE) {
                $known[] = $this->getIndexedNames($index);
            }
        }

        $result = [];
        foreach ($indexes as $index) {
            $names = $this->getIndexedNames($index);
            if (!in_array($names, $known, true)) {
                $known[] = $names;
                $result[] = $index;
            }
        }

        return $result;
    }

    /**
     * The indexes a new installation has on other databases, and not on Oracle because it refuses a second one on the same
     * columns. An index that is missing for another reason stays away.
     *
     * @param array<string, Column> $columns
     * @param list<non-empty-string> $primaryKeyColumns
     *
     * @return list<Index>
     */
    private function restoreRepeatedIndexes(
        Table $source,
        Table $known,
        array $columns,
        array $primaryKeyColumns
    ): array {
        $table = $source->getObjectName()->getUnqualifiedName()->getValue();
        $indexed = [array_map('strtolower', $primaryKeyColumns)];
        $existing = [];
        foreach ($source->getIndexes() as $index) {
            $indexed[] = array_map('strtolower', $this->getIndexedNames($index));
            $existing[strtolower($index->getObjectName()->getIdentifier()->getValue())] = true;
        }

        $result = [];
        foreach ($known->getIndexes() as $index) {
            $name = $index->getObjectName()->getIdentifier()->getValue();
            $names = array_map(
                fn (string $column): string => $this->getStoredColumn($known, $column),
                $this->getIndexedNames($index)
            );
            if (
                $index->getType() !== IndexType::REGULAR
                || isset($existing[strtolower($name)])
                || !in_array($names, $indexed, true)
            ) {
                continue;
            }
            $editor = Index::editor()->setQuotedName($name);
            foreach ($names as $column) {
                $editor->addQuotedColumnName($column);
            }
            $index = $this->createIndex($table, $editor->create(), $columns, $known, $primaryKeyColumns);
            if ($index !== null) {
                $result[] = $index;
            }
        }

        return $result;
    }

    /**
     * @return list<non-empty-string>
     */
    private function getIndexedNames(Index $index): array
    {
        return array_values(array_map(
            static fn (IndexedColumn $column): string => $column->getColumnName()->getIdentifier()->getValue(),
            $index->getIndexedColumns()
        ));
    }

    /**
     * Names belong to the table on MySQL, and to the whole database elsewhere.
     *
     * @return non-empty-string
     */
    private function getFreeIndexName(
        string $table,
        string $name
    ): string {
        if (str_starts_with($name, 'sqlite_autoindex_')) {
            $name = $table . '_unique';
        }
        if (isset($this->usedIndexNames[strtolower($name)]) || strlen($name) > self::NAME_LENGTH) {
            $name = substr($table . '_' . $name, 0, self::NAME_LENGTH);
        }
        for ($i = 2, $base = $name; isset($this->usedIndexNames[strtolower($name)]); ++$i) {
            $name = substr($base, 0, self::NAME_LENGTH - 4) . '_' . $i;
        }
        $this->usedIndexNames[strtolower($name)] = true;

        return $name === '' ? 'unnamed' : $name;
    }

    /**
     * @param list<string> $names
     * @param array<string, Column> $columns
     *
     * @return array<int, int<1, max>|null>
     */
    private function getIndexLengths(
        Index $source,
        array $names,
        array $columns,
        ?Table $known
    ): array {
        $lengths = array_map(
            static fn (IndexedColumn $column): ?int => $column->getLength(),
            $source->getIndexedColumns()
        );
        if (array_filter($lengths) !== []) {
            return $lengths;
        }

        if ($known !== null) {
            foreach ($known->getIndexes() as $index) {
                $indexedColumns = $index->getIndexedColumns();
                $knownNames = array_map(
                    fn (IndexedColumn $column): string => $this->getStoredColumn(
                        $known,
                        $column->getColumnName()->getIdentifier()->getValue()
                    ),
                    $indexedColumns
                );
                if ($knownNames === array_map('strtolower', $names)) {
                    return array_map(static fn (IndexedColumn $column): ?int => $column->getLength(), $indexedColumns);
                }
            }
        }

        $characters = [];
        foreach ($names as $name) {
            $column = $columns[$name];
            $characters[] = match ($column->getTypeName()) {
                Types::STRING, Types::ASCII_STRING, Types::ENUM => $column->getLength() ?? 255,
                Types::TEXT, Types::BLOB => PHP_INT_MAX >> 8,
                default => 2,
            };
        }
        if (array_sum($characters) <= self::MYSQL_INDEXED_CHARACTERS) {
            return [];
        }

        return array_map(
            static fn (int $length): ?int => $length > self::MYSQL_INDEXED_PART ? self::MYSQL_INDEXED_PART : null,
            $characters
        );
    }

    private function createForeignKey(
        string $table,
        ForeignKeyConstraint $source,
        ?Table $known
    ): ForeignKeyConstraint {
        if (
            $known === null
            && ($this->target instanceof SQLServerPlatform || $this->target instanceof OraclePlatform)
            && !in_array($source->getOnUpdateAction(), [ReferentialAction::NO_ACTION, ReferentialAction::RESTRICT], true)
        ) {
            $this->notes[] = sprintf(
                'The foreign key from %s to %s has no rule for changed ids in the new database.',
                $table,
                $source->getReferencedTableName()->getUnqualifiedName()->getValue()
            );
        }

        $editor = ForeignKeyConstraint::editor()
            ->setQuotedReferencingColumnNames(...$this->getNames($source->getReferencingColumnNames()))
            ->setQuotedReferencedTableName($source->getReferencedTableName()->getUnqualifiedName()->getValue())
            ->setQuotedReferencedColumnNames(...$this->getNames($source->getReferencedColumnNames()))
            ->setOnUpdateAction($this->getUpdateAction($source, $known))
            ->setOnDeleteAction($source->getOnDeleteAction());
        $name = $source->getObjectName()?->getIdentifier()->getValue();
        if ($name !== null) {
            $editor->setQuotedName($name);
        }

        return $editor->create();
    }

    /**
     * The tables of the platform have no rule for an update on SQL Server, see SqlServerDbPlatform. Oracle knows none.
     */
    private function getUpdateAction(
        ForeignKeyConstraint $source,
        ?Table $known
    ): ReferentialAction {
        if ($known === null || !($this->source instanceof SQLServerPlatform || $this->source instanceof OraclePlatform)) {
            return $source->getOnUpdateAction();
        }

        $columns = array_map('strtolower', $this->getNames($source->getReferencingColumnNames()));
        foreach ($known->getForeignKeys() as $foreignKey) {
            $knownColumns = array_map(
                fn (string $name): string => $this->getStoredColumn($known, $name),
                $this->getNames($foreignKey->getReferencingColumnNames())
            );
            if ($knownColumns === $columns) {
                return $foreignKey->getOnUpdateAction();
            }
        }

        return $source->getOnUpdateAction();
    }

    private function findKnownColumn(
        ?Table $known,
        string $storedName
    ): ?Column {
        if ($known === null) {
            return null;
        }

        foreach ($known->getColumns() as $column) {
            if ($this->getStoredColumn($known, $column->getObjectName()->getIdentifier()->getValue()) === strtolower($storedName)) {
                return $column;
            }
        }

        return null;
    }

    private function getStoredColumn(
        Table $known,
        string $column
    ): string {
        $column = strtolower($column);
        $table = strtolower($known->getObjectName()->getUnqualifiedName()->getValue());

        return $this->names?->getStoredColumn($table, $column) ?? $column;
    }

    /**
     * @param non-empty-list<UnqualifiedName> $names
     *
     * @return non-empty-list<non-empty-string>
     */
    private function getNames(array $names): array
    {
        return array_map(static fn (UnqualifiedName $name): string => $name->getIdentifier()->getValue(), $names);
    }

    /**
     * @param list<Column> $columns
     *
     * @return array<string, Column>
     */
    private function getColumnsByName(array $columns): array
    {
        $byName = [];
        foreach ($columns as $column) {
            $byName[$column->getObjectName()->getIdentifier()->getValue()] = $column;
        }

        return $byName;
    }
}
