<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

/**
 * Installer for the "exponential-media" installation type: the media site demo on MySQL/MariaDB,
 * PostgreSQL and SQLite.
 *
 *   bin/console exponential:install exponential-media
 *
 * The core schema and the core bootstrap data come from the Doctrine Migrations, as for every
 * other install type ({@see CoreInstaller::importSchema()}). On top of that this installer creates
 *
 * - the Exponential Layouts tables, from the layouts-core package (se7enxweb/layouts-core or
 *   netgen/layouts-core), in the dialect of the database,
 * - the tables of the Exponential legacy kernel, when the project has one (ezpublish_legacy),
 * - the tables of the media site's own bundles (tags, SEO, enhanced selection, information
 *   collection, user settings), from data/<platform>/media_schema.sql,
 *
 * then replaces the core bootstrap data with the media site demo data,
 * data/<platform>/media_data.sql. Those files are kept per platform in this package: the MySQL
 * file is the source, the SQLite and PostgreSQL files are generated from it by
 * data/convert_media_data_sql.py. The demo data carries the Exponential Layouts root rule group
 * (and its nglayouts_rule_group_data row), which Layouts itself creates in its Doctrine migration
 * Version010300: the installer creates the Layouts tables from the schema files and runs none of
 * those migrations. The demo images and files are copied from the storage directory
 * of netgen/media-site-data.
 *
 * Running the install again on a database that has the demo gives the state of a fresh install.
 */
