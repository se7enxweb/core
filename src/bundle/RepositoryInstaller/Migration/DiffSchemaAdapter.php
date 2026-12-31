<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySqlPlatform;
use Doctrine\DBAL\Platforms\PostgreSqlPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\DateTimeTzImmutableType;
use Doctrine\DBAL\Types\DateTimeTzType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Ibexa\Bundle\RepositoryInstaller\Sqlite\OptionalIds;

/**
 * Turns the declared schema into the one the connected database can have, so that a comparison with the database finds
 * the real differences only. Without it, every generated migration rebuilds indexes or complete tables, on SQLite it
 * makes the "id" alone the key of tables that keep several versions of a row, and on PostgreSQL it drops the sequences
 * that number these rows.
 *
 * For comparisons only: the installers create the schema as it is declared.
 *
 * @internal
 */
final class DiffSchemaAdapter
{
    private Connection $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * @return Schema a copy
     */
    public function adapt(Schema $declaredSchema): Schema
    {
        $schema = clone $declaredSchema;
        $platform = $this->connection->getDatabasePlatform();
        $schemaManager = $this->connection->getSchemaManager();
        foreach ($schema->getTables() as $table) {
            $this->adaptIndexLengths($table, $platform instanceof MySqlPlatform);
            $this->adaptTypes($table);
            if ($platform instanceof SqlitePlatform) {
                $existingTable = $schemaManager->tablesExist([$table->getName()])
                    ? $schemaManager->listTableDetails($table->getName())
                    : null;
                $this->adaptNumberedColumns($table, $existingTable);
                if ($existingTable !== null && !$platform->supportsForeignKeyConstraints()) {
                    $this->adaptForeignKeys($table, $existingTable);
                }
            }
        }

        if ($platform instanceof PostgreSqlPlatform) {
            $this->addSequencesOfNumberedColumns($schema);
        }

        return $schema;
    }

    /**
     * Only MySQL and MariaDB index the first characters of a text; the others report an index without lengths. The
     * declared lengths can be texts, those of the database are numbers.
     */
    private function adaptIndexLengths(
        Table $table,
        bool $hasLengths
    ): void {
        foreach ($table->getIndexes() as $index) {
            if ($index->isPrimary() || !$index->hasOption('lengths')) {
                continue;
            }

            $options = $index->getOptions();
            if ($hasLengths) {
                $options['lengths'] = array_map(
                    static fn ($length): ?int => $length === null ? null : (int)$length,
                    $options['lengths']
                );
            } else {
                unset($options['lengths']);
            }

            $table->dropIndex($index->getName());
            if ($index->isUnique()) {
                $table->addUniqueIndex($index->getColumns(), $index->getName(), $options);
            } else {
                $table->addIndex($index->getColumns(), $index->getName(), $index->getFlags(), $options);
            }
        }
    }

    /**
     * SQLite numbers the rows of a table only if the number is the whole key. If the whole key is one integer, it always
     * does, whether that was declared or not.
     *
     * In the other tables the installer lets the number be NULL, because Exponential up to 6.0.14 inserts a row first and
     * numbers it afterwards; a table that a migration adds gets it the same way. A database in which it is mandatory is
     * the concern of the command that repairs the keys.
     */
    private function adaptNumberedColumns(
        Table $table,
        ?Table $existingTable
    ): void {
        $primaryKey = $table->hasPrimaryKey() ? $table->getPrimaryKey() : null;
        $key = $primaryKey === null ? [] : $primaryKey->getColumns();
        if (count($key) !== 1) {
            if ($existingTable === null) {
                OptionalIds::allowRowsWithoutId($table);
            }
            foreach ($table->getColumns() as $column) {
                if ($column->getAutoincrement()) {
                    $column->setAutoincrement(false);
                    if ($existingTable !== null && $existingTable->hasColumn($column->getName())) {
                        $column->setNotnull($existingTable->getColumn($column->getName())->getNotnull());
                    }
                }
            }

            return;
        }

        $column = $table->getColumn($key[0]);
        if (
            $column->getType() instanceof IntegerType
            && !$column->getAutoincrement()
            && $existingTable !== null
        ) {
            $column->setAutoincrement(true);
        }
    }

