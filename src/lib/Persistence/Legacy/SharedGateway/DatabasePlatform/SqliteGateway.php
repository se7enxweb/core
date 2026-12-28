<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedGateway\DatabasePlatform;

use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;
use Ibexa\Core\Base\Exceptions\DatabaseException;

final class SqliteGateway extends AbstractGateway
{
    /**
     * Error code 7 for a fatal error - taken from an existing driver implementation.
     */
    private const FATAL_ERROR_CODE = 7;

    /**
     * The largest id that also fits into the integer columns of the other database platforms.
     */
    private const DB_INT_MAX = 2147483647;

    /** @var array<string, int> */
    private array $lastInsertedIds = [];

    /**
     * Returns the maximum + 1, the same rule Exponential uses for these tables on SQLite.
     *
     * Where the largest possible id is taken already, the id comes from the widest free range below it.
     *
     * @throws Exception
     */
    public function getColumnNextIntegerValue(
        string $tableName,
        string $columnName,
        string $sequenceName
    ): ?int {
        $table = $this->connection->quoteIdentifier($tableName);
        $column = $this->connection->quoteIdentifier($columnName);

        $lastId = $this->lastInsertedIds[$sequenceName] ?? 0;
        $maxId = (int)$this->connection->fetchOne("SELECT MAX($column) FROM $table");

        $nextId = max($maxId, $lastId, 0) + 1;
        if ($nextId > self::DB_INT_MAX) {
            $nextId = $this->getFreeIdBelowLimit($table, $column, $lastId) ?? $nextId;
        }

        return $this->lastInsertedIds[$sequenceName] = $nextId;
    }

    /**
     * Earlier versions gave random ids up to the limit, so the maximum says nothing about the ids that are free.
     *
     * @return int|null null if every id up to the limit is taken
     *
     * @throws Exception
     */
    private function getFreeIdBelowLimit(
        string $table,
        string $column,
        int $lastId
    ): ?int {
        // Go on in the range found before, without looking at the whole table again
        if ($lastId > 0 && $lastId < self::DB_INT_MAX) {
            $isTaken = $this->connection->fetchOne(
                "SELECT 1 FROM $table WHERE $column = :id LIMIT 1",
                ['id' => $lastId + 1],
                ['id' => ParameterType::INTEGER]
            );
            if (false === $isTaken) {
                return $lastId + 1;
            }
        }

        // One id can have several rows, one for each version. "next_taken" is the next id that is taken.
        $range = $this->connection->fetchAssociative(
            <<<SQL
            SELECT
                taken.id AS id,
                COALESCE(
                    (SELECT MIN(other.$column) FROM $table other WHERE other.$column > taken.id AND other.$column <= :max),
                    :max + 1
                ) AS next_taken
            FROM (
                SELECT 0 AS id
                UNION
                SELECT $column FROM $table WHERE $column > 0 AND $column <= :max
            ) taken
            ORDER BY next_taken - taken.id DESC, taken.id ASC
            LIMIT 1
            SQL,
            ['max' => self::DB_INT_MAX],
            ['max' => ParameterType::INTEGER]
        );

        if (false === $range || (int)$range['next_taken'] - (int)$range['id'] < 2) {
            return null;
        }

        return (int)$range['id'] + 1;
    }

    /**
     * @throws DatabaseException if the sequence has no last value
     */
    public function getLastInsertedId(string $sequenceName): int
    {
        if (!isset($this->lastInsertedIds[$sequenceName])) {
            throw new DatabaseException(
                "Sequence '{$sequenceName}' is not yet defined in this session",
                self::FATAL_ERROR_CODE
            );
        }

        return $this->lastInsertedIds[$sequenceName];
    }
}

class_alias(SqliteGateway::class, 'eZ\Publish\Core\Persistence\Legacy\SharedGateway\DatabasePlatform\SqliteGateway');
