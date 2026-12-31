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
 * PostgreSQL and the databases that speak its language.
 *
 * @internal
 */
final class PostgreSqlCheck implements SqlEngineCheck
{
    private const string OLDEST_TESTED_VERSION = '14';

    public function describe(Connection $connection): DatabaseDescription
    {
        $version = (string)$connection->fetchOne('SELECT version()');
        $number = preg_match('/\d+(\.\d+)*/', $version, $matches) === 1 ? $matches[0] : null;
        if (stripos($version, 'CockroachDB') !== false) {
            return new DatabaseDescription('CockroachDB', $number, SupportLevel::Untested);
        }
        if (str_contains($version, '-YB-')) {
            return new DatabaseDescription('YugabyteDB', $number, SupportLevel::Untested);
        }
        if ((int)$connection->fetchOne("SELECT COUNT(*) FROM pg_proc WHERE proname = 'aurora_version'") > 0) {
            return new DatabaseDescription('Amazon Aurora PostgreSQL', $number, SupportLevel::Untested);
        }

        return new DatabaseDescription('PostgreSQL', $number, SupportLevel::Supported);
    }

    public function getOldestTestedVersion(DatabaseDescription $database): ?string
    {
        return $database->product === 'PostgreSQL' ? self::OLDEST_TESTED_VERSION : null;
    }

    public function checkCharacterSet(Connection $connection): iterable
    {
        $encoding = (string)$connection->fetchOne("SELECT current_setting('server_encoding')");
        yield $encoding === 'UTF8'
            ? CheckResult::ok('character set', 'The database uses UTF8.')
            : CheckResult::error(
                'character set',
                sprintf('The database uses %s, which cannot store every character.', $encoding),
                'The encoding of a database cannot be changed. Create a new one with ENCODING \'UTF8\' TEMPLATE template0.'
            );

        $encoding = (string)$connection->fetchOne("SELECT current_setting('client_encoding')");
        yield $encoding === 'UTF8'
            ? CheckResult::ok('connection character set', 'The connection uses UTF8.')
            : CheckResult::error(
                'connection character set',
                sprintf('The connection uses %s.', $encoding),
                'Set "charset: utf8" for the connection in config/packages/doctrine.yaml, or add charset=utf8 to DATABASE_URL.'
            );
    }

    public function checkRights(
        Connection $connection,
        CheckPurpose $purpose
    ): iterable {
        if (
            (bool)$connection->fetchOne('SELECT CASE WHEN pg_is_in_recovery() THEN 1 ELSE 0 END')
            || $connection->fetchOne("SELECT current_setting('default_transaction_read_only')") === 'on'
        ) {
            yield CheckResult::error(
                'read only',
                'The server only lets this user read, as a replica does.',
                'Use the address of the primary server, and check the setting default_transaction_read_only of the user and the database.'
            );
        }

        $schema = $connection->fetchOne('SELECT current_schema()');
        if (!is_string($schema)) {
            yield CheckResult::error(
                'rights',
                'The user has no schema to create tables in.',
                'Check the setting search_path of the user, and give it rights: GRANT USAGE, CREATE ON SCHEMA ...'
            );

            return;
        }

        $problems = false;
        if (!(bool)$connection->fetchOne(
            "SELECT CASE WHEN has_schema_privilege(current_schema(), 'CREATE') THEN 1 ELSE 0 END"
        )) {
            $problems = true;
            $message = sprintf('The user cannot create tables in the schema "%s".', $schema);
            $remedy = sprintf('Give the user the right: GRANT USAGE, CREATE ON SCHEMA "%s" TO ...', $schema);
            yield $purpose === CheckPurpose::Installation
                ? CheckResult::error('rights', $message, $remedy)
                : CheckResult::warning('rights', $message . ' The site works, but updates cannot add tables.', $remedy);
        }

        $tables = $this->fetchTables($connection, "NOT (has_table_privilege(c.oid, 'SELECT')"
            . " AND has_table_privilege(c.oid, 'INSERT') AND has_table_privilege(c.oid, 'UPDATE')"
            . " AND has_table_privilege(c.oid, 'DELETE'))");
        if ($tables !== []) {
            $problems = true;
            yield CheckResult::error(
                'rights on tables',
                sprintf('The user cannot read and save in %d tables.', count($tables)),
                sprintf('GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA "%s" TO ...', $schema),
                $tables
            );
        }

        $tables = $this->fetchTables($connection, "NOT pg_has_role(c.relowner, 'USAGE')");
        if ($tables !== []) {
            $problems = true;
            yield CheckResult::warning(
                'owner of the tables',
                sprintf('%d tables belong to another user: updates cannot change them.', count($tables)),
                'Make the user of the site the owner: ALTER TABLE ... OWNER TO ...',
                $tables
            );
        }

        if (!$problems) {
            yield CheckResult::ok('rights', sprintf('The user can create and change tables in the schema "%s", and save.', $schema));
        }
        yield CheckResult::ok('transactions', 'Every table can undo a failed save.');
    }

    /**
     * @return list<string>
     *
     * @throws Exception
     */
    private function fetchTables(
        Connection $connection,
        string $condition
    ): array {
        return array_values(array_map('strval', $connection->fetchFirstColumn(
            'SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace'
            . " WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND $condition ORDER BY c.relname"
        )));
    }
}
