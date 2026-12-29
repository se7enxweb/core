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
     * Every CREATE TABLE becomes CREATE TABLE IF NOT EXISTS, so the step can run again. Skipped
     * when the project has no ezpublish_legacy directory.
     *
     * @throws RuntimeException when the project has that directory, and there is no schema for the database
     */
    private function importLegacySchema(): void
    {
        $legacyDirectory = $this->projectDir . '/ezpublish_legacy';
        if (!is_dir($legacyDirectory)) {
            return;
        }

        $platform = $this->db->getDatabasePlatform();
        $platformName = DatabaseCapabilitiesResolver::resolve($platform)->getName();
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
            return;
        }

        $schemaFile = realpath($schemaFile) ?: $schemaFile;

        $sql = (string) preg_replace(
            '/\bCREATE TABLE (?!IF NOT EXISTS )/i',
            'CREATE TABLE IF NOT EXISTS ',
            (string) file_get_contents($schemaFile)
        );

        // PostgreSQL index names share one namespace per schema, so a legacy index named like a
        // Platform index fails with "relation already exists". An index that exists is kept.
        if ($platform instanceof PostgreSQLPlatform) {
            $sql = (string) preg_replace('/\bCREATE (UNIQUE )?INDEX (?!IF NOT EXISTS )/i', 'CREATE $1INDEX IF NOT EXISTS ', $sql);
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
            $this->db->executeStatement($query);
            $this->addMissingLegacyColumns($query, $tablesBeforeImport);
        }

        $this->importLegacyExtensionSchema();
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
