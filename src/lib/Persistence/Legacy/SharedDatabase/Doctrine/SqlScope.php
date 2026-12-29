<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine;

use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;

/**
 * One SELECT, INSERT, UPDATE ... of a statement, with the tables its columns can belong to.
 *
 * @internal
 */
final class SqlScope
{
    public const int CLAUSE_OTHER = 0;
    public const int CLAUSE_SELECT = 1;
    public const int CLAUSE_FROM = 2;
    public const int CLAUSE_ORDER = 3;

    /** "status" is a renamed column of the content type tables; these have one of their own */
    private const array TABLES_WITH_STATUS = ['ibexa_content', 'ibexa_content_version', 'ibexa_dfs_file'];

    public int $clause = self::CLAUSE_OTHER;

    /** True for CREATE, ALTER and DROP, where "status status" is no column with an alias */
    public bool $isDefinition = false;

    public bool $isInsert = false;

    /** The INSERT this SELECT gives its rows to */
    public ?self $insert = null;

    /** The number of open parentheses that do not belong to a subquery */
    public int $depth = 0;

    /** @var array<string, string|self> alias or name => table of the platform, or a subquery */
    public array $tables = [];

    /** @var array<string, true> */
    public array $tableAliases = [];

    /** @var array<string, true> names given in the list of columns */
    public array $columnAliases = [];

    /** @var list<string|null> the table or alias of every "*", null for one without */
    public array $stars = [];

    public function __construct(
        public readonly ?self $parent = null
    ) {}

    /**
     * The name in the database of a renamed column, null for a column that has the same name or is unknown.
     */
    public function findStoredColumn(
        ExponentialNames $names,
        string $column,
        ?string $qualifier
    ): ?string {
        for ($scope = $this; $scope !== null; $scope = $scope->parent) {
            if ($qualifier !== null) {
                if (isset($scope->tables[$qualifier])) {
                    return self::findInTable($names, $scope->tables[$qualifier], $column);
                }

                continue;
            }

            $mayBeItsOwn = false;
            foreach ($scope->tables as $table) {
                $storedColumn = self::findInTable($names, $table, $column);
                if ($storedColumn !== null) {
                    return $storedColumn;
                }
                $mayBeItsOwn = $mayBeItsOwn || $table instanceof self || ($column === 'status' && (
                    in_array($table, self::TABLES_WITH_STATUS, true) || !isset($names->getTables()[$table])
                ));
            }
            if ($mayBeItsOwn) {
                // It has the same name in the database, and is not meant for a table of the query around this one
                return null;
            }
        }

        return $qualifier === null ? null : self::findInTable($names, $qualifier, $column);
    }

    /**
     * True for "ibexa_user" in "FROM ibexa_content ibexa_user": an alias keeps its name.
     */
    public function isTableAlias(string $name): bool
    {
        for ($scope = $this; $scope !== null; $scope = $scope->parent) {
            if (isset($scope->tables[$name])) {
                return isset($scope->tableAliases[$name]);
            }
        }

        return false;
    }

    /**
     * What the renamed columns behind every "*" are called.
     *
     * @return array<string, string> stored column => platform column
     */
    public function getStarColumns(ExponentialNames $names): array
    {
        $columns = [];
        foreach ($this->stars as $qualifier) {
            foreach ($qualifier === null ? $this->tables : [$this->tables[$qualifier] ?? $qualifier] as $table) {
                $columns += $table instanceof self
                    ? $table->getStarColumns($names)
                    : array_flip($names->getRenamedColumns($table));
            }
        }

        return $columns;
    }

    private static function findInTable(
        ExponentialNames $names,
        string | self $table,
        string $column
    ): ?string {
        if (!$table instanceof self) {
            return $names->getRenamedColumns($table)[$column] ?? null;
        }

        $storedColumn = array_search($column, $table->getStarColumns($names), true);

        return $storedColumn === false ? null : $storedColumn;
    }
}
