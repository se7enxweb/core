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
    use LegacySchemaImportTrait;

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

    private string $storagePath = 'public/var/site/storage';

    public function setStoragePath(string $storagePath): void
    {
        $this->storagePath = $storagePath;
    }

    public function importSchema(): void
    {
        $this->stopIfUsedByExponential();

        $mediaSchemaFile = $this->getMediaSQLFile('media_schema.sql');
        // The migrations rename the tables of a site of version 4.6, and can refuse to: nothing is dropped before that
        $hasTablesOfOldVersion = $this->tableExists('ezcontentobject') && !$this->tableExists('ibexa_content');
        if (!$hasTablesOfOldVersion) {
            $this->dropTablesCreatedBy($mediaSchemaFile);
        }

        parent::importSchema();

        if ($hasTablesOfOldVersion) {
            $this->dropTablesCreatedBy($mediaSchemaFile);
        }

        $this->importLayoutsSchema();
        $this->importLegacySchema();
        $this->runQueriesFromFile($mediaSchemaFile);
    }

    public function importData(): void
    {
        $this->stopIfUsedByExponential();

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
        foreach (array_unique($matches[1]) as $table) {
            if ($this->tableExists($table)) {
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
     * Tables the project hides from Doctrine with a schema assets filter are emptied too: the
     * Exponential Platform Nexus project hides nglayouts_*, and the root rule group the
     * layouts-core MySQL and PostgreSQL schema files insert would otherwise still be there when
     * the demo data inserts it.
     *
     * @param list<string> $tables
     */
    private function emptyTables(array $tables): void
    {
        $platform = $this->db->getDatabasePlatform();
        $allTables = $this->listAllTableNames();
        $existing = array_values(array_filter(
            array_unique($tables),
            static fn (string $table): bool => in_array(strtolower($table), $allTables, true)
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
        if ($this->tableExists('nglayouts_layout')) {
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
}
