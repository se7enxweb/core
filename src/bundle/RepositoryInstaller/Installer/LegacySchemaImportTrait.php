<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\Contracts\DoctrineSchema\Database\DatabasePlatformName;
use RuntimeException;

/**
 * Creates the tables of the Exponential legacy kernel in an installer that extends
 * {@see DbBasedInstaller}, when the project has one (an ezpublish_legacy directory). Used by the
 * exponential-oss and exponential-media install types.
 */
trait LegacySchemaImportTrait
{
    /**
     * Legacy tables the legacy kernel reaches through a Platform table, because the legacy
     * database handler rewrites the table name at query time, and whose legacy columns keep
     * their names there. Only the legacy columns the Platform table lacks are added to it.
     */
    private const array LEGACY_TABLES_ON_PLATFORM_TABLES = [
        'ezcontentbrowsebookmark' => 'ibexa_content_bookmark',
        'ezcontentobject_trash' => 'ibexa_content_trash',
    ];

    private const string LEGACY_COLUMN_PROBE_TABLE = 'exp_legacy_column_probe';

    private string $projectDir = '';

    public function setProjectDir(string $projectDir): void
    {
        $this->projectDir = $projectDir;
    }

    /**
     * Creates the tables of the Exponential legacy kernel when the project has one: the kernel
     * schema of the database's platform, and on MySQL/MariaDB the legacy extension schema too.
     *
     * The step can run again: what exists is kept, be it a table, a sequence, an index or a constraint. Skipped
     * when the project has no ezpublish_legacy directory.
     *
     * @throws RuntimeException when the project has that directory, and there is no schema for the database
     */
    private function importLegacySchema(): void
    {
        $schemaFile = $this->getLegacySchemaFile();
        if ($schemaFile === null) {
            return;
        }

        $platformName = DatabaseCapabilitiesResolver::resolve($this->db->getDatabasePlatform())->getName();
        $sql = (string) preg_replace(
            '/\bCREATE\s+(VIRTUAL\s+)?TABLE\s++(?!IF\s+NOT\s+EXISTS\b)/i',
            'CREATE $1TABLE IF NOT EXISTS ',
            (string) file_get_contents($schemaFile)
        );

        // PostgreSQL index names share one namespace per schema, so a legacy index named like a
        // Platform index fails with "relation already exists". An index that exists is kept. MySQL has its indexes
        // in the CREATE TABLE statements, and knows no IF NOT EXISTS for the others.
        if ($platformName !== DatabasePlatformName::MySQL) {
            $sql = (string) preg_replace(
                '/\bCREATE\s+(UNIQUE\s+INDEX|INDEX|SEQUENCE)\s++(?!IF\s+NOT\s+EXISTS\b)/i',
                'CREATE $1 IF NOT EXISTS ',
                $sql
            );
        }

        $queries = array_filter(
            preg_split('(;\s*$)m', $sql) ?: [],
            // SQLite reserves sqlite_sequence for its own AUTOINCREMENT bookkeeping.
            static fn (string $query): bool => trim($query) !== ''
                && stripos(trim($query), 'create table if not exists sqlite_sequence') === false
        );

        $this->output->writeln(sprintf(
            '<info>Executing %d legacy schema queries from <comment>%s</comment> on database <comment>%s</comment></info>',
            count($queries),
            $schemaFile,
            $this->db->getDatabase()
        ));

        $tablesBeforeImport = $this->listAllTableNames();

        foreach ($queries as $query) {
            if ($this->addsWhatExists($query) || $this->addsColumnThatExists($query)) {
                continue;
            }
            $this->db->executeStatement($query);
            $this->addMissingLegacyColumns($query, $tablesBeforeImport);
        }

        $this->importLegacyExtensionSchema();
    }