    /**
     * Doctrine's own SQLite platform does not read foreign keys, so all of them would be missing in the database. They stay
     * declared if the table differs in something else: it is rebuilt then, and would lose them.
     */
    private function adaptForeignKeys(
        Table $table,
        Table $existingTable
    ): void {
        $tableWithoutForeignKeys = clone $table;
        foreach ($table->getForeignKeys() as $foreignKey) {
            $tableWithoutForeignKeys->removeForeignKey($foreignKey->getName());
        }
        if ((new Comparator())->diffTable($existingTable, $tableWithoutForeignKeys) !== false) {
            return;
        }

        foreach ($table->getForeignKeys() as $foreignKey) {
            $table->removeForeignKey($foreignKey->getName());
        }
    }

    /**
     * Doctrine knows that a sequence belongs to a column only if that column is the whole key and the sequence is in the
     * schema "public". The others would be extra sequences, and dropping them would leave the column without numbers.
     */
    private function addSequencesOfNumberedColumns(Schema $schema): void
    {
        $schemaManager = $this->connection->getSchemaManager();
        // Doctrine leaves out the name of the schema it takes for the current one when it compares
        $currentSchema = $schemaManager->createSchemaConfig()->getName() . '.';
        $sequences = [];
        foreach ($schemaManager->listSequences() as $sequence) {
            $sequences[$sequence->getName()] = $sequence;
        }

        foreach ($schema->getTables() as $table) {
            if (!$schemaManager->tablesExist([$table->getName()])) {
                continue;
            }

            foreach ($table->getColumns() as $column) {
                if (!$column->getAutoincrement()) {
                    continue;
                }

                $name = $this->findSequence($table->getName(), $column->getName());
                if ($name === null || !isset($sequences[$name]) || $sequences[$name]->isAutoIncrementsFor($table)) {
                    continue;
                }

                $sequence = $sequences[$name];
                if (strpos($name, $currentSchema) === 0) {
                    $name = substr($name, strlen($currentSchema));
                }
                if (!$schema->hasSequence($name)) {
                    $schema->createSequence($name, $sequence->getAllocationSize(), $sequence->getInitialValue());
                }
            }
        }
    }

    /**
     * By the default value of the column. A sequence need not be owned by the column that uses it.
     *
     * @return string|null as Doctrine lists it: without the schema "public"
     */
    private function findSequence(
        string $tableName,
        string $columnName
    ): ?string {
        $sequence = $this->connection->fetchNumeric(
            <<<'SQL'
                SELECT sequence_schema.nspname, sequence.relname
                FROM pg_attrdef column_default
                INNER JOIN pg_attribute table_column
                    ON table_column.attrelid = column_default.adrelid AND table_column.attnum = column_default.adnum
                INNER JOIN pg_depend dependency
                    ON dependency.classid = 'pg_attrdef'::regclass AND dependency.objid = column_default.oid
                    AND dependency.refclassid = 'pg_class'::regclass
                INNER JOIN pg_class sequence ON sequence.oid = dependency.refobjid AND sequence.relkind = 'S'
                INNER JOIN pg_namespace sequence_schema ON sequence_schema.oid = sequence.relnamespace
                WHERE column_default.adrelid = to_regclass(:table_name) AND table_column.attname = :column_name
                SQL,
            ['table_name' => $tableName, 'column_name' => $columnName]
        );
        if ($sequence === false) {
            return null;
        }

        [$schemaName, $sequenceName] = $sequence;

        return $schemaName === 'public' ? $sequenceName : $schemaName . '.' . $sequenceName;
    }

    /**
     * Doctrine reads a column back as the type the database made of it: a text too long for VARCHAR as a long text, a date
     * with a time zone as one without if the database has no such type, and a numbered column of SQLite as an integer.
     */
    private function adaptTypes(Table $table): void
    {
        $platform = $this->connection->getDatabasePlatform();
        foreach ($table->getColumns() as $column) {
            $type = $column->getType();
            if (
                $type instanceof StringType
                && $column->getLength() !== null
                && $column->getLength() > $platform->getVarcharMaxLength()
            ) {
                $column->setType(Type::getType(Types::TEXT));
                $column->setLength(null);
            } elseif (
                $type instanceof DateTimeTzType
                && !$type instanceof DateTimeTzImmutableType
                && $platform->getDateTimeTzTypeDeclarationSQL([]) === $platform->getDateTimeTypeDeclarationSQL([])
            ) {
                $column->setType(Type::getType(Types::DATETIME_MUTABLE));
            } elseif ($platform instanceof SqlitePlatform && $column->getAutoincrement()) {
                $column->setType(Type::getType(Types::INTEGER));
            }
        }
    }
}