class ExponentialMediaInstaller extends CoreInstaller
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

    /**
     * Core tables the bootstrap data fills that the media data does not cover. They are emptied
     * too, so the database holds the demo exactly.
     */
    private const array CORE_TABLES_WITHOUT_MEDIA_DATA = [
        'ibexa_url_alias',
    ];

    private const array MEDIA_SITE_DATA_PACKAGES = [
        'netgen/media-site-data',
        'se7enxweb/media-site-data',
    ];

    private const array LAYOUTS_CORE_PACKAGES = [
        'se7enxweb/layouts-core',
        'netgen/layouts-core',
    ];

    private string $projectDir = '';

    private string $storagePath = 'public/var/site/storage';

    public function setProjectDir(string $projectDir): void
    {
        $this->projectDir = $projectDir;
    }

    public function setStoragePath(string $storagePath): void
    {
        $this->storagePath = $storagePath;
    }

    public function importSchema(): void
    {
        $mediaSchemaFile = $this->getMediaSQLFile('media_schema.sql');
        $this->dropTablesCreatedBy($mediaSchemaFile);

        parent::importSchema();

        $this->importLayoutsSchema();
        $this->importLegacySchema();
        $this->runQueriesFromFile($mediaSchemaFile);
    }

    public function importData(): void
    {
        $mediaDataFile = $this->getMediaSQLFile('media_data.sql');

        $this->emptyTables(array_merge(
            $this->getTablesFilledBy($mediaDataFile),
            self::CORE_TABLES_WITHOUT_MEDIA_DATA
        ));
        $this->runQueriesFromFile($mediaDataFile);
        $this->resetPostgreSqlSequences();
    }

    /**
     * Copies the demo storage directory (images, files) from netgen/media-site-data to the
     * project's public storage path. Skipped when the package is missing, or when the target
     * already holds files.
     */
    public function importBinaries(): void
    {
        $source = null;
        foreach (self::MEDIA_SITE_DATA_PACKAGES as $package) {
            $candidate = $this->projectDir . '/vendor/' . $package . '/netgen-media/storage';
            if (is_dir($candidate)) {
                $source = $candidate;
                break;
            }
        }

        if ($source === null) {
            $this->output->writeln(
                '<comment>Demo storage not copied: netgen/media-site-data is not installed.</comment>'
            );

            return;
        }

        $target = $this->projectDir . '/' . ltrim($this->storagePath, '/');
        $fs = new Filesystem();

        if ($fs->exists($target)) {
            $finder = (new Finder())
                ->ignoreDotFiles(false)
                ->ignoreVCS(false)
                ->ignoreUnreadableDirs(false)
                ->in($target);

            if ($finder->count() > 0) {
                $this->output->writeln(
                    sprintf(
                        '<comment>Storage directory <info>%s</info> already exists and is not empty, skipping creation...</comment>',
                        $target
                    )
                );

                return;
            }

            $fs->remove($target);
        }

        $this->output->writeln(sprintf('Copying storage directory to <info>%s</info>', $target));

        $fs->mirror($source, $target);
    }

    private function getMediaSQLFile(string $fileName): string
    {
        $filePath = dirname(__DIR__, 4) . '/data/' . $this->getDBMSDataDirectoryName() . '/' . $fileName;

        if (!is_readable($filePath)) {
            throw new InvalidArgumentException(
                '$fileName',
                sprintf('The media site demo has no %s for this database platform: %s', $fileName, $filePath)
            );
        }

        return realpath($filePath) ?: $filePath;
    }

    /**
     * Drops the tables a CREATE TABLE IF NOT EXISTS file creates, so that it creates them anew.
     */
    private function dropTablesCreatedBy(string $schemaFile): void
    {
        preg_match_all(
            '/CREATE TABLE IF NOT EXISTS\s+[`"]?(\w+)[`"]?/i',
            (string) file_get_contents($schemaFile),
            $matches
        );

        $platform = $this->db->getDatabasePlatform();
        $schemaManager = $this->db->createSchemaManager();
        foreach (array_unique($matches[1]) as $table) {
            if ($schemaManager->tablesExist([$table])) {
                $this->db->executeStatement('DROP TABLE ' . $platform->quoteIdentifier($table));
            }
        }
    }

    /**
     * @return list<string>
     */
    private function getTablesFilledBy(string $dataFile): array
    {
        preg_match_all('/^INSERT INTO\s+[`"]?(\w+)[`"]?/mi', (string) file_get_contents($dataFile), $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * Deletes every row of the given tables that exist, with the foreign key checks of the
     * database out of the way (the data file inserts in an order that satisfies them again).
     *
     * @param list<string> $tables
     */
    private function emptyTables(array $tables): void
    {
        $platform = $this->db->getDatabasePlatform();
        $schemaManager = $this->db->createSchemaManager();
        $existing = array_values(array_filter(
            array_unique($tables),
            static fn (string $table): bool => $schemaManager->tablesExist([$table])
        ));

        if ($existing === []) {
            return;
        }

        $this->output->writeln(sprintf(
            '<info>Emptying %d tables for the media site demo data</info>',
            count($existing)
        ));

        if ($platform instanceof PostgreSQLPlatform) {
            $this->db->executeStatement(
                'TRUNCATE TABLE ' . implode(', ', array_map([$platform, 'quoteIdentifier'], $existing)) . ' CASCADE'
            );

            return;
        }

        if ($platform instanceof AbstractMySQLPlatform) {
            $this->db->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        } elseif ($platform instanceof SQLitePlatform) {
            $this->db->executeStatement('PRAGMA foreign_keys = OFF');
        }

        try {
            foreach ($existing as $table) {
                $this->db->executeStatement('DELETE FROM ' . $platform->quoteIdentifier($table));
            }
        } finally {
            if ($platform instanceof AbstractMySQLPlatform) {
                $this->db->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
            }
        }
    }

    /**
     * Resets the PostgreSQL sequences past the highest id the data files inserted, so the first
     * row the repository creates afterwards does not reuse an existing id. No-op on other platforms.
     */
    private function resetPostgreSqlSequences(): void
    {
        if (!$this->db->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return;
        }

        $sequences = $this->db->fetchAllAssociative(
            "SELECT seq.relname AS sequence_name, tab.relname AS table_name, attr.attname AS column_name
               FROM pg_class seq
               JOIN pg_depend dep ON dep.objid = seq.oid AND dep.deptype IN ('a', 'i')
               JOIN pg_class tab ON tab.oid = dep.refobjid
               JOIN pg_attribute attr ON attr.attrelid = tab.oid AND attr.attnum = dep.refobjsubid
               JOIN pg_namespace ns ON ns.oid = seq.relnamespace
              WHERE seq.relkind = 'S' AND ns.nspname = current_schema()"
        );

        foreach ($sequences as $sequence) {
            $this->db->executeStatement(sprintf(
                'SELECT setval(%s, COALESCE((SELECT MAX(%s) FROM %s), 0) + 1, false)',
                $this->db->quote((string) $sequence['sequence_name']),
                $this->db->quoteIdentifier((string) $sequence['column_name']),
                $this->db->quoteIdentifier((string) $sequence['table_name'])
            ));
        }
    }

    /**
     * Creates the Exponential Layouts tables from the layouts-core package, in the dialect of the
     * database. Skipped when they exist already, or when no layouts-core package is installed.
     */
    private function importLayoutsSchema(): void
    {
        if ($this->db->createSchemaManager()->tablesExist(['nglayouts_layout'])) {
            $this->output->writeln('<comment>Exponential Layouts tables exist already, not created again.</comment>');

            return;
        }

        $platform = $this->db->getDatabasePlatform();
        if ($platform instanceof SQLitePlatform) {
            $relativeSchemaFile = 'tests/_fixtures/schema/schema.sqlite.sql';
        } elseif ($platform instanceof PostgreSQLPlatform) {
            $relativeSchemaFile = 'resources/data/schema.pgsql.sql';
        } else {
            $relativeSchemaFile = 'resources/data/schema.mysql.sql';
        }

        $candidateFiles = array_map(
            fn (string $package): string => $this->projectDir . '/vendor/' . $package . '/' . $relativeSchemaFile,
            self::LAYOUTS_CORE_PACKAGES
        );

        foreach ($candidateFiles as $candidateFile) {
            if (is_readable($candidateFile)) {
                $this->runQueriesFromFile(realpath($candidateFile) ?: $candidateFile);

                return;
            }
        }

        throw new RuntimeException(sprintf(
            'The media site demo needs the Exponential Layouts tables, but no layouts-core package was found (looked for %s).',
            implode(' and ', $candidateFiles)
        ));
    }

    /**
     * Creates the tables of the Exponential legacy kernel when the project has one: the kernel
     * schema of the database's platform, and on MySQL/MariaDB the legacy extension schema too.
     *
     * Every CREATE TABLE becomes CREATE TABLE IF NOT EXISTS, so the step can run again. Skipped
     * when the project has no ezpublish_legacy directory.
     */
    private function importLegacySchema(): void
    {
        $platform = $this->db->getDatabasePlatform();
        if ($platform instanceof SQLitePlatform) {
            $schemaFile = $this->projectDir . '/ezpublish_legacy/kernel/sql/sqlite/schema.sql';
        } elseif ($platform instanceof PostgreSQLPlatform) {
            $schemaFile = $this->projectDir . '/ezpublish_legacy/kernel/sql/postgresql/kernel_schema.sql';
        } else {
            $schemaFile = $this->projectDir . '/ezpublish_legacy/kernel/sql/mysql/kernel_schema.sql';
        }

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

        $tablesBeforeImport = array_map('strtolower', $this->db->createSchemaManager()->listTableNames());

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
        if ($schemaManager->tablesExist([$probe])) {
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
