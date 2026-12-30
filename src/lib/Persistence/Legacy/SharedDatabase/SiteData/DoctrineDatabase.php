<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;

use Doctrine\DBAL\Connection;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;
use RuntimeException;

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

        throw new RuntimeException('The database has none of the tables ' . implode(', ', self::TABLES));
    }

    public function getDatabaseId(): string
    {
        $params = $this->connection->getParams();
        // With read replicas the address of the database is one level deeper
        $params = ($params['primary'] ?? $params['master'] ?? []) + $params;
        $database = [$this->getAddress((string)($params['url'] ?? ''))];
        foreach (['host', 'port', 'unix_socket', 'dbname', 'path'] as $name) {
            $database[] = (string)($params[$name] ?? '');
        }

        return md5(implode('|', $database));
    }

    /**
     * Scheme, host, port and path of a URL. The user, the password and the options are left out.
     */
    private function getAddress(string $url): string
    {
        // parse_url() refuses a URL without a host, such as sqlite:///path
        $parts = parse_url((string)preg_replace('#^([a-z][a-z0-9+.-]*):///#i', '$1://localhost/', $url));
        if ($parts === false) {
            return '';
        }

        $address = [];
        foreach (['scheme', 'host', 'port', 'path'] as $name) {
            $address[] = (string)($parts[$name] ?? '');
        }

        return implode('|', $address);
    }
}
