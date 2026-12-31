<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\Schema;
use RuntimeException;

/**
 * SQLite changes most things in a table by dropping it and creating it again. If it enforces foreign keys, dropping a
 * table also deletes the rows of other tables that point to it, or fails. Doctrine's migrations do not switch that off,
 * and inside their transaction they could not.
 *
 * @internal
 */
final class ForeignKeyCheck
{
    private Connection $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * @throws RuntimeException if a migration to this schema, or the way back, drops a table others point to
     */
    public function check(Schema $wantedSchema): void
    {
        if (
            !$this->connection->getDatabasePlatform() instanceof SqlitePlatform
            || !$this->connection->fetchOne('PRAGMA foreign_keys')
        ) {
            return;
        }

        $existingSchema = $this->connection->getSchemaManager()->createSchema();
        $statements = array_merge(
            $this->compare($existingSchema, $wantedSchema),
            $this->compare($wantedSchema, $existingSchema)
        );
        $tables = array_intersect($this->getTablesOthersPointTo(), $this->getDroppedTables($statements));
        if ($tables === []) {
            return;
        }

        throw new RuntimeException(sprintf(
            'No migration was generated. It would drop and create again: %s. Other tables point to them, and this '
            . 'database enforces foreign keys, so SQLite would delete rows of the other tables. Switch that off for the '
            . 'connection ("PRAGMA foreign_keys = OFF"), then generate the migration and run it. Switch it on again '
            . 'when "PRAGMA foreign_key_check" returns nothing.',
            implode(', ', $tables)
        ));
    }

    /**
     * @return list<string>
     */
    private function compare(
        Schema $fromSchema,
        Schema $toSchema
    ): array {
        return array_values(
            (new Comparator())->compare($fromSchema, $toSchema)->toSql($this->connection->getDatabasePlatform())
        );
    }

    /**
     * Without those only their own rows point to: these are kept.
     *
     * @return list<string> in lower case
     */
    private function getTablesOthersPointTo(): array
    {
        /** @var list<string> $tables */
        $tables = $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT DISTINCT LOWER(foreign_key."table")
                FROM sqlite_master other_table
                INNER JOIN pragma_foreign_key_list(other_table.name) foreign_key
                WHERE other_table.type = 'table' AND LOWER(foreign_key."table") <> LOWER(other_table.name)
                ORDER BY 1
                SQL
        );

        return $tables;
    }

    /**
     * @param list<string> $statements
     *
     * @return list<string> in lower case
     */
    private function getDroppedTables(array $statements): array
    {
        $tables = [];
        foreach ($statements as $statement) {
            if (preg_match('/^DROP TABLE (?:IF EXISTS )?["`\[]?(\w+)/i', $statement, $matches) === 1) {
                $tables[] = strtolower($matches[1]);
            }
        }

        return $tables;
    }
}
