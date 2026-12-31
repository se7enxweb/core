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

    private const string ADDED_FOREIGN_KEY = 'ezcontentbrowsebookmark_user_fk';

    private const string ADD_FOREIGN_KEY = 'ALTER TABLE ezcontentbrowsebookmark ADD CONSTRAINT ezcontentbrowsebookmark_user_fk'
        . ' FOREIGN KEY (user_id) REFERENCES ezuser (contentobject_id) ON DELETE CASCADE';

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
        return array_intersect_key(
            [self::ADDED_INDEX => self::ADD_INDEX, self::ADDED_FOREIGN_KEY => self::ADD_FOREIGN_KEY],
            array_flip($missing)
        );
    }

    /**
     * Bookmarks of deleted users, which the foreign key does not allow.
     *
     * @param string[] $missing
     *
     * @return array<string, int> condition that finds the bookmarks => their number
     */
    public static function getObsoleteBookmarks(
        Connection $connection,
        array $missing
    ): array {
        if (!in_array(self::ADDED_FOREIGN_KEY, $missing, true)) {
            return [];
        }
        $condition = 'user_id NOT IN (SELECT contentobject_id FROM ezuser)';
        $count = (int)$connection->fetchOne("SELECT COUNT(*) FROM ezcontentbrowsebookmark WHERE $condition");

        return $count > 0 ? [$condition => $count] : [];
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
