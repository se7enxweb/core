<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\ComparatorConfig;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index\IndexedColumn;
use Doctrine\DBAL\Schema\Name\Identifier;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\SchemaConfig;
use Doctrine\DBAL\Schema\SQLiteSchemaManager;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\View;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use LogicException;
use RuntimeException;

/**
 * Asks the schema manager of the database for the names that exist there, and returns those of the platform.
 *
 * Only reading needs it: the statements that create and change tables go through {@see NamesMiddleware}.
 *
 * @internal
 *
 * @extends AbstractSchemaManager<AbstractPlatform>
 */
final class NamesSchemaManager extends AbstractSchemaManager
{
    /**
     * @param AbstractSchemaManager<AbstractPlatform> $innerManager
     */
    public function __construct(
        Connection $connection,
        AbstractPlatform $platform,
        private readonly AbstractSchemaManager $innerManager,
        private readonly ExponentialNames $names
    ) {
        parent::__construct($connection, $platform);
    }

    public function listDatabases(): array
    {
        return $this->innerManager->listDatabases();
    }

    public function listSchemaNames(): array
    {
        return $this->innerManager->listSchemaNames();
    }

    public function listSequences(): array
    {
        return $this->innerManager->listSequences();
    }

    public function listViews(): array
    {
        return $this->innerManager->listViews();
    }

    public function listTableNames(): array
    {
        return array_map(
            $this->getPlatformName(...),
            $this->withFilter(fn (): array => $this->innerManager->listTableNames())
        );
    }

    public function listTables(): array
    {
        return array_map(
            $this->renameStoredTable(...),
            $this->withoutHiddenTables($this->withFilter(fn (): array => $this->innerManager->listTables()))
        );
    }

    public function listTableColumns(string $table): array
    {
        $columns = [];
        foreach ($this->innerManager->listTableColumns($this->getStoredName($table)) as $column) {
            $column = $this->renameColumn($table, $column);
            $columns[strtolower($column->getName())] = $column;
        }

        return $columns;
    }

    public function listTableIndexes(string $table): array
    {
        return $this->getRenamedColumns($table) === [] || !$this->tablesExist([$table])
            ? $this->innerManager->listTableIndexes($this->getStoredName($table))
            : $this->introspectTable($table)->getIndexes();
    }

    public function listTableForeignKeys(string $table): array
    {
        return array_map(
            fn (ForeignKeyConstraint $foreignKey): ForeignKeyConstraint => $this->renameForeignKey($table, $foreignKey),
            $this->innerManager->listTableForeignKeys($this->getStoredName($table))
        );
    }

    public function introspectTable(string $name): Table
    {
        return $this->renameStoredTable($this->innerManager->introspectTable($this->getStoredName($name)));
    }

    public function introspectDatabaseNames(): array
    {
        return $this->innerManager->introspectDatabaseNames();
    }

    public function introspectSchemaNames(): array
    {
        return $this->innerManager->introspectSchemaNames();
    }

    public function introspectTableNames(): array
    {
        return array_map(
            $this->renameTableName(...),
            $this->withFilter(fn (): array => $this->innerManager->introspectTableNames())
        );
    }

    /**
     * The tables a statement on this connection cannot reach: they have a name of the platform that stands for a table of
     * Exponential here. The other methods list them as well.
     *
     * @return list<string> lower-case names
     */
    public function introspectUnreachableTableNames(): array
    {
        $names = array_map(
            static fn (OptionallyQualifiedName $name): string => strtolower($name->getUnqualifiedName()->getValue()),
            array_values($this->innerManager->introspectTableNames())
        );

        return array_values(array_filter(
            $names,
            fn (string $name): bool => $this->names->getStoredTable($name) !== $name
        ));
    }

    public function introspectTables(): array
    {
        return array_map(
            $this->renameStoredTable(...),
            $this->withoutHiddenTables($this->withFilter(fn (): array => $this->innerManager->introspectTables()))
        );
    }

