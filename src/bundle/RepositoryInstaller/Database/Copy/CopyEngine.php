<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database\Copy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;

/**
 * What the copy of a database has to do in another way on each product.
 *
 * @internal
 */
interface CopyEngine
{
    /**
     * Parameters of a connection that reads tables of any size without holding them in memory.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public function getSourceParams(array $params): array;

    /**
     * From here on the connection sees the database as it is now, whatever others save, and cannot write.
     *
     * @throws Exception
     */
    public function startSnapshot(Connection $connection): void;

    /**
     * @throws Exception
     */
    public function endSnapshot(Connection $connection): void;

    /**
     * @return iterable<list<mixed>>
     *
     * @throws Exception
     */
    public function readRows(
        Connection $connection,
        string $sql
    ): iterable;

    /**
     * Settings of the connection that writes the rows.
     *
     * @throws Exception
     */
    public function prepareTarget(Connection $connection): void;

    /**
     * The number of values a statement can have.
     */
    public function getMaximumParameters(): int;

    /**
     * @return array<string, int> the next id by table, for the tables the database numbers itself
     *
     * @throws Exception
     */
    public function readCounters(Connection $connection): array;

    /**
     * @throws Exception
     */
    public function setCounter(
        Connection $connection,
        string $table,
        string $column,
        int $nextId
    ): void;

    /**
     * What the database has besides tables with rows, for example views. It is named, and not copied.
     *
     * @return list<string>
     *
     * @throws Exception
     */
    public function findUncopied(Connection $connection): array;

    /**
     * Says what cannot be read as it was when the snapshot was taken.
     *
     * @return string|null null when everything can
     *
     * @throws Exception
     */
    public function describeSnapshotLimits(Connection $connection): ?string;
}