    /**
     * The schema of the legacy kernel for the database, null when the project has none. Has to be asked before the
     * first change of the database.
     *
     * @throws RuntimeException when the project has the kernel, and there is no schema for the database
     */
    private function getLegacySchemaFile(): ?string
    {
        $legacyDirectory = $this->projectDir . '/ezpublish_legacy';
        if (!is_dir($legacyDirectory)) {
            return null;
        }

        $platformName = DatabaseCapabilitiesResolver::resolve($this->db->getDatabasePlatform())->getName();
        $schemaDirectory = $legacyDirectory . '/kernel/sql/';
        $schemaFile = $schemaDirectory . match ($platformName) {
            DatabasePlatformName::MySQL => 'mysql/kernel_schema.sql',
            DatabasePlatformName::PostgreSQL => 'postgresql/kernel_schema.sql',
            DatabasePlatformName::SQLite => 'sqlite/schema.sql',
            default => throw new RuntimeException(sprintf(
                'This installer has no schema of the legacy kernel for the database "%s" (expected as %s).',
                $platformName->value,
                $schemaDirectory . $platformName->value . '/kernel_schema.sql'
            )),
        };

        if (!is_readable($schemaFile)) {
            return null;
        }

        return realpath($schemaFile) ?: $schemaFile;
    }

