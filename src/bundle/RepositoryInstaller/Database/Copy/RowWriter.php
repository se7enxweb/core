<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database\Copy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;

/**
 * Writes rows in portions that neither the memory of PHP nor a statement of the database is too small for.
 *
 * @internal
 */
final class RowWriter
{
    private const int MAXIMUM_ROWS = 500;

    private const int MAXIMUM_BYTES = 4_000_000;

    private readonly int $maximumRows;

    private readonly string $insert;

    private readonly string $placeholders;

    /** @var list<string|null> */
    private array $values = [];

    private int $rows = 0;

    private int $bytes = 0;

    /**
     * @param non-empty-list<string> $columns
     * @param list<ParameterType> $types
     */
    public function __construct(
        private readonly Connection $connection,
        string $table,
        array $columns,
        private readonly array $types,
        int $maximumParameters
    ) {
        $this->maximumRows = max(1, min(self::MAXIMUM_ROWS, intdiv($maximumParameters, count($columns))));
        $this->insert = sprintf(
            'INSERT INTO %s (%s) VALUES ',
            $connection->quoteSingleIdentifier($table),
            implode(', ', array_map($connection->quoteSingleIdentifier(...), $columns))
        );
        $this->placeholders = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
    }

    /**
     * @param list<string|null> $row
     *
     * @throws Exception
     */
    public function add(array $row): void
    {
        $bytes = array_sum(array_map(static fn (?string $value): int => strlen((string)$value), $row));
        if ($this->rows > 0 && $this->bytes + $bytes > self::MAXIMUM_BYTES) {
            $this->flush();
        }

        array_push($this->values, ...$row);
        ++$this->rows;
        $this->bytes += $bytes;
        if ($this->rows >= $this->maximumRows) {
            $this->flush();
        }
    }

    /**
     * @throws Exception
     */
    public function flush(): void
    {
        if ($this->rows === 0) {
            return;
        }

        $this->connection->executeStatement(
            $this->insert . implode(', ', array_fill(0, $this->rows, $this->placeholders)),
            $this->values,
            array_merge(...array_fill(0, $this->rows, $this->types))
        );
        $this->values = [];
        $this->rows = 0;
        $this->bytes = 0;
    }
}
