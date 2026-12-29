<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine;

/**
 * Finds the renamed tables and the columns that may be renamed in the tokens of a statement, and the query each of
 * them belongs to.
 *
 * @internal
 */
final class SqlStructureReader
{
    /** A column can follow one of these names. After any other name it is an alias. */
    private const array BEFORE_COLUMN = [
        'select', 'distinct', 'all', 'where', 'and', 'or', 'not', 'on', 'by', 'having', 'set', 'when', 'then', 'else',
        'case', 'in', 'like', 'ilike', 'between', 'is', 'returning', 'using', 'xor', 'div', 'mod', 'any', 'some',
        'escape', 'binary', 'top', 'limit', 'offset', 'from', 'interval', 'regexp', 'rlike',
    ];

    /** A name that follows a table is its alias, unless it is one of these */
    private const array AFTER_TABLE = [
        'connect', 'cross', 'default', 'except', 'fetch', 'for', 'force', 'full', 'group', 'having', 'ignore', 'inner',
        'intersect', 'join', 'left', 'limit', 'minus', 'natural', 'offset', 'on', 'option', 'order', 'outer', 'output',
        'partition', 'read', 'returning', 'right', 'select', 'set', 'start', 'straight_join', 'tablesample', 'union',
        'use', 'using', 'values', 'when', 'where', 'window', 'with', 'write',
    ];

    /** Words that can stand between "FROM", "INTO", "TABLE" ... and the name of the table */
    private const array BEFORE_TABLE = ['concurrently', 'exists', 'if', 'ignore', 'lateral', 'not', 'only', 'table'];

    /** What can follow the last column of a list */
    private const array AFTER_COLUMNS = [
        'except', 'fetch', 'for', 'from', 'intersect', 'into', 'limit', 'minus', 'order', 'union', 'where',
    ];

    /** @var list<array{string, string}> */
    private array $tokens;

    /** @var array<string, string> */
    private array $tables;

    /** @var array<string, true> */
    private array $columns;

    private SqlStructure $structure;

    private SqlScope $scope;

    /** @var list<array{outer: SqlScope, inner: SqlScope|null, isTable: bool}> one for each open parenthesis */
    private array $parentheses = [];

    /** True when the name of a table comes next */
    private bool $isTableNext = false;

    /** The table "REFERENCES" just named: the columns in the parentheses after it are its own */
    private ?string $referencedTable = null;

    private bool $isIndexDefinition = false;

    /** Position of the token before the current one, spaces and comments left out */
    private ?int $previous = null;

    /**
     * @param list<array{string, string}> $tokens
     * @param array<string, string> $tables the keys are the tables to find
     * @param array<string, true> $columns the keys are the columns to find
     */
    public function __construct(
        array $tokens,
        array $tables,
        array $columns
    ) {
        $this->tokens = $tokens;
        $this->tables = $tables;
        $this->columns = $columns;
        $this->structure = new SqlStructure();
        $this->startStatement();
    }

    public function read(): SqlStructure
    {
        $position = $this->getNext(-1);
        while ($position !== null) {
            $last = match ($this->tokens[$position][0]) {
                SqlTokenizer::NAME => $this->readName($position),
                SqlTokenizer::QUOTED_NAME => $this->readQuotedName($position),
                SqlTokenizer::OTHER => $this->readCharacter($position),
                default => $position,
            };
            $this->previous = $last;
            $position = $this->getNext($last);
        }

        return $this->structure;
    }

    private function startStatement(): void
    {
        $this->scope = new SqlScope();
        $this->structure->outermost[] = $this->scope;
        $this->parentheses = [];
        $this->isTableNext = false;
        $this->referencedTable = null;
        $this->isIndexDefinition = false;
        $this->previous = null;
    }

    /**
     * @return int the last token that was read
     */
    private function readCharacter(int $position): int
    {
        switch ($this->tokens[$position][1]) {
            case '(':
                $this->openParenthesis($position);
                break;
            case ')':
                return $this->closeParenthesis($position);
            case ',':
                $this->isTableNext = $this->scope->clause === SqlScope::CLAUSE_FROM && $this->scope->depth === 0;
                break;
            case '*':
                $this->readStar($position);
                break;
            case ';':
                $this->startStatement();
                break;
        }

        return $position;
    }

