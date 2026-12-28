<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;

use Doctrine\DBAL\Connection;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;

/**
 * @internal
 */
final class DoctrineDatabase implements SiteData
{
    private const TABLES = ['ezsite_data', 'ibexa_site_data'];

    public function __construct(private readonly Connection $connection) {}

    public function getValue(string $name): ?string
    {
        $schemaManager = $this->connection->createSchemaManager();
        foreach (self::TABLES as $table) {
            // A failed query would end the transaction on PostgreSQL
            if ($schemaManager->tablesExist([$table])) {
                $value = $this->connection->fetchOne('SELECT value FROM ' . $table . ' WHERE name = ?', [$name]);

                return $value === false || $value === null ? null : (string)$value;
            }
        }

        return null;
    }

    public function getDatabaseId(): string
    {
        $params = $this->connection->getParams();
        $database = [];
        foreach (['url', 'host', 'port', 'unix_socket', 'dbname', 'path'] as $name) {
            $database[] = (string)($params[$name] ?? '');
        }

        return md5(implode('|', $database));
    }
}
