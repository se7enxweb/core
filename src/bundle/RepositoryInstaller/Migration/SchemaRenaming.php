<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

/**
 * What {@see RenameSchemaTo5_0Migration} expects in a database of version 4.6.
 *
 * MySQL and MariaDB cannot take back what was renamed before a statement failed, so everything has to be there before
 * the first one.
 *
 * @internal
 */
final class SchemaRenaming
{
    /**
     * Not in the databases of Exponential, and not added by "exponential:database:adopt" of version 4.6.
     */
    private const string ADDED_INDEX = 'ezcontentobject_attribute_co_id_ver';

    private const string ADD_INDEX = 'CREATE INDEX ezcontentobject_attribute_co_id_ver ON ezcontentobject_attribute (contentobject_id, version)';

    /** Name of the foreign key => column of the bookmarks, table and column it refers to. */
    private const array ADDED_FOREIGN_KEYS = [
        'ezcontentbrowsebookmark_location_fk' => ['node_id', 'ezcontentobject_tree', 'node_id'],
        'ezcontentbrowsebookmark_user_fk' => ['user_id', 'ezuser', 'contentobject_id'],
    ];

    public static function getFile(Connection $connection): string
    {
        $platform = $connection->getDatabasePlatform();
        $name = match (true) {
            $platform instanceof AbstractMySQLPlatform => 'mysql',
            $platform instanceof PostgreSQLPlatform => 'postgresql',
            default => 'sqlite',
        };

        return __DIR__ . "/sql/rename-schema-to-5-0-$name.sql";
    }

    /**
     * @return string[] names of the missing tables, indexes, sequences and foreign keys
     */
    public static function getMissing(Connection $connection): array
    {
        preg_match_all(
            '/\b(?:ALTER (?:TABLE|INDEX|SEQUENCE) (?<old>\w+) RENAME TO (?<new>\w+)'
            . '|RENAME INDEX (?<oldIndex>\w+) TO (?<newIndex>\w+)'
            . '|DROP (?:INDEX|FOREIGN KEY|CONSTRAINT) (?<dropped>\w+)'
            . '|(?:CREATE (?:UNIQUE )?INDEX|ADD CONSTRAINT) (?<added>\w+))\b/',
            (string)file_get_contents(self::getFile($connection)),
            $statements,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL
        );
        $names = array_fill_keys(self::getNames($connection), true);
        $missing = [];
        foreach ($statements as $statement) {
            $expected = $statement['old'] ?? $statement['oldIndex'] ?? $statement['dropped'];
            if ($expected !== null && !isset($names[$expected])) {
                $missing[] = $expected;
            }
            // Some get their final name in two steps
            $made = $statement['new'] ?? $statement['newIndex'] ?? $statement['added'];
            if ($made !== null) {
                $names[$made] = true;
            }
        }

        return array_values(array_unique($missing));
    }

    /**
     * @param string[] $missing
     *
     * @return string[] statements that add the missing parts every database of Exponential lacks
     */
    public static function getAdditions(array $missing): array
    {
        $statements = in_array(self::ADDED_INDEX, $missing, true) ? [self::ADDED_INDEX => self::ADD_INDEX] : [];
        foreach (array_intersect_key(self::ADDED_FOREIGN_KEYS, array_flip($missing)) as $name => [$column, $table, $key]) {
            $statements[$name] = "ALTER TABLE ezcontentbrowsebookmark ADD CONSTRAINT $name FOREIGN KEY ($column) "
                . "REFERENCES $table ($key) ON DELETE CASCADE";
        }

        return $statements;
    }

    /**
     * Exponential bookmarks a page of its administration with the location 0, which the foreign key does not allow.
     *
     * @param string[] $missing
     */
    public static function countSystemPageBookmarks(
        Connection $connection,
        array $missing
    ): int {
        return in_array('ezcontentbrowsebookmark_location_fk', $missing, true)
            ? (int)$connection->fetchOne('SELECT COUNT(*) FROM ezcontentbrowsebookmark WHERE node_id = 0')
            : 0;
    }

    /**
     * Bookmarks of deleted locations and users, which the foreign keys do not allow.
     *
     * @param string[] $missing
     *
     * @return array<string, int> condition that finds the bookmarks => their number
     */
    public static function getObsoleteBookmarks(
        Connection $connection,
        array $missing
    ): array {
        $obsolete = [];
        foreach (array_intersect_key(self::ADDED_FOREIGN_KEYS, array_flip($missing)) as [$column, $table, $key]) {
            $condition = "$column NOT IN (SELECT $key FROM $table)";
            $count = (int)$connection->fetchOne("SELECT COUNT(*) FROM ezcontentbrowsebookmark WHERE $condition");
            if ($count > 0) {
                $obsolete[$condition] = $count;
            }
        }

        return $obsolete;
    }

    /**
     * Asks the database itself, as Doctrine does not show the names of sequences and primary keys.
     *
     * @return string[]
     */
    private static function getNames(Connection $connection): array
    {
        $platform = $connection->getDatabasePlatform();
        $sql = match (true) {
            $platform instanceof AbstractMySQLPlatform => 'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
                . ' UNION SELECT index_name FROM information_schema.statistics WHERE table_schema = DATABASE()'
                . ' UNION SELECT constraint_name FROM information_schema.table_constraints WHERE table_schema = DATABASE()',
            $platform instanceof PostgreSQLPlatform => 'SELECT CAST(c.relname AS TEXT) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace'
                . ' WHERE n.nspname = ANY(current_schemas(false))'
                . ' UNION SELECT CAST(c.conname AS TEXT) FROM pg_constraint c JOIN pg_namespace n ON n.oid = c.connamespace'
                . ' WHERE n.nspname = ANY(current_schemas(false))',
            default => 'SELECT name FROM sqlite_master',
        };

        return array_map('strtolower', $connection->fetchFirstColumn($sql));
    }
}