    private function openParenthesis(int $position): void
    {
        $inner = null;
        if (in_array($this->getKeyword($this->getNext($position)), ['select', 'with'], true)) {
            $inner = new SqlScope($this->scope);
        } elseif ($this->referencedTable !== null) {
            $inner = new SqlScope();
            $inner->isDefinition = true;
            $inner->tables[$this->referencedTable] = $this->referencedTable;
        }

        $this->parentheses[] = ['outer' => $this->scope, 'inner' => $inner, 'isTable' => $this->isTableNext];
        $this->referencedTable = null;
        if ($inner === null) {
            // "FROM (a JOIN b ...)": the table is still to come
            ++$this->scope->depth;
        } else {
            $this->isTableNext = false;
            $this->scope = $inner;
        }
    }

    private function closeParenthesis(int $position): int
    {
        $this->isTableNext = false;
        $parenthesis = array_pop($this->parentheses);
        if ($parenthesis === null) {
            return $position;
        }

        $this->scope = $parenthesis['outer'];
        if ($parenthesis['inner'] === null) {
            --$this->scope->depth;

            return $position;
        }
        if (!$parenthesis['isTable']) {
            return $position;
        }

        $alias = $this->findTableAlias($position);
        $this->scope->tables[$alias === null ? '(' . $position : $this->getName($alias)] = $parenthesis['inner'];

        return $alias ?? $position;
    }

    private function readStar(int $position): void
    {
        if (!$this->isInSelectedColumns() || !$this->isEndOfColumn($this->getNext($position))) {
            return;
        }
        if ($this->isCharacter($this->previous, '.')) {
            $qualifier = $this->getPrevious($this->previous);
            if ($qualifier !== null) {
                $this->scope->stars[] = $this->getName($qualifier);
            }
        } elseif ($this->isStartOfColumn($this->previous)) {
            $this->scope->stars[] = null;
        }
    }

    private function readQuotedName(int $position): int
    {
        return $this->isTableNext ? $this->readTable($position) : $this->readColumn($position);
    }

    private function readName(int $position): int
    {
        if ($this->isCharacter($this->previous, '.')) {
            return $this->readColumn($position);
        }

        $keyword = $this->getKeyword($position);
        if ($this->isTableNext) {
            if (in_array($keyword, self::BEFORE_TABLE, true)) {
                return $position;
            }
            if (!in_array($keyword, ['set', 'select', 'values'], true)) {
                return $this->readTable($position);
            }
            $this->isTableNext = false;
        }

        $scope = $this->scope;
        switch ($keyword) {
            case 'create':
            case 'alter':
            case 'drop':
            case 'truncate':
                if ($this->previous === null) {
                    $scope->isDefinition = true;
                }
                break;
            case 'index':
                $this->isIndexDefinition = $this->isIndexDefinition || ($scope->isDefinition && $scope->tables === []);
                break;
            case 'table':
                $this->isTableNext = $scope->isDefinition && $scope->tables === [];
                break;
            case 'references':
                $this->isTableNext = $scope->isDefinition;
                break;
            case 'on':
                $this->isTableNext = $this->isIndexDefinition && $scope->tables === [];
                break;
            case 'select':
                if ($scope->isInsert) {
                    $this->scope = new SqlScope($scope->parent);
                    $this->scope->insert = $scope;
                }
                $this->scope->clause = SqlScope::CLAUSE_SELECT;
                break;
            case 'union':
            case 'intersect':
            case 'except':
            case 'minus':
                $next = $this->getNext($position);
                if (
                    in_array($this->getKeyword($next), ['all', 'distinct', 'select'], true)
                    || $this->isCharacter($next, '(')
                ) {
                    $this->scope = new SqlScope($scope->parent);
                    $this->scope->insert = $scope->insert;
                }
                break;
            case 'from':
                // Not in "SUBSTRING(a FROM 2)" and "a IS DISTINCT FROM b"
                if ($scope->depth === 0 && $this->getKeyword($this->previous) !== 'distinct') {
                    $scope->clause = SqlScope::CLAUSE_FROM;
                    $this->isTableNext = true;
                }
                break;
            case 'join':
            case 'straight_join':
                $this->isTableNext = true;
                break;
            case 'into':
                $scope->isInsert = true;
                $this->isTableNext = true;
                break;
            case 'using':
                // Not in "JOIN a USING (id)"
                $next = $this->getNext($position);
                $this->isTableNext = !$scope->isDefinition
                    && (!$this->isCharacter($next, '(')
                        || $this->getKeyword($this->getNext((int)$next)) === 'select');
                break;
            case 'update':
                $this->readUpdate();
                break;
            case 'conflict':
            case 'duplicate':
                $this->returnToInsert();
                break;
            case 'set':
            case 'where':
            case 'limit':
            case 'window':
            case 'values':
                $this->startClause(SqlScope::CLAUSE_OTHER);
                break;
            case 'group':
            case 'having':
            case 'order':
                $this->startClause(SqlScope::CLAUSE_ORDER);
                break;
            case 'returning':
                $this->returnToInsert();
                $this->startClause(SqlScope::CLAUSE_SELECT);
                break;
            case 'as':
                return $this->readAlias($position);
            default:
                return $this->readColumn($position);
        }

        return $position;
    }