    public function introspectTableByUnquotedName(
        string $tableName,
        ?string $schemaName = null
    ): Table {
        return $this->renameStoredTable(
            $this->innerManager->introspectTableByUnquotedName($this->getStoredName($tableName), $schemaName)
        );
    }

    public function introspectTableByQuotedName(
        string $tableName,
        ?string $schemaName = null
    ): Table {
        return $this->renameStoredTable(
            $this->innerManager->introspectTableByQuotedName($this->getStoredName($tableName), $schemaName)
        );
    }

    public function introspectTableColumns(OptionallyQualifiedName $tableName): array
    {
        $table = $tableName->getUnqualifiedName()->getValue();

        return array_map(
            fn (Column $column): Column => $this->renameColumn($table, $column),
            $this->innerManager->introspectTableColumns($this->getStoredTableName($tableName))
        );
    }

    public function introspectTableIndexes(OptionallyQualifiedName $tableName): array
    {
        $indexes = [];
        foreach ($this->innerManager->introspectTableIndexes($this->getStoredTableName($tableName)) as $index) {
            $columns = [];
            foreach ($index->getIndexedColumns() as $column) {
                $columns[] = new IndexedColumn(
                    $this->renameColumnName($tableName->getUnqualifiedName()->getValue(), $column->getColumnName()),
                    $column->getLength()
                );
            }
            $indexes[] = $index->edit()->setColumns(...$columns)->create();
        }

        return $indexes;
    }

    public function introspectTablePrimaryKeyConstraint(OptionallyQualifiedName $tableName): ?PrimaryKeyConstraint
    {
        $constraint = $this->innerManager->introspectTablePrimaryKeyConstraint($this->getStoredTableName($tableName));

        if ($constraint === null) {
            return null;
        }

        return $constraint->edit()
            ->setColumnNames(...$this->renameColumnNames($tableName, $constraint->getColumnNames()))
            ->create();
    }

    public function introspectTableUniqueConstraints(OptionallyQualifiedName $tableName): array
    {
        $constraints = [];
        foreach (
            $this->innerManager->introspectTableUniqueConstraints($this->getStoredTableName($tableName)) as $constraint
        ) {
            $constraints[] = $constraint->edit()
                ->setColumnNames(...$this->renameColumnNames($tableName, $constraint->getColumnNames()))
                ->create();
        }

        return $constraints;
    }

    public function introspectTableForeignKeyConstraints(OptionallyQualifiedName $tableName): array
    {
        $table = $tableName->getUnqualifiedName()->getValue();

        return array_map(
            fn (ForeignKeyConstraint $foreignKey): ForeignKeyConstraint => $this->renameForeignKey($table, $foreignKey),
            $this->innerManager->introspectTableForeignKeyConstraints($this->getStoredTableName($tableName))
        );
    }

    public function introspectViews(): array
    {
        return $this->innerManager->introspectViews();
    }

    public function introspectSequences(): array
    {
        return $this->innerManager->introspectSequences();
    }

    public function createDatabase(string $database): void
    {
        $this->innerManager->createDatabase($database);
    }

    /**
     * SQLite has no statement for it. "doctrine:database:drop" removes the file itself, but only when it sees
     * the schema manager of SQLite, which is behind this one.
     */
    public function dropDatabase(string $database): void
    {
        if (!$this->innerManager instanceof SQLiteSchemaManager) {
            $this->innerManager->dropDatabase($database);

            return;
        }

        $this->connection->close();
        if (is_file($database) && !unlink($database)) {
            throw new RuntimeException(sprintf('The database file "%s" cannot be removed.', $database));
        }
    }

    public function dropTable(string $name): void
    {
        $this->innerManager->dropTable($this->getStoredName($name));
    }

    public function createForeignKey(
        ForeignKeyConstraint $foreignKey,
        string $table
    ): void {
        $this->innerManager->createForeignKey($foreignKey, $table);
    }

    public function dropForeignKey(
        string $name,
        string $table
    ): void {
        $this->innerManager->dropForeignKey($name, $table);
    }

    public function createSchemaConfig(): SchemaConfig
    {
        return $this->innerManager->createSchemaConfig();
    }

