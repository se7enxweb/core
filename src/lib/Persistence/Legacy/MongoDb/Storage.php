<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb;

use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\Exception\MissingValueException;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionConflictException;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionTooLongException;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use InvalidArgumentException;
use Throwable;

/**
 * Rows of the platform's tables in the collections of Exponential.
 *
 * The gateways speak of tables and columns by the names of the platform. Names, types, defaults and new ids are
 * settled here, so a gateway cannot store a value in a form Exponential would not find again.
 *
 * A filter is a list of conditions that must all be met: column => value, or column => [operator => value] with the
 * operators in, notIn, not, gt, gte, lt, lte, prefix, contains, bits (one of the bits is set), sameAs and differsFrom
 * (another column of the row), ids (integers just read from the database), sameText and containsText (upper and lower
 * case count as the same), like and likeText (the parts of a text, anything may stand between two of them). The keys
 * "and", "or" and "nor" take a list of filters of which all, one or none must be met.
 *
 * A method that reads more than once does so in readAtOnce(), or says in a comment why it does not have to.
 */
final class Storage
{
    /** MongoDB refuses a query of more than 16 MB. One with so many ids takes about 11 MB */
    public const MOST_IDS = 1000000;

    private const READ_ATTEMPTS = 10;
    private const READ_WAIT_MICROSECONDS = 50000;

    private const COMPARISONS = ['gt' => '$gt', 'gte' => '$gte', 'lt' => '$lt', 'lte' => '$lte'];

    /** @var Connection */
    private $connection;

    /** @var CollectionDefinitions */
    private $definitions;

    /** @var IdGenerator */
    private $idGenerator;

    /** @var ExponentialNames */
    private $names;