    private function startClause(int $clause): void
    {
        if ($this->scope->depth === 0) {
            $this->scope->clause = $clause;
        }
    }

    private function readUpdate(): void
    {
        // Not in "FOR UPDATE", "ON UPDATE CASCADE", "ON DUPLICATE KEY UPDATE" and "DO UPDATE"
        if (in_array($this->getKeyword($this->previous), ['for', 'on', 'key', 'do'], true)) {
            return;
        }

        $this->scope->clause = SqlScope::CLAUSE_FROM;
        $this->isTableNext = true;
    }

    /**
     * "INSERT ... SELECT ... ON CONFLICT (status)" names a column of the table of the INSERT again.
     */
    private function returnToInsert(): void
    {
        $this->scope = $this->scope->insert ?? $this->scope;
    }

    private function readAlias(int $position): int
    {
        $alias = $this->getNext($position);
        if ($alias === null || !$this->isName($alias) || in_array($this->getKeyword($alias), ['select', 'with'], true)) {
            return $position;
        }
        if ($this->isInSelectedColumns()) {
            $this->scope->columnAliases[$this->getName($alias)] = true;
        }

        return $alias;
    }

    /**
     * @return int the last token that was read
     */
    private function readTable(int $position): int
    {
        $this->isTableNext = false;
        // A table can be named with its database or schema
        while (
            $this->isCharacter($point = $this->getNext($position), '.')
            && $this->isName($name = $this->getNext((int)$point))
        ) {
            $position = (int)$name;
        }

        $table = $this->getName($position);
        if (isset($this->tables[$table])) {
            $this->structure->tables[$position] = $table;
        }
        if ($this->getKeyword($this->previous) === 'references') {
            $this->referencedTable = $table;

            return $position;
        }

        $alias = $this->scope->isDefinition ? null : $this->findTableAlias($position);
        if ($alias === null) {
            $this->scope->tables[$table] = $table;

            return $position;
        }

        $this->scope->tables[$this->getName($alias)] = $table;
        $this->scope->tableAliases[$this->getName($alias)] = true;

        return $alias;
    }

    /**
     * @param int $position the name of the table or the end of the subquery
     */
    private function findTableAlias(int $position): ?int
    {
        $next = $this->getNext($position);
        $keyword = $this->getKeyword($next);
        if ($keyword === 'as') {
            $next = $this->getNext((int)$next);

            return $this->isName($next) ? $next : null;
        }

        return $this->isName($next) && !in_array($keyword, self::AFTER_TABLE, true) ? $next : null;
    }

