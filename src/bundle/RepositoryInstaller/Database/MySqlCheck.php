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
 * MySQL, MariaDB and the databases that speak their language.
 *
 * @internal
 */
final class MySqlCheck implements SqlEngineCheck
{
    private const array RIGHTS_TO_SAVE = ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];

    private const array RIGHTS_TO_CHANGE_TABLES = ['CREATE', 'ALTER', 'DROP', 'INDEX', 'REFERENCES'];

    /** Rights that let a user write on a server with "read_only" */
    private const array RIGHTS_ON_READ_ONLY = ['SUPER', 'CONNECTION_ADMIN', 'READ_ONLY ADMIN', 'READ ONLY ADMIN'];

    /** A part of the version or its comment, by product. The first one that fits counts. */
    private const array VARIANTS = [
        'TiDB' => 'TiDB',
        'Vitess' => 'Vitess',
        'PlanetScale' => 'PlanetScale',
        'XtraDB Cluster' => 'Percona XtraDB Cluster',
        'Percona' => 'Percona Server',
        'SingleStore' => 'SingleStore',
    ];

    private const array OLDEST_TESTED_VERSIONS = ['MySQL' => '8.0', 'MariaDB' => '11.4'];

    public function describe(Connection $connection): DatabaseDescription
    {
        [$version, $comment] = array_map(
            'strval',
            (array)$connection->fetchNumeric('SELECT @@version, @@version_comment') + ['', '']
        );
        $number = preg_match('/^\d+(\.\d+)+/', $version, $matches) === 1 ? $matches[0] : $version;
        foreach (self::VARIANTS as $part => $product) {
            if (stripos($version . ' ' . $comment, (string)$part) !== false) {
                return new DatabaseDescription($product, $number, SupportLevel::Untested);
            }
        }
        if ($this->getVariable($connection, 'aurora_version') !== null) {
            return new DatabaseDescription('Amazon Aurora MySQL', $number, SupportLevel::Untested);
        }

        return new DatabaseDescription(
            stripos($version . ' ' . $comment, 'mariadb') !== false ? 'MariaDB' : 'MySQL',
            $number,
            SupportLevel::Supported
        );
    }

    public function getOldestTestedVersion(DatabaseDescription $database): ?string
    {
        return self::OLDEST_TESTED_VERSIONS[$database->product] ?? null;
    }

    public function checkCharacterSet(Connection $connection): iterable
    {
        [$database, $collation, $client] = array_map('strval', (array)$connection->fetchNumeric(
            'SELECT @@character_set_database, @@collation_database, @@character_set_client'
        ) + ['', '', '']);

        yield $client === 'utf8mb4'
            ? CheckResult::ok('connection character set', 'The connection uses utf8mb4.')
            : CheckResult::error(
                'connection character set',
                sprintf('The connection uses %s, which cannot carry every character.', $client),
                'Set "charset: utf8mb4" for the connection in config/packages/doctrine.yaml, or add charset=utf8mb4 to DATABASE_URL.'
            );
        yield $database === 'utf8mb4'
            ? CheckResult::ok('character set', sprintf('The database uses utf8mb4 (%s).', $collation))
            : CheckResult::warning(
                'character set',
                sprintf('New tables get the character set %s (%s) unless a statement names another one.', $database, $collation),
                'Change it with ALTER DATABASE ... CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci. Existing tables stay as they are.'
            );

        $tables = $this->fetchTables($connection, "table_collation NOT LIKE 'utf8mb4%'");
        if ($tables !== []) {
            yield CheckResult::warning(
                'character set of the tables',
                sprintf('%d tables do not use utf8mb4: emojis and rare characters cannot be saved there.', count($tables)),
                'Make a backup, then change each of them with ALTER TABLE ... CONVERT TO CHARACTER SET utf8mb4.',
                $tables
            );
        }
    }

    public function checkRights(
        Connection $connection,
        CheckPurpose $purpose
    ): iterable {
        $grants = $this->fetchGrants($connection);
        yield from $this->checkGrants($grants, $purpose);

        if ($this->isOn($this->getVariable($connection, 'read_only'))) {
            $mayWrite = $grants !== null
                && !$this->isOn($this->getVariable($connection, 'super_read_only'))
                && (in_array('ALL PRIVILEGES', $grants['rights'], true)
                    || array_intersect(self::RIGHTS_ON_READ_ONLY, $grants['rights']) !== []);
            $message = 'The server is set to read only, as a replica is.';
            $remedy = 'Use the address of the primary server.';
            yield $mayWrite
                ? CheckResult::warning('read only', $message . ' Only the rights of this user allow it to write.', $remedy)
                : CheckResult::error('read only', $message, $remedy);
        }

        $engine = (string)$this->getVariable($connection, 'default_storage_engine');
        if ($purpose === CheckPurpose::Installation && strcasecmp($engine, 'InnoDB') !== 0) {
            yield CheckResult::error(
                'transactions',
                sprintf('New tables get the storage engine %s. The platform needs InnoDB, which can undo a failed save.', $engine),
                'Set default_storage_engine=InnoDB on the server.'
            );

            return;
        }

        $tables = $this->fetchTables($connection, "engine <> 'InnoDB'");
        yield $tables === []
            ? CheckResult::ok('transactions', 'Every table can undo a failed save (InnoDB).')
            : CheckResult::warning(
                'transactions',
                sprintf('%d tables cannot undo a failed save: they do not use InnoDB.', count($tables)),
                'Make a backup, then change each of them with ALTER TABLE ... ENGINE=InnoDB.',
                $tables
            );
    }

    /**
     * @param array{rights: list<string>, hasRoles: bool}|null $grants
     *
     * @return iterable<CheckResult>
     */
    private function checkGrants(
        ?array $grants,
        CheckPurpose $purpose
    ): iterable {
        if ($grants === null) {
            yield CheckResult::warning(
                'rights',
                'The server does not tell the rights of the user.',
                'Make sure that it has these: ' . implode(', ', [...self::RIGHTS_TO_SAVE, ...self::RIGHTS_TO_CHANGE_TABLES]) . '.'
            );

            return;
        }

        $isAll = in_array('ALL PRIVILEGES', $grants['rights'], true);
        $missingToSave = $isAll ? [] : array_values(array_diff(self::RIGHTS_TO_SAVE, $grants['rights']));
        $missingToChange = $isAll ? [] : array_values(array_diff(self::RIGHTS_TO_CHANGE_TABLES, $grants['rights']));
        $missing = [...$missingToSave, ...$missingToChange];
        if ($missing === []) {
            yield CheckResult::ok('rights', 'The user can create and change tables, and save.');

            return;
        }

        $remedy = sprintf('Give the user these rights on the database: GRANT %s ON ...', implode(', ', $missing));
        if ($grants['hasRoles']) {
            yield CheckResult::warning(
                'rights',
                sprintf('The user itself does not have these rights: %s. It has a role, which may give them.', implode(', ', $missing)),
                $remedy
            );
        } elseif ($missingToSave !== [] || $purpose === CheckPurpose::Installation) {
            yield CheckResult::error(
                'rights',
                sprintf('The user does not have these rights on the whole database: %s.', implode(', ', $missing)),
                $remedy
            );
        } else {
            yield CheckResult::warning(
                'rights',
                sprintf('The site works, but updates cannot change the tables. Missing rights: %s.', implode(', ', $missing)),
                $remedy
            );
        }
    }

    /**
     * The answer of the server can hold the hash of a password, so nothing of it is ever shown.
     *
     * @return array{rights: list<string>, hasRoles: bool}|null null when the server does not answer
     *
     * @throws Exception
     */
    private function fetchGrants(Connection $connection): ?array
    {
        $database = strtolower((string)$connection->fetchOne('SELECT DATABASE()'));
        try {
            $lines = $connection->fetchFirstColumn('SHOW GRANTS');
        } catch (Exception) {
            return null;
        }

        $rights = [];
        $hasRoles = false;
        foreach ($lines as $line) {
            $line = (string)$line;
            if (preg_match('/^GRANT (.+?) ON (?:TABLE )?(`(?:[^`]|``)*`|\*)\.\* TO /i', $line, $matches) === 1) {
                if ($this->isForDatabase($matches[2], $database)) {
                    array_push($rights, ...array_map('trim', explode(',', strtoupper($matches[1]))));
                }
            } elseif (preg_match('/^GRANT [`\'"]/', $line) === 1 && !str_contains($line, ' ON ')) {
                $hasRoles = true;
            }
        }

        return ['rights' => $rights, 'hasRoles' => $hasRoles];
    }

    /**
     * The name in a GRANT is a pattern: "%" and "_" stand for other characters unless a backslash precedes them.
     */
    private function isForDatabase(
        string $scope,
        string $database
    ): bool {
        if ($scope === '*') {
            return true;
        }

        $pattern = '';
        $name = str_replace('``', '`', substr(strtolower($scope), 1, -1));
        $length = strlen($name);
        for ($i = 0; $i < $length; ++$i) {
            $pattern .= match (true) {
                $name[$i] === '\\' && $i + 1 < $length => preg_quote($name[++$i], '/'),
                $name[$i] === '%' => '.*',
                $name[$i] === '_' => '.',
                default => preg_quote($name[$i], '/'),
            };
        }

        return preg_match('/^' . $pattern . '$/sD', $database) === 1;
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
            'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
            . " AND table_type = 'BASE TABLE' AND $condition ORDER BY table_name"
        )));
    }

    /**
     * SHOW VARIABLES gives no row for a variable the server does not have, where "@@name" would be an error.
     *
     * @throws Exception
     */
    private function getVariable(
        Connection $connection,
        string $name
    ): ?string {
        $row = $connection->fetchNumeric('SHOW VARIABLES LIKE ' . $connection->quote($name));

        return $row === false ? null : (string)$row[1];
    }

    private function isOn(?string $value): bool
    {
        return !in_array(strtoupper((string)$value), ['', '0', 'OFF'], true);
    }
}