    public function createComparator(/* ComparatorConfig $config = new ComparatorConfig() */): Comparator
    {
        return $this->innerManager->createComparator(func_num_args() > 0 ? func_get_arg(0) : new ComparatorConfig());
    }

    /**
     * A table of the platform beside the one of Exponential it stands for would get the same name, and a schema can have
     * a name only once. The statements reach the one of Exponential.
     *
     * @param array<Table> $tables
     *
     * @return list<Table>
     */
    private function withoutHiddenTables(array $tables): array
    {
        $tablesByName = [];
        foreach ($tables as $table) {
            $name = $table->getObjectName();
            $schema = strtolower($name->getQualifier()?->getValue() ?? '');
            $tablesByName[$schema . '.' . strtolower($name->getUnqualifiedName()->getValue())] = $table;
        }

        $visibleTables = [];
        foreach ($tablesByName as $name => $table) {
            [$schema, $tableName] = self::split($name);
            $storedName = $this->names->getStoredTable($tableName);
            if ($storedName === $tableName || !isset($tablesByName[$schema . $storedName])) {
                $visibleTables[] = $table;
            }
        }

        return $visibleTables;
    }

    /**
     * The filter of a project chooses among the names of the platform.
     *
     * @template T
     *
     * @param callable(): T $read
     *
     * @return T
     */
    private function withFilter(callable $read): mixed
    {
        $configuration = $this->connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(
            fn (string | AbstractAsset $name): bool => (bool)$filter(
                $this->getPlatformName(is_string($name) ? $name : $name->getName())
            )
        );
        try {
            return $read();
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }

    /**
     * @return non-empty-string
     */
    private function getStoredName(string $platformName): string
    {
        [$schema, $name] = self::split($platformName);
        $storedName = $this->names->getStoredTable(strtolower($name));

        /** @var non-empty-string */
        return $storedName === strtolower($name) ? $platformName : $schema . $storedName;
    }

    /**
     * @return non-empty-string
     */
    private function getPlatformName(string $storedName): string
    {
        [$schema, $name] = self::split($storedName);
        $platformName = $this->names->getPlatformTable(strtolower($name));

        /** @var non-empty-string */
        return $platformName === strtolower($name) ? $storedName : $schema . $platformName;
    }

    /**
     * @return array{string, string} the schema with its point, and the name without quotes
     */
    private static function split(string $name): array
    {
        $point = strrpos($name, '.');

        return $point === false
            ? ['', trim($name, '"`[]')]
            : [substr($name, 0, $point + 1), trim(substr($name, $point + 1), '"`[]')];
    }

    private function getStoredTableName(OptionallyQualifiedName $name): OptionallyQualifiedName
    {
        return $this->replaceTableName($name, $this->getStoredName($name->getUnqualifiedName()->getValue()));
    }

    private function renameTableName(OptionallyQualifiedName $name): OptionallyQualifiedName
    {
        return $this->replaceTableName($name, $this->getPlatformName($name->getUnqualifiedName()->getValue()));
    }

    private function replaceTableName(
        OptionallyQualifiedName $name,
        string $newName
    ): OptionallyQualifiedName {
        return new OptionallyQualifiedName($this->replaceName($name->getUnqualifiedName(), $newName), $name->getQualifier());
    }

    private function replaceName(
        Identifier $name,
        string $newName
    ): Identifier {
        if ($newName === $name->getValue() || $newName === '') {
            return $name;
        }

        return $name->isQuoted() ? Identifier::quoted($newName) : Identifier::unquoted($newName);
    }

    /**
     * Exponential has other names for some columns on SQL Server and Oracle. The driver writes them.
     *
     * @return array<string, string> platform column => stored column
     */
    private function getRenamedColumns(string $platformTable): array
    {
        $platformTable = strtolower(self::split($platformTable)[1]);
        $namesOfTheDatabase = DatabaseCapabilitiesResolver::find($this->platform)?->getExponentialColumnNames() ?? [];

        return $this->names->getRenamedColumns($platformTable)
            + ($namesOfTheDatabase[$this->names->getStoredTable($platformTable)] ?? []);
    }

    private function renameColumnName(
        string $platformTable,
        UnqualifiedName $name
    ): UnqualifiedName {
        $identifier = $name->getIdentifier();
        $platformName = array_search(strtolower($identifier->getValue()), $this->getRenamedColumns($platformTable), true);

        return $platformName === false ? $name : new UnqualifiedName($this->replaceName($identifier, $platformName));
    }

    /**
     * @param non-empty-list<UnqualifiedName> $names
     *
     * @return non-empty-list<UnqualifiedName>
     */
    private function renameColumnNames(
        OptionallyQualifiedName $table,
        array $names
    ): array {
        return array_map(
            fn (UnqualifiedName $name): UnqualifiedName => $this->renameColumnName(
                $table->getUnqualifiedName()->getValue(),
                $name
            ),
            $names
        );
    }

    private function renameColumn(
        string $platformTable,
        Column $column
    ): Column {
        $name = $this->renameColumnName($platformTable, $column->getObjectName());

        return $name === $column->getObjectName() ? $column : $column->edit()->setName($name)->create();
    }

    private function renameForeignKey(
        string $platformTable,
        ForeignKeyConstraint $foreignKey
    ): ForeignKeyConstraint {
        $referencedTable = $this->renameTableName($foreignKey->getReferencedTableName());
        $referencingColumns = array_map(
            fn (UnqualifiedName $name): UnqualifiedName => $this->renameColumnName($platformTable, $name),
            $foreignKey->getReferencingColumnNames()
        );

        return $foreignKey->edit()
            ->setReferencingColumnNames(...$referencingColumns)
            ->setReferencedTableName($referencedTable)
            ->setReferencedColumnNames(
                ...$this->renameColumnNames($referencedTable, $foreignKey->getReferencedColumnNames())
            )
            ->create();
    }

    private function renameStoredTable(Table $table): Table
    {
        $name = $this->renameTableName($table->getObjectName());
        $platformTable = $name->getUnqualifiedName()->getValue();
        $editor = $table->edit()->setName($name);
        foreach ($table->getColumns() as $column) {
            $oldName = $column->getObjectName();
            $newName = $this->renameColumnName($platformTable, $oldName);
            if ($newName !== $oldName) {
                $editor->renameColumn($oldName, $newName);
            }
        }

        // Another edit, as the first one remembers the names it changed and a comparison would rename the columns
        $renamed = $editor->create();
        $foreignKeys = array_map(
            fn (ForeignKeyConstraint $foreignKey): ForeignKeyConstraint => $this->renameForeignKey(
                $platformTable,
                $foreignKey
            ),
            array_values($renamed->getForeignKeys())
        );

        return $renamed->edit()->setForeignKeyConstraints(...$foreignKeys)->create();
    }

    /**
     * @return never
     */
    private static function refuse(): void
    {
        throw new LogicException('Every method that reads the database has to ask the schema manager of the database.');
    }

    protected function selectTableNames(string $databaseName): Result
    {
        self::refuse();
    }

    protected function selectTableColumns(
        string $databaseName,
        ?string $tableName = null
    ): Result {
        self::refuse();
    }

    protected function selectIndexColumns(
        string $databaseName,
        ?string $tableName = null
    ): Result {
        self::refuse();
    }

    protected function selectForeignKeyColumns(
        string $databaseName,
        ?string $tableName = null
    ): Result {
        self::refuse();
    }

    protected function fetchTableOptionsByTable(
        string $databaseName,
        ?string $tableName = null
    ): array {
        self::refuse();
    }

    protected function _getPortableTableColumnDefinition(array $tableColumn): Column
    {
        self::refuse();
    }

    protected function _getPortableTableDefinition(array $table): string
    {
        self::refuse();
    }

    protected function _getPortableViewDefinition(array $view): View
    {
        self::refuse();
    }

    protected function _getPortableTableForeignKeyDefinition(array $tableForeignKey): ForeignKeyConstraint
    {
        self::refuse();
    }
}