    /**
     * Reads a name that is no keyword known here: a column, an alias, a function, or a table somewhere else.
     *
     * @return int the last token that was read
     */
    private function readColumn(int $position): int
    {
        $name = $this->getName($position);
        $next = $this->getNext($position);
        if (isset($this->tables[$name])) {
            if ($this->isCharacter($next, '.')) {
                $this->structure->qualifiers[] = [$position, $this->scope, $name];
            } elseif ($this->scope->isDefinition && !$this->isCharacter($this->previous, '.')) {
                $this->structure->tables[$position] = $name;
            }

            return $position;
        }
        if (!isset($this->columns[$name]) || $this->isCharacter($next, '.')) {
            return $position;
        }
        if ($this->isCharacter($next, '(') && !$this->scope->isDefinition) {
            return $position;
        }

        $qualifier = null;
        $start = $position;
        if ($this->isCharacter($this->previous, '.')) {
            $start = $this->getPrevious($this->previous);
            if ($start === null) {
                return $position;
            }
            $qualifier = $this->getName($start);
        } elseif ($this->isAliasPosition()) {
            $this->scope->columnAliases[$name] = true;

            return $position;
        } elseif ($this->scope->clause === SqlScope::CLAUSE_ORDER && isset($this->scope->columnAliases[$name])) {
            return $position;
        }

        $this->structure->columns[] = [
            $position,
            $this->scope,
            $name,
            $qualifier,
            $this->isInSelectedColumns()
                && $this->isStartOfColumn($qualifier === null ? $this->previous : $this->getPrevious($start))
                && $this->isEndOfColumn($next),
        ];

        return $position;
    }

    /**
     * "COUNT(*) status", "a.version status": an alias without AS.
     */
    private function isAliasPosition(): bool
    {
        if ($this->previous === null || !$this->isInSelectedColumns()) {
            return false;
        }

        [$type, $text] = $this->tokens[$this->previous];

        return match ($type) {
            SqlTokenizer::NAME => !in_array(strtolower($text), self::BEFORE_COLUMN, true),
            SqlTokenizer::OTHER => $text === ')' || ctype_digit($text[0]),
            default => true,
        };
    }

    private function isInSelectedColumns(): bool
    {
        return $this->scope->clause === SqlScope::CLAUSE_SELECT && $this->scope->depth === 0;
    }

    private function isStartOfColumn(?int $previous): bool
    {
        return $this->isCharacter($previous, ',')
            || in_array($this->getKeyword($previous), ['select', 'distinct', 'all', 'returning'], true);
    }

    private function isEndOfColumn(?int $next): bool
    {
        return $next === null
            || $this->isCharacter($next, ',')
            || $this->isCharacter($next, ')')
            || $this->isCharacter($next, ';')
            || in_array($this->getKeyword($next), self::AFTER_COLUMNS, true);
    }

    private function isName(?int $position): bool
    {
        return $position !== null
            && in_array($this->tokens[$position][0], [SqlTokenizer::NAME, SqlTokenizer::QUOTED_NAME], true);
    }

    private function isCharacter(
        ?int $position,
        string $character
    ): bool {
        return $position !== null && $this->tokens[$position] === [SqlTokenizer::OTHER, $character];
    }

    /**
     * The lower-case name without its quotes.
     */
    private function getName(int $position): string
    {
        [$type, $text] = $this->tokens[$position];

        return strtolower($type === SqlTokenizer::QUOTED_NAME ? substr($text, 1, -1) : $text);
    }

    private function getKeyword(?int $position): ?string
    {
        return $position !== null && $this->tokens[$position][0] === SqlTokenizer::NAME
            ? strtolower($this->tokens[$position][1])
            : null;
    }

    private function getNext(int $position): ?int
    {
        do {
            ++$position;
        } while (isset($this->tokens[$position]) && $this->tokens[$position][0] === SqlTokenizer::SPACE);

        return isset($this->tokens[$position]) ? $position : null;
    }

    private function getPrevious(?int $position): ?int
    {
        if ($position === null) {
            return null;
        }
        do {
            --$position;
        } while ($position >= 0 && $this->tokens[$position][0] === SqlTokenizer::SPACE);

        return $position >= 0 ? $position : null;
    }
}
