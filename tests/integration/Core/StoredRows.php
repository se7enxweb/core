<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core;

use Doctrine\DBAL\Connection;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;

/**
 * Reads and changes rows behind the back of the repository, in SQL and in MongoDB.
 */
final readonly class StoredRows
{
    /**
     * @param Storage|null $storage null when the database is an SQL one
     */
    public function __construct(
        private Connection $connection,
        private ?Storage $storage
    ) {}

    /**
     * @return list<string> every table, in MongoDB without the counters for new ids
     */
    public function getTables(): array
    {
        $tables = $this->storage !== null
            ? array_map((new ExponentialNames())->getPlatformTable(...), (new CollectionDefinitions())->getNames())
            : $this->connection->createSchemaManager()->listTableNames();

        return array_values($tables);
    }

    /**
     * @param array<string, int|string> $criteria column => value, all of them have to match
     *
     * @return list<array<string, mixed>>
     */
    public function find(
        string $table,
        array $criteria = []
    ): array {
        if ($this->storage !== null) {
            return array_values($this->storage->find($table, $criteria));
        }

        $query = $this->connection->createQueryBuilder()->select('*')->from($table);
        foreach ($criteria as $column => $value) {
            $query->andWhere($query->expr()->eq($column, $query->createNamedParameter($value)));
        }

        return $query->executeQuery()->fetchAllAssociative();
    }

    /**
     * @param array<string, scalar|null> $row
     *
     * @return int the new id, 0 when the table has none
     */
    public function insert(
        string $table,
        array $row,
        bool $hasId = false
    ): int {
        if ($this->storage !== null) {
            return (int)$this->storage->insert($table, $row);
        }
        $this->connection->insert($table, $row);

        return $hasId ? (int)$this->connection->lastInsertId() : 0;
    }

    /**
     * @param array<string, int|string> $criteria
     * @param array<string, scalar|null> $values
     */
    public function update(
        string $table,
        array $criteria,
        array $values
    ): int {
        return $this->storage !== null
            ? $this->storage->update($table, $criteria, $values)
            : (int)$this->connection->update($table, $values, $criteria);
    }

    /**
     * @param array<string, int|string> $criteria
     */
    public function delete(
        string $table,
        array $criteria
    ): int {
        return $this->storage !== null
            ? $this->storage->delete($table, $criteria)
            : (int)$this->connection->delete($table, $criteria);
    }
}
