<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database\Copy;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Table;

/**
 * A table of the new database, in the steps it is made in: indexes and foreign keys come after the rows.
 *
 * @internal
 */
final readonly class CopiedTable
{
    /**
     * @param non-empty-string $name
     * @param Table $table with its primary key and unique indexes; on SQLite with the foreign keys too
     * @param list<Index> $indexes empty on SQLite for a table with foreign keys
     * @param list<ForeignKeyConstraint> $foreignKeys empty on SQLite
     */
    public function __construct(
        public string $name,
        public Table $table,
        public array $indexes,
        public array $foreignKeys
    ) {}

    /**
     * @return non-empty-list<string>
     */
    public function getColumnNames(): array
    {
        /** @var non-empty-list<string> */
        return array_map(
            static fn (Column $column): string => $column->getObjectName()->getIdentifier()->getValue(),
            array_values($this->table->getColumns())
        );
    }

    /**
     * The column the database numbers itself, null when there is none.
     */
    public function getNumberedColumn(): ?string
    {
        foreach ($this->table->getColumns() as $column) {
            if ($column->getAutoincrement()) {
                return $column->getObjectName()->getIdentifier()->getValue();
            }
        }

        return null;
    }
}