    /**
     * Whether the statement is an ALTER TABLE that adds an index or a constraint the table has already, from an
     * earlier installation in the same database. Neither MySQL nor PostgreSQL has an IF NOT EXISTS for it.
     */
    private function addsWhatExists(string $query): bool
    {
        if (!preg_match(
            '/^(?:\s|--[^\n]*\n)*ALTER\s+TABLE\s+(?:ONLY\s+)?[`"]?(?<table>\w+)[`"]?\s+ADD\s+'
            . '(?:CONSTRAINT|(?:(?:FULLTEXT|UNIQUE)\s+)?(?:INDEX|KEY))\s+[`"]?(?<name>\w+)[`"]?(?<primary>\s+PRIMARY\s+KEY)?/i',
            $query,
            $match
        )) {
            return false;
        }

        if (!$this->db->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return (int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM information_schema.statistics '
                . 'WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
                [$match['table'], $match['name']]
            ) > 0;
        }

        // A table has one primary key, whatever its name is
        $isPrimaryKey = isset($match['primary']);

        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM pg_constraint c INNER JOIN pg_class t ON t.oid = c.conrelid '
            . 'WHERE pg_table_is_visible(t.oid) AND t.relname = ? AND '
            . ($isPrimaryKey ? "c.contype = 'p'" : 'c.conname = ?'),
            $isPrimaryKey ? [$match['table']] : [$match['table'], $match['name']]
        ) > 0;
    }

    /**
     * Whether the statement is an ALTER TABLE that adds a column the table has already, with the same definition. The
     * statement runs on an empty copy of the table, and PostgreSQL tells the definition of both columns. A column
     * with another definition is not left out: the database refuses the statement, and the installation stops.
     */
    private function addsColumnThatExists(string $query): bool
    {
        if (
            !$this->db->getDatabasePlatform() instanceof PostgreSQLPlatform
            || !preg_match(
                '/^(?:\s|--[^\n]*\n)*ALTER\s+TABLE\s+(?:ONLY\s+)?(?<table>\w+)\s+ADD\s+COLUMN\s+(?<column>\w+)\s/i',
                $query,
                $match,
                PREG_OFFSET_CAPTURE
            )
        ) {
            return false;
        }

        [$table, $position] = $match['table'];
        $column = strtolower($match['column'][0]);
        $definition = $this->getPostgreSqlColumnDefinition($table, $column);
        if ($definition === null) {
            return false;
        }

        $probe = self::LEGACY_COLUMN_PROBE_TABLE;
        $this->db->executeStatement("DROP TABLE IF EXISTS $probe");
        $this->db->executeStatement("CREATE TABLE $probe (LIKE $table)");
        try {
            $this->db->executeStatement("ALTER TABLE $probe DROP COLUMN $column");
            $this->db->executeStatement(substr_replace($query, $probe, $position, strlen($table)));

            return $this->getPostgreSqlColumnDefinition($probe, $column) === $definition;
        } finally {
            $this->db->executeStatement("DROP TABLE $probe");
        }
    }

    /**
     * Type, NOT NULL, identity, generated, collation, and the default or the expression. Null when there is no such
     * column.
     *
     * @return list<mixed>|null
     */
    private function getPostgreSqlColumnDefinition(
        string $table,
        string $column
    ): ?array {
        return $this->db->fetchNumeric(
            'SELECT format_type(a.atttypid, a.atttypmod), a.attnotnull, a.attidentity, a.attgenerated, '
            . 'a.attcollation, pg_get_expr(d.adbin, d.adrelid) FROM pg_attribute a '
            . 'LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum '
            . 'WHERE a.attrelid = to_regclass(CAST(? AS text)) AND a.attname = ? AND NOT a.attisdropped',
            [$table, $column]
        ) ?: null;
    }

    /**
     * Gives tables that existed before the legacy schema import the legacy columns they lack:
     * a legacy table that existed already (its CREATE TABLE IF NOT EXISTS is a no-op then), and
     * a Platform table the legacy kernel reaches a legacy table through
     * ({@see self::LEGACY_TABLES_ON_PLATFORM_TABLES}).
     *
     * The legacy definition is read by creating it once under a probe name and reading its
     * columns back through the schema manager, so no dialect-specific DDL has to be parsed.
     *
     * @param string[] $tablesBeforeImport lower-case names of the tables that existed before the import
     */
    private function addMissingLegacyColumns(
        string $query,
        array $tablesBeforeImport
    ): void {
        if (!preg_match('/^(\s*CREATE TABLE IF NOT EXISTS\s+)([`"]?)(\w+)\2(?=\s*\()/i', $query, $match)) {
            return;
        }

        $legacyTable = strtolower($match[3]);
        $targets = [];
        if (in_array($legacyTable, $tablesBeforeImport, true)) {
            $targets[] = $legacyTable;
        }
        $platformTable = self::LEGACY_TABLES_ON_PLATFORM_TABLES[$legacyTable] ?? null;
        if ($platformTable !== null && in_array($platformTable, $tablesBeforeImport, true)) {
            $targets[] = $platformTable;
        }
        if ($targets === []) {
            return;
        }

        $platform = $this->db->getDatabasePlatform();
        $schemaManager = $this->db->createSchemaManager();
        $probe = self::LEGACY_COLUMN_PROBE_TABLE;
        if ($this->tableExists($probe)) {
            $schemaManager->dropTable($probe);
        }

        $this->db->executeStatement(
            substr_replace($query, $match[1] . $match[2] . $probe . $match[2], 0, strlen($match[0]))
        );
        try {
            $legacyColumns = $schemaManager->listTableColumns($probe);
        } finally {
            $schemaManager->dropTable($probe);
        }

        foreach ($targets as $table) {
            $existing = [];
            foreach ($schemaManager->listTableColumns($table) as $column) {
                $existing[strtolower($column->getName())] = true;
            }

            foreach ($legacyColumns as $column) {
                if (isset($existing[strtolower($column->getName())])) {
                    continue;
                }

                $definition = $column->toArray();
                $definition['autoincrement'] = false;
                if ($column->getNotnull() && $column->getDefault() === null) {
                    $definition['notnull'] = false;
                }

                $this->db->executeStatement(sprintf(
                    'ALTER TABLE %s ADD COLUMN %s',
                    $platform->quoteIdentifier($table),
                    $platform->getColumnDeclarationSQL($platform->quoteIdentifier($column->getName()), $definition)
                ));
            }
        }
    }

    /**
     * Creates the legacy tables of the legacy extensions and admin modules, from the MySQL dump
     * ezpublish_legacy/share/legacy_schema.sql. MySQL/MariaDB only: SQLite and PostgreSQL get the
     * legacy tables from the kernel schema of their own platform.
     */
    private function importLegacyExtensionSchema(): void
    {
        $platform = $this->db->getDatabasePlatform();
        if (!$platform instanceof AbstractMySQLPlatform) {
            return;
        }

        $schemaFile = $this->projectDir . '/ezpublish_legacy/share/legacy_schema.sql';
        if (!is_readable($schemaFile)) {
            return;
        }

        $sql = file_get_contents($schemaFile);
        if ($sql === false) {
            throw new RuntimeException(sprintf('Could not read the legacy extension schema from %s', $schemaFile));
        }

        // The dump's DROP TABLE statements must never run: the database holds data already.
        $sql = preg_replace('/^DROP TABLE IF EXISTS `[^`]+`;\s*$/m', '', $sql);
        if ($sql === null) {
            throw new RuntimeException(sprintf('Could not strip the DROP TABLE statements from %s', $schemaFile));
        }
        $sql = str_ireplace('CREATE TABLE `', 'CREATE TABLE IF NOT EXISTS `', $sql);

        foreach (preg_split('/;\s*$/m', $sql) ?: [] as $query) {
            $query = trim($query);
            if ($query !== '') {
                $this->db->executeStatement($query);
            }
        }
    }
}
