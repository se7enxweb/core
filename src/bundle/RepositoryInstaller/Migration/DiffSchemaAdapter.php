<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\JsonType;

/**
 * Turns the declared schema into the one the connected database can have, so that a comparison with the database finds
 * the real differences only. Without it, every generated migration rebuilds complete tables, and on SQLite it makes the
 * "id" alone the key of tables that keep several versions of a row.
 *
 * For comparisons only: the installers create the schema as it is declared.
 *
 * @internal
 */
final readonly class DiffSchemaAdapter
{
    public function __construct(private Connection $connection) {}

    /**
     * @return Schema a copy
     */
    public function adapt(Schema $declaredSchema): Schema
    {
        $schema = clone $declaredSchema;
        $platform = $this->connection->getDatabasePlatform();
        foreach ($schema->getTables() as $table) {
            $this->adaptIndexLengths($table, $platform instanceof AbstractMySQLPlatform);
            if ($platform instanceof SQLitePlatform) {
                $this->adaptNumberedColumns($table);
                $this->adaptTypeComments($table);
            }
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
            && $this->connection->createSchemaManager()->tableExists($table->getName())
        ) {
            $column->setAutoincrement(true);
        }
    }

    /**
     * The migrations note the type of a JSON column in a comment, which Doctrine read until version 3. SQLite keeps it as
     * part of the table, so that a missing comment would rebuild it.
     */
    private function adaptTypeComments(Table $table): void
    {
        $columns = array_filter(
            $table->getColumns(),
            static fn (Column $column): bool => $column->getType() instanceof JsonType
        );
        $name = $table->getName();
        $schemaManager = $this->connection->createSchemaManager();
        if ($columns === [] || $name === '' || !$schemaManager->tableExists($name)) {
            return;
        }

        $existingTable = $schemaManager->introspectTableByQuotedName($name);
        foreach ($columns as $column) {
            if (
                $existingTable->hasColumn($column->getName())
                && $existingTable->getColumn($column->getName())->getComment() === '(DC2Type:json)'
            ) {
                $column->setComment('(DC2Type:json)');
            }
        }
    }
}
