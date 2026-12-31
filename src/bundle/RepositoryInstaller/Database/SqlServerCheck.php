<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;

/**
 * SQL Server and the same database in Azure.
 *
 * @internal
 */
final class SqlServerCheck implements SqlEngineCheck
{
    /** SQL Server 2022 */
    private const string OLDEST_TESTED_VERSION = '16';

    /** Products by the number the server gives for its edition; the others are SQL Server */
    private const array CLOUD_EDITIONS = [
        5 => 'Azure SQL Database',
        8 => 'Azure SQL Managed Instance',
    ];

    public function describe(Connection $connection): DatabaseDescription
    {
        $version = (string)$connection->fetchOne("SELECT CONVERT(NVARCHAR(128), SERVERPROPERTY('ProductVersion'))");
        $edition = (int)$connection->fetchOne("SELECT CONVERT(INT, SERVERPROPERTY('EngineEdition'))");
        $cloud = self::CLOUD_EDITIONS[$edition] ?? null;

        return $cloud === null
            ? new DatabaseDescription('SQL Server', $version, SupportLevel::TestVersion)
            : new DatabaseDescription($cloud, $version, SupportLevel::Untested);
    }

    public function getOldestTestedVersion(DatabaseDescription $database): ?string
    {
        return $database->product === 'SQL Server' ? self::OLDEST_TESTED_VERSION : null;
    }

    /**
     * The platform makes every column for texts as NVARCHAR, which stores every character in every database.
     */
    public function checkCharacterSet(Connection $connection): iterable
    {
        $charset = (string)($connection->getParams()['charset'] ?? 'utf8');
        yield in_array(strtolower($charset), ['utf8', 'utf-8', 'utf8mb4'], true)
            ? CheckResult::ok('character set', 'Texts are stored as Unicode.')
            : CheckResult::error(
                'connection character set',
                sprintf('The connection uses %s.', $charset),
                'Set "charset: utf8" for the connection in config/packages/doctrine.yaml, or remove the charset from DATABASE_URL.'
            );
    }

    public function checkRights(
        Connection $connection,
        CheckPurpose $purpose
    ): iterable {
        if ($connection->fetchOne("SELECT CONVERT(NVARCHAR(128), DATABASEPROPERTYEX(DB_NAME(), 'Updateability'))") === 'READ_ONLY') {
            yield CheckResult::error(
                'read only',
                'The database can only be read, as a secondary replica.',
                'Use the address of the primary server, or have an administrator set the database to READ_WRITE.'
            );
        }

        $schema = $connection->fetchOne('SELECT SCHEMA_NAME()');
        if (!is_string($schema)) {
            yield CheckResult::error(
                'rights',
                'The user has no schema to create tables in.',
                'Give it one: ALTER USER ... WITH DEFAULT_SCHEMA = dbo.'
            );

            return;
        }

        $problems = false;
        if ((int)$connection->fetchOne(
            "SELECT CASE WHEN HAS_PERMS_BY_NAME(DB_NAME(), 'DATABASE', 'CREATE TABLE') = 1"
            . " AND HAS_PERMS_BY_NAME(QUOTENAME(SCHEMA_NAME()), 'SCHEMA', 'ALTER') = 1 THEN 1 ELSE 0 END"
        ) !== 1) {
            $problems = true;
            $message = sprintf('The user cannot create and change tables in the schema "%s".', $schema);
            $remedy = 'Add the user to the role that can: ALTER ROLE db_ddladmin ADD MEMBER ...';
            yield $purpose === CheckPurpose::Installation
                ? CheckResult::error('rights', $message, $remedy)
                : CheckResult::warning('rights', $message . ' The site works, but updates cannot add tables.', $remedy);
        }

        $tables = $this->fetchTablesWithoutRights($connection);
        if ($tables !== []) {
            $problems = true;
            yield CheckResult::error(
                'rights on tables',
                sprintf('The user cannot read and save in %d tables.', count($tables)),
                sprintf('GRANT SELECT, INSERT, UPDATE, DELETE ON SCHEMA::[%s] TO ...', $schema),
                $tables
            );
        }
        if (!$problems) {
            yield CheckResult::ok('rights', sprintf('The user can create and change tables in the schema "%s", and save.', $schema));
        }

        yield CheckResult::ok('transactions', 'Every table can undo a failed save.');
        if ((int)$connection->fetchOne(
            'SELECT CONVERT(INT, is_read_committed_snapshot_on) FROM sys.databases WHERE database_id = DB_ID()'
        ) !== 1) {
            yield CheckResult::warning(
                'locks',
                'Whoever reads waits until others have saved, so that pages can be slow while editors work.',
                'Have an administrator run ALTER DATABASE ... SET READ_COMMITTED_SNAPSHOT ON while nobody uses the site.'
            );
        }
    }

    /**
     * @return list<string>
     *
     * @throws Exception
     */
    private function fetchTablesWithoutRights(Connection $connection): array
    {
        $conditions = array_map(
            static fn (string $right): string => sprintf(
                "HAS_PERMS_BY_NAME(QUOTENAME(SCHEMA_NAME()) + '.' + QUOTENAME(name), 'OBJECT', '%s') = 1",
                $right
            ),
            ['SELECT', 'INSERT', 'UPDATE', 'DELETE']
        );

        return array_values(array_map('strval', $connection->fetchFirstColumn(sprintf(
            'SELECT name FROM sys.tables WHERE schema_id = SCHEMA_ID() AND NOT (%s) ORDER BY name',
            implode(' AND ', $conditions)
        ))));
    }
}
