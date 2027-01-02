<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Adoption;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Table;

/**
 * What {@see SchemaAdopter} found: the tables, columns and indexes a database lacks, and the definitions that differ
 * and are left as they are.
 */
final class AdoptionPlan
{
    /** @var array<string, Table> */
    private array $tables = [];

    /** @var list<array{table: Table, column: Column}> */
    private array $columns = [];

    /** @var list<array{table: Table, index: Index}> */
    private array $indexes = [];

    /** @var list<array{table: string, name: string, problem: string}> */
    private array $differences = [];

    /** @var list<array{table: Table, existingTable: Table, column: Column, length: int}> */
    private array $shortColumns = [];

    public function addTable(Table $table): void
    {
        $this->tables[$table->getObjectName()->getUnqualifiedName()->getValue()] = $table;
    }

    public function addColumn(
        Table $table,
        Column $column
    ): void {
        $this->columns[] = ['table' => $table, 'column' => $column];
    }

    public function addIndex(
        Table $table,
        Index $index
    ): void {
        $this->indexes[] = ['table' => $table, 'index' => $index];
    }

    public function addDifference(
        string $table,
        string $name,
        string $problem
    ): void {
        $this->differences[] = ['table' => $table, 'name' => $name, 'problem' => $problem];
    }

    /**
     * @param Column $column as it is in the existing table
     */
    public function addShortColumn(
        Table $table,
        Table $existingTable,
        Column $column,
        int $length
    ): void {
        $this->shortColumns[] = [
            'table' => $table,
            'existingTable' => $existingTable,
            'column' => $column,
            'length' => $length,
        ];
    }

    /**
     * @return array<string, Table>
     */
    public function getTables(): array
    {
        return $this->tables;
    }

    /**
     * @return list<array{table: Table, column: Column}>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /**
     * @return list<array{table: Table, index: Index}>
     */
    public function getIndexes(): array
    {
        return $this->indexes;
    }

    /**
     * @return list<array{table: string, name: string, problem: string}>
     */
    public function getDifferences(): array
    {
        return $this->differences;
    }

    /**
     * The columns that refuse a text the platform accepts. They are differences too, and are only changed on request.
     *
     * @return list<array{table: Table, existingTable: Table, column: Column, length: int}>
     */
    public function getShortColumns(): array
    {
        return $this->shortColumns;
    }

    /**
     * True when the database lacks nothing. Definitions that differ do not count: they are not changed without a request.
     */
    public function isEmpty(): bool
    {
        return $this->tables === [] && $this->columns === [] && $this->indexes === [];
    }
}
