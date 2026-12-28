<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Doctrine\DBAL\Connection;
use Ibexa\Core\Persistence\Legacy\SharedGateway\Gateway;

/**
 * Gives new rows of SQLite the id after the highest one, as MongoDB does, so that the ids can be compared.
 */
final class CountingGateway implements Gateway
{
    /** @var array<string, int> */
    private array $ids = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly Gateway $inner
    ) {}

    public function getColumnNextIntegerValue(
        string $tableName,
        string $columnName,
        string $sequenceName
    ): int {
        $highest = (int)$this->connection->fetchOne(sprintf('SELECT MAX(%s) FROM %s', $columnName, $tableName));

        return $this->ids[$sequenceName] = max($highest, $this->ids[$sequenceName] ?? 0) + 1;
    }

    public function getLastInsertedId(string $sequenceName): int
    {
        return $this->ids[$sequenceName] ?? $this->inner->getLastInsertedId($sequenceName);
    }

    public function getSetNameLanguageMaskSubQuery(): string
    {
        return $this->inner->getSetNameLanguageMaskSubQuery();
    }
}
