<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\IntegerType;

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
    public function __construct(private readonly Connection $connection) {}

    /**
     * @return Schema a copy
     */
    public function adapt(Schema $declaredSchema): Schema
    {
        $schema = clone $declaredSchema;
        $platform = $this->connection->getDatabasePlatform();
        foreach ($schema->getTables() as $table) {
            $this->adaptIndexLengths($table, $platform instanceof AbstractMySQLPlatform);
            if ($platform instanceof SqlitePlatform) {
                $this->adaptNumberedColumns($table);
            }
        }

        if ($platform instanceof PostgreSQLPlatform) {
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
                    static fn (int | string | null $length): ?int => $length === null ? null : (int)$length,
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
     */
    private function adaptNumberedColumns(Table $table): void
    {
        $key = $table->getPrimaryKey()?->getColumns() ?? [];
        if (count($key) !== 1) {
            foreach ($table->getColumns() as $column) {
                $column->setAutoincrement(false);
            }

            return;
        }

        $column = $table->getColumn($key[0]);
        if (
            $column->getType() instanceof IntegerType
            && !$column->getAutoincrement()
            && $this->connection->createSchemaManager()->tablesExist([$table->getName()])
        ) {
            $column->setAutoincrement(true);
        }
    }

    /**
     * Doctrine knows that a sequence belongs to a column only if that column is the whole key and the sequence is in the
     * schema "public". The others would be extra sequences, and dropping them would leave the column without numbers.
     */
    private function addSequencesOfNumberedColumns(Schema $schema): void
    {
        $schemaManager = $this->connection->createSchemaManager();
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
                if (str_starts_with($name, $currentSchema)) {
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
}