    public function __construct(
        Connection $connection,
        CollectionDefinitions $definitions,
        IdGenerator $idGenerator,
        ExponentialNames $names
    ) {
        $this->connection = $connection;
        $this->definitions = $definitions;
        $this->idGenerator = $idGenerator;
        $this->names = $names;
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    /**
     * Several reads that belong together see the database as it was at one moment, as one query with joins does in SQL.
     *
     * Another program can store a change between two of them. A policy and its limitations, for example, have to come
     * from the same moment.
     *
     * Reads in an open transaction have this already. Otherwise a transaction is opened for them. When the database
     * ends it, everything is read again; a mixed answer is never given.
     *
     * @template T
     *
     * @param callable(): T $read must not write
     *
     * @return T
     */
    public function readAtOnce(callable $read)
    {
        if ($this->connection->isTransactionActive()) {
            return $read();
        }

        for ($attempt = 1; ; ++$attempt) {
            try {
                $this->connection->beginTransaction();
                $answer = $read();
                // MongoDB promises one moment only for a transaction that is committed
                $this->connection->commit();

                return $answer;
            } catch (Throwable $e) {
                if ($this->connection->isTransactionActive()) {
                    $this->connection->rollBack();
                }
                if (
                    !$e instanceof TransactionConflictException
                    || $e instanceof TransactionTooLongException
                    || $attempt === self::READ_ATTEMPTS
                ) {
                    throw $e;
                }
            }

            usleep(self::READ_WAIT_MICROSECONDS);
        }
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, int> $order column => 1 or -1
     *
     * @return array<int, array<string, mixed>> complete rows
     */
    public function find(
        string $table,
        array $filter = [],
        array $order = [],
        int $offset = 0,
        int $limit = 0
    ): array {
        $options = [];
        foreach ($order as $column => $direction) {
            $options['sort'][$this->names->getStoredColumn($table, $column)] = $direction;
        }
        if ($offset > 0) {
            $options['skip'] = $offset;
        }
        if ($limit > 0) {
            $options['limit'] = $limit;
        }

        $rows = [];
        $documents = $this->connection->find($this->getCollection($table), $this->getQuery($table, $filter), $options);
        foreach ($documents as $document) {
            $rows[] = $this->toRow($table, $document);
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, int> $order
     *
     * @return array<string, mixed>|null
     */
    public function findOne(
        string $table,
        array $filter,
        array $order = []
    ): ?array {
        return $this->find($table, $filter, $order, 0, 1)[0] ?? null;
    }

    /**
     * The values of one column, without reading the rest of the rows.
     *
     * @param array<string, mixed> $filter
     *
     * @return array<int, mixed>
     */
    public function findColumn(
        string $table,
        string $column,
        array $filter = []
    ): array {
        return array_column($this->findColumns($table, [$column], $filter), $column);
    }

    /**
     * Some columns only, for tables with long texts.
     *
     * @param string[] $columns
     * @param array<string, mixed> $filter
     * @param array<string, int> $order column => 1 or -1
     *
     * @return array<int, array<string, mixed>>
     */
    public function findColumns(
        string $table,
        array $columns,
        array $filter = [],
        array $order = [],
        int $limit = 0
    ): array {
        $collection = $this->getCollection($table);
        $defaults = $this->definitions->getDefaults($collection);
        $fields = [];
        foreach ($columns as $column) {
            $fields[$column] = $this->names->getStoredColumn($table, $column);
        }
        $options = ['projection' => array_fill_keys(array_values($fields), 1)];
        foreach ($order as $column => $direction) {
            $options['sort'][$this->names->getStoredColumn($table, $column)] = $direction;
        }
        if ($limit > 0) {
            $options['limit'] = $limit;
        }

        // Each row takes the place of its document, as a long list would otherwise be in memory twice
        $rows = $this->connection->find($collection, $this->getQuery($table, $filter), $options);
        for ($i = 0, $number = count($rows); $i < $number; ++$i) {
            $document = $rows[$i];
            $row = [];
            foreach ($fields as $column => $field) {
                $row[$column] = array_key_exists($field, $document)
                    ? $this->toPlatformValue(
                        $table,
                        $column,
                        $this->definitions->toStored($collection, $field, $document[$field])
                    )
                    : $defaults[$field];
            }
            $rows[$i] = $row;
        }

        return $rows;
    }

    /**
     * The different values of these columns that more than $moreThan rows share.
     *
     * @param string[] $columns
     * @param array<string, mixed> $filter
     *
     * @return array<int, array<string, mixed>>
     */
    public function findGroups(
        string $table,
        array $columns,
        array $filter,
        int $moreThan,
        int $limit = 0
    ): array {
        $collection = $this->getCollection($table);
        $defaults = $this->definitions->getDefaults($collection);
        $key = [];
        foreach ($columns as $column) {
            $field = $this->names->getStoredColumn($table, $column);
            $key[$column] = ['$ifNull' => ['$' . $field, $defaults[$field]]];
        }
        $pipeline = [
            ['$match' => (object)$this->getQuery($table, $filter)],
            ['$group' => ['_id' => $key, 'rows' => ['$sum' => 1]]],
            ['$match' => ['rows' => ['$gt' => $moreThan]]],
            ['$sort' => ['_id' => 1]],
        ];
        if ($limit > 0) {
            $pipeline[] = ['$limit' => $limit];
        }

        return array_map(static function (array $group): array {
            return (array)$group['_id'];
        }, $this->connection->aggregate($collection, $pipeline, ['allowDiskUse' => true]));
    }

    /**
     * How many bytes the rows take that share a value of an integer column.
     *
     * @param array<string, mixed> $filter
     *
     * @return array<int, int> bytes by value
     */
    public function findSizes(
        string $table,
        string $column,
        array $filter
    ): array {
        $sizes = [];
        foreach ($this->connection->aggregate($this->getCollection($table), [
            ['$match' => (object)$this->getQuery($table, $filter)],
            ['$group' => [
                '_id' => '$' . $this->names->getStoredColumn($table, $column),
                'bytes' => ['$sum' => ['$bsonSize' => '$$ROOT']],
            ]],
        ]) as $group) {
            $sizes[(int)$group['_id']] = (int)$group['bytes'];
        }

        return $sizes;
    }

    /**
     * @param array<string, mixed> $filter
     */
    public function count(
        string $table,
        array $filter = []
    ): int {
        return $this->connection->count($this->getCollection($table), $this->getQuery($table, $filter));
    }

    /**
     * The numbers in a column. The table may be one that no installed package declares, or not exist.
     *
     * @param array<string, string[]> $only column => texts: counts only the rows with one of them, spelled as they are
     *        stored
     *
     * @return array<int, array{0: int, 1: int}> each number and how many rows have it
     */
    public function countValues(
        string $table,
        string $column,
        array $only = []
    ): array {
        $collection = $this->getCollection($table);
        $field = $this->names->getStoredColumn($table, $column);
        $default = $this->definitions->has($collection)
            ? $this->definitions->getDefaults($collection)[$field]
            : null;
        $match = [];
        foreach ($only as $name => $texts) {
            $match[$this->names->getStoredColumn($table, $name)] = ['$in' => $texts];
        }
        $groups = $this->connection->aggregate($collection, [
            ['$match' => (object)$match],
            ['$group' => ['_id' => ['$ifNull' => ['$' . $field, $default]], 'rows' => ['$sum' => 1]]],
        ]);

        return array_map(
            static function (array $group): array {
                return [(int)$group['_id'], (int)$group['rows']];
            },
            $groups
        );
    }

    /**
     * For a table that only some installations have. A query on a missing one gives no rows and no error.
     */
    public function hasTable(string $table): bool
    {
        return in_array($this->getCollection($table), $this->connection->listCollections(), true);
    }

    /**
     * @param array<string, mixed> $row columns that are left out get their default
     *
     * @return int|null the new id, null when the table has no column for one
     */
    public function insert(
        string $table,
        array $row
    ): ?int {
        $collection = $this->getCollection($table);
        $document = $this->toDocument($table, $row) + $this->definitions->getDefaults($collection);

        $id = null;
        $counter = $this->definitions->getCounterField($collection);
        if ($counter !== null) {
            if ($document[$counter] === null) {
                $document[$counter] = $this->idGenerator->next($collection, $counter);
            } else {
                $this->idGenerator->notice($collection, $counter, $document[$counter]);
            }
            $id = $document[$counter];
        }
        $this->connection->insert($collection, $document);

        return $id;
    }

    /**
     * An id nobody else gets, for rows whose id has to be known before they are written.
     */
    public function getNextId(string $table): int
    {
        $collection = $this->getCollection($table);
        $counter = $this->definitions->getCounterField($collection);
        if ($counter === null) {
            throw new InvalidArgumentException(sprintf('The rows of "%s" have no id', $table));
        }

        return $this->idGenerator->next($collection, $counter);
    }

    /**
     * Many rows in one call. Rows without an id get one.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public function insertAll(
        string $table,
        array $rows
    ): void {
        if ($rows === []) {
            return;
        }
        $collection = $this->getCollection($table);
        $counter = $this->definitions->getCounterField($collection);
        $ids = $counter === null ? [] : $this->idGenerator->reserve($collection, $counter, count($rows));

        $defaults = $this->definitions->getDefaults($collection);
        $documents = [];
        foreach (array_values($rows) as $i => $row) {
            $document = $this->toDocument($table, $row) + $defaults;
            if ($counter !== null) {
                if ($document[$counter] !== null) {
                    throw new InvalidArgumentException(sprintf('The rows of "%s" get their id here', $table));
                }
                $document[$counter] = $ids[$i];
            }
            $documents[] = $document;
        }
        $this->connection->insertMany($collection, $documents);
    }

    /**
     * Only the given columns are written, so fields the platform does not know stay as they are.
     *
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $values
     */
    public function update(
        string $table,
        array $filter,
        array $values
    ): int {
        return $this->connection->update(
            $this->getCollection($table),
            $this->getQuery($table, $filter),
            ['$set' => $this->toDocument($table, $values)]
        );
    }

    /**
     * Many different changes in one call.
     *
     * @param array<int, array{array<string, mixed>, array<string, mixed>}> $updates filter and values of each change
     */
    public function updateEach(
        string $table,
        array $updates
    ): int {
        $changes = [];
        foreach ($updates as list($filter, $values)) {
            $changes[] = [$this->getQuery($table, $filter), ['$set' => $this->toDocument($table, $values)]];
        }

        return $this->connection->updateEach($this->getCollection($table), $changes);
    }

    /**
     * @param array<string, mixed> $filter
     */
    public function increment(
        string $table,
        array $filter,
        string $column,
        int $by
    ): int {
        return $this->connection->update(
            $this->getCollection($table),
            $this->getQuery($table, $filter),
            ['$inc' => [$this->names->getStoredColumn($table, $column) => $by]]
        );
    }

    /**
     * Sets the bits of $bits in the column, or keeps only these.
     *
     * @param array<string, mixed> $filter
     * @param string $operation "or" or "and"
     */
    public function updateBits(
        string $table,
        array $filter,
        string $column,
        string $operation,
        int $bits
    ): int {
        return $this->connection->update(
            $this->getCollection($table),
            $this->getQuery($table, $filter),
            ['$bit' => [$this->names->getStoredColumn($table, $column) => [$operation => $bits]]]
        );
    }

    /**
     * Makes sure that no other transaction changes these rows before this one ends. Waits for another that did,
     * when this one has written nothing yet; otherwise one of the two is refused.
     *
     * MongoDB has no SELECT ... FOR UPDATE. A write is needed, and writing the same value again does nothing. So the
     * number is written in its other form, 32 or 64 bits wide, which every reader takes for the same number.
     *
     * @param array<string, mixed> $filter
     * @param string $column a column with an integer
     */
    public function lock(
        string $table,
        array $filter,
        string $column
    ): void {
        $field = $this->names->getStoredColumn($table, $column);
        $path = '$' . $field;
        $this->connection->updateWhenFree(
            $this->getCollection($table),
            $this->getQuery($table, $filter),
            [['$set' => [$field => ['$cond' => [
                ['$eq' => [['$type' => $path], 'int']],
                ['$toLong' => $path],
                ['$toInt' => $path],
            ]]]]]
        );
    }

    /**
     * @param array<string, mixed> $filter
     */
    public function delete(
        string $table,
        array $filter
    ): int {
        if ($filter === []) {
            throw new InvalidArgumentException(sprintf('Refused to delete every row of "%s"', $table));
        }

        return $this->connection->delete($this->getCollection($table), $this->getQuery($table, $filter));
    }

    public function deleteAll(string $table): int
    {
        return $this->connection->delete($this->getCollection($table), []);
    }

    public function getCollection(string $table): string
    {
        return $this->names->getStoredTable($table);
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    public function toRow(
        string $table,
        array $document
    ): array {
        $row = [];
        foreach ($this->definitions->toRow($this->getCollection($table), $document) as $field => $value) {
            $column = $this->names->getPlatformColumn($table, $field);
            $row[$column] = $this->toPlatformValue($table, $column, $value);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     *
     * @throws MissingValueException where SQL refuses NULL
     */
    public function toDocument(
        string $table,
        array $row
    ): array {
        $collection = $this->getCollection($table);
        $document = [];
        foreach ($row as $column => $value) {
            $field = $this->names->getStoredColumn($table, $column);
            if ($value === null && !$this->definitions->allowsNull($collection, $field)) {
                throw MissingValueException::create($collection, $field);
            }
            $document[$field] = $this->definitions->toStored(
                $collection,
                $field,
                $this->toStoredValue($table, $column, $value)
            );
        }

        return $document;
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array<string, mixed>
     */
    public function getQuery(
        string $table,
        array $filter
    ): array {
        $number = $this->countIds($filter);
        if ($number > self::MOST_IDS) {
            throw TooManyIdsException::create($number, self::MOST_IDS);
        }

        $conditions = [];
        foreach ($filter as $column => $condition) {
            if (in_array($column, ['and', 'or', 'nor'], true)) {
                $filters = [];
                foreach ($condition as $part) {
                    $filters[] = (object)$this->getQuery($table, $part);
                }
                if ($filters !== []) {
                    $conditions[] = ['$' . $column => $filters];
                } elseif ($column === 'or') {
                    // Nothing to choose from is never met; MongoDB refuses an empty list
                    $conditions[] = ['_id' => ['$in' => []]];
                }
                continue;
            }
            $operations = is_array($condition) ? $condition : ['in' => [$condition]];
            foreach ($operations as $operator => $value) {
                $conditions[] = $this->getCondition($table, $column, (string)$operator, $value);
            }
        }

        if ($conditions === []) {
            return [];
        }

        return count($conditions) === 1 ? $conditions[0] : ['$and' => $conditions];
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function countIds(array $filter): int
    {
        $number = 0;
        foreach ($filter as $column => $condition) {
            if (in_array($column, ['and', 'or', 'nor'], true)) {
                foreach ($condition as $part) {
                    $number += $this->countIds($part);
                }
            } elseif (is_array($condition) && isset($condition['ids'])) {
                $number += count($condition['ids']);
            }
        }

        return $number;
    }

    /**
     * @param mixed $value
     *
     * @return array<string, mixed>
     */
    private function getCondition(
        string $table,
        string $column,
        string $operator,
        $value
    ): array {
        $collection = $this->getCollection($table);
        $field = $this->names->getStoredColumn($table, $column);

        if (isset(self::COMPARISONS[$operator])) {
            $stored = $this->definitions->toStored($collection, $field, $value);
            $comparison = [$field => [self::COMPARISONS[$operator] => $stored]];
            $default = $this->definitions->getDefaults($collection)[$field];

            return $default !== null && $this->compare($default, $operator, $stored)
                ? ['$or' => [$comparison, [$field => null]]]
                : $comparison;
        }

        switch ($operator) {
            case 'in':
                return [$field => ['$in' => $this->getEquivalentValues($table, $column, $value)]];
            case 'ids':
                // Integers that were just read from the database; there can be many thousands
                return [$field => ['$in' => $value]];
            case 'not':
            case 'notIn':
                $values = $this->getEquivalentValues($table, $column, $operator === 'not' ? [$value] : $value);
                if ($this->definitions->getDefaults($collection)[$field] === null) {
                    // In SQL a comparison with NULL is never true
                    $values[] = null;
                }

                return [$field => ['$nin' => $values]];
            case 'bits':
                return [$field => ['$bitsAnySet' => (int)$value]];
            case 'sameAs':
            case 'differsFrom':
                $other = $this->names->getStoredColumn($table, (string)$value);

                return ['$expr' => [$operator === 'sameAs' ? '$eq' : '$ne' => ['$' . $field, '$' . $other]]];
            case 'prefix':
                return [$field => ['$regex' => '^' . preg_quote((string)$value)]];
            case 'contains':
                return [$field => ['$regex' => preg_quote((string)$value)]];
            case 'sameText':
                return [$field => ['$regex' => '^' . preg_quote((string)$value) . '\\z', '$options' => 'i']];
            case 'like':
            case 'likeText':
                // The parts of the text; anything may stand between two of them
                $pattern = '^' . implode('.*', array_map('preg_quote', $value)) . '\\z';

                return [$field => ['$regex' => $pattern, '$options' => $operator === 'like' ? 's' : 'is']];
            case 'containsText':
                return [$field => ['$regex' => preg_quote((string)$value), '$options' => 'i']];
            default:
                throw new InvalidArgumentException(sprintf('The operator "%s" is not known', $operator));
        }
    }

    /**
     * @param array<int, mixed> $values
     *
     * @return array<int, mixed>
     */
    private function getEquivalentValues(
        string $table,
        string $column,
        array $values
    ): array {
        $collection = $this->getCollection($table);
        $field = $this->names->getStoredColumn($table, $column);
        $equivalent = [];
        foreach ($values as $value) {
            array_push($equivalent, ...$this->definitions->getEquivalentValues(
                $collection,
                $field,
                $this->toStoredValue($table, $column, $value)
            ));
        }

        return $equivalent;
    }

    /**
     * @param mixed $default
     * @param mixed $value
     */
    private function compare(
        $default,
        string $operator,
        $value
    ): bool {
        switch ($operator) {
            case 'gt':
                return $default > $value;
            case 'gte':
                return $default >= $value;
            case 'lt':
                return $default < $value;
            default:
                return $default <= $value;
        }
    }

    /**
     * The value as the database has it, for a comparison with a row that was read.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    public function toStoredValue(
        string $table,
        string $column,
        $value
    ) {
        if (!is_string($value)) {
            return $value;
        }
        if ($column === 'data_type_string') {
            return $this->names->getStoredFieldType($value);
        }

        return $table === 'ibexa_object_state_group' && $column === 'identifier'
            ? $this->names->getStoredObjectStateGroup($value)
            : $value;
    }

    /**
     * Identifiers of field types stay as they are stored: like those of the SQL gateways, they are resolved by the
     * callers of the gateways.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    private function toPlatformValue(
        string $table,
        string $column,
        $value
    ) {
        return is_string($value) && $table === 'ibexa_object_state_group' && $column === 'identifier'
            ? $this->names->getPlatformObjectStateGroup($value)
            : $value;
    }
}
