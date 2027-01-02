<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\MissingRightException;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;
use RuntimeException;

/**
 * @internal
 */
final class DoctrineDatabase implements SiteData
{
    private const TABLES = ['ezsite_data', 'ibexa_site_data'];

    /** The state of PostgreSQL for a missing right */
    private const string SQL_STATE_NO_RIGHT = '42501';

    /** The errors of the others: MySQL and MariaDB for a table and a column, SQL Server for both, Oracle */
    private const array ERRORS_NO_RIGHT = [1142, 1143, 229, 230, 1031];

    /** The table that replaceValue() has found, which is called after every change */
    private ?string $table = null;

    public function __construct(private readonly Connection $connection) {}

    public function getValue(string $name): ?string
    {
        $missingRight = null;
        foreach (self::TABLES as $table) {
            if (!$this->canExist($table)) {
                continue;
            }

            try {
                $value = $this->connection->fetchOne('SELECT value FROM ' . $table . ' WHERE name = ?', [$name]);
            } catch (TableNotFoundException) {
                continue;
            } catch (DriverException $e) {
                if (!$this->isMissingRight($e)) {
                    throw $e;
                }
                // MySQL says the same of a table that does not exist when the user has rights on single tables only
                $missingRight = new MissingRightException($e->getMessage(), 0, $e);
                if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                    // The table is there for certain, and the transaction can read no other one
                    throw $missingRight;
                }
                continue;
            }

            return $value === false || $value === null ? null : (string)$value;
        }

        if ($missingRight !== null) {
            throw $missingRight;
        }

        return null;
    }

    /**
     * MySQL, SQL Server and PostgreSQL leave a table out of their lists that the user is not allowed to read.
     */
    private function canExist(string $table): bool
    {
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform || $platform instanceof SQLServerPlatform) {
            // The query itself tells: when it fails, it does no harm there
            return true;
        }
        if ($platform instanceof PostgreSQLPlatform) {
            // A failed query would end the transaction. This function finds the table without a right to it.
            return $this->connection->fetchOne('SELECT to_regclass(?)', [$table]) !== null;
        }

        return ExponentialDatabase::hasTables($this->connection, [$table]);
    }

    public function setValue(
        string $name,
        string $value
    ): void {
        foreach (self::TABLES as $table) {
            if (ExponentialDatabase::hasTables($this->connection, [$table])) {
                $this->connection->transactional(static function (Connection $connection) use ($table, $name, $value): void {
                    $connection->delete($table, ['name' => $name]);
                    $connection->insert($table, ['name' => $name, 'value' => $value]);
                });

                return;
            }
        }

        throw new RuntimeException('The database has none of the tables ' . implode(', ', self::TABLES));
    }

    public function replaceValue(
        string $name,
        string $value
    ): void {
        $table = $this->table ??= $this->findTable();
        if ($this->connection->update($table, ['value' => $value], ['name' => $name]) > 0) {
            return;
        }

        try {
            $this->connection->insert($table, ['name' => $name, 'value' => $value]);
        } catch (UniqueConstraintViolationException) {
            // Another process was faster
            $this->connection->update($table, ['value' => $value], ['name' => $name]);
        }
    }

    private function findTable(): string
    {
        foreach (self::TABLES as $table) {
            if (ExponentialDatabase::hasTables($this->connection, [$table])) {
                return $table;
            }
        }

        throw new RuntimeException('The database has none of the tables ' . implode(', ', self::TABLES));
    }

    private function isMissingRight(DriverException $e): bool
    {
        return $e->getSQLState() === self::SQL_STATE_NO_RIGHT
            || in_array($e->getCode(), self::ERRORS_NO_RIGHT, true);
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
