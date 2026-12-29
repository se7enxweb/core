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
     * True when the database lacks nothing. Definitions that differ do not count: they are never changed.
     */
    public function isEmpty(): bool
    {
        return $this->tables === [] && $this->columns === [] && $this->indexes === [];
    }
}
