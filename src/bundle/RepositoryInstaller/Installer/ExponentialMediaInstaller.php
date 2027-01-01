<?php

/**
 * @copyright Copyright (C) Exponential Platform Contributors. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

/**
 * Installer for the Exponential Platform "exponential-media" installation type.
 *
 * Provides a cross-DBMS (MySQL/MariaDB, PostgreSQL, SQLite) alternative to the
 * MySQL-only "netgen-media" installer. The full schema is built via Doctrine's
 * SchemaBuilder (inherited from CoreInstaller), and platform-specific seed data
 * is loaded from data/{mysql,sqlite,postgresql}/media_data.sql.
 *
 * Usage:
 *   bin/console exponential:install exponential-media
 */
class ExponentialMediaInstaller extends CoreInstaller
{
    private const MEDIA_SITE_DATA_PACKAGES = [
        'netgen/media-site-data',
        'se7enxweb/media-site-data',
    ];

    /** What visitors sent in forms. It is not part of the demo, so a repeated installation keeps it */
    private const TABLES_TO_KEEP = [
        'ezinfocollection',
        'ezinfocollection_attribute',
    ];

    private string $projectDir;

    private string $storagePath;

    public function setProjectDir(string $projectDir): void
    {
        $this->projectDir = $projectDir;
    }

    public function setStoragePath(string $storagePath): void
    {
        $this->storagePath = $storagePath;
    }

    /**
     * Import the media-site demo data using the DBMS-appropriate SQL file.
     *
     * Replaces the base CoreInstaller::importData() (which loads cleandata.sql)
     * with the richer media_data.sql that includes layouts, content, tags and
     * nglayouts configuration for the Netgen Media site demo.
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException
     * @throws RuntimeException before the first change of the database, if Exponential uses it or Layouts is missing
     */
    public function importSchema(): void
    {
        $this->stopIfUsedByExponential();

        // The demo data fills the Layouts tables: stop before a table is dropped, not in the middle of the data
        if ($this->findLayoutsSchemaFile() === null) {
            throw new RuntimeException(
                'The "exponential-media" installation needs Exponential Platform Layouts, which is not installed. '
                . 'Add it with "php bin/add-netgen-layouts" (PHP 8.4 or later) or install "exponential-oss". '
                . 'The database was not changed.'
            );
        }

        $this->checkSchemaFiles();
        $mediaSchemaFile = $this->getKernelSQLFileForDBMS('media_schema.sql');
        // The migrations rename the tables of a site of version 4.6, and can refuse to: nothing is dropped before that
        $hasTablesOfOldVersion = ExponentialDatabase::hasTables($this->db, ['ezcontentobject'])
            && !ExponentialDatabase::hasTables($this->db, ['ibexa_content']);
        if (!$hasTablesOfOldVersion) {
            $this->dropMediaSchemaTables($mediaSchemaFile);
        }

        parent::importSchema();

        if ($hasTablesOfOldVersion) {
            $this->dropMediaSchemaTables($mediaSchemaFile);
        }
        $this->runQueriesFromFile($mediaSchemaFile);
    }

    /**
     * Drop the tables media_schema.sql creates, before anything else is created.
     *
     * media_schema.sql uses CREATE TABLE IF NOT EXISTS, and the Platform schema drop only
     * covers the tables the schema builder knows. Without this, running the install a second
     * time kept the old rows of these tables and the seed data failed on a duplicate key
     * (novaseo_meta). Dropping them first gives a repeated install the state of a fresh one,
     * except for {@see self::TABLES_TO_KEEP}.
     */
    private function dropMediaSchemaTables(string $mediaSchemaFile): void
    {
        \preg_match_all('/CREATE TABLE IF NOT EXISTS\s+[`"]?(\w+)[`"]?/i', (string) \file_get_contents($mediaSchemaFile), $matches);
        $platform = $this->db->getDatabasePlatform();
        $schemaManager = $this->db->createSchemaManager();
        foreach (\array_diff(\array_unique($matches[1]), self::TABLES_TO_KEEP) as $table) {
            if ($schemaManager->tablesExist([$table])) {
                $this->db->executeStatement('DROP TABLE ' . $platform->quoteIdentifier($table));
            }
        }
    }

    /**
     * The schema files of Exponential Platform Layouts for MySQL and SQLite drop their tables first, the one for
     * PostgreSQL keeps them. The demo data has the same layouts every time, and would fail on a duplicate key.
     */
    protected function prepareLayoutsTables(string $schemaFile): void
    {
        $platform = $this->db->getDatabasePlatform();
        if (!$platform instanceof PostgreSQLPlatform) {
            return;
        }

        \preg_match_all('/CREATE TABLE IF NOT EXISTS\s+"?(\w+)"?/i', (string) \file_get_contents($schemaFile), $matches);
        if ($matches[1] === []) {
            return;
        }

        // In one statement, because the tables reference each other. A project can hide them from Doctrine, so the
        // database is asked with IF EXISTS
        $this->db->executeStatement(
            'DROP TABLE IF EXISTS ' . \implode(', ', \array_map($platform->quoteIdentifier(...), $matches[1]))
        );
    }

    public function importData(): void
    {
        $this->stopIfUsedByExponential();

        $this->runQueriesFromFile($this->getKernelSQLFileForDBMS('media_data.sql'));
        $this->resetPostgreSqlSequences();
    }

    /**
     * Copy the demo storage directory (images, files, …) from the vendor package
     * to the project's public storage path.
     *
     * Skipped when no package with the demo files is installed or when the target
     * already contains files (idempotent re-install safety).
     */
    public function importBinaries(): void
    {
        $source = null;
        foreach (self::MEDIA_SITE_DATA_PACKAGES as $package) {
            $candidate = $this->projectDir . '/vendor/' . $package . '/netgen-media/storage';
            if (\is_dir($candidate)) {
                $source = $candidate;
                break;
            }
        }

        if ($source === null) {
            $this->output->writeln(
                '<comment>Demo storage not copied: no package with the demo files is installed.</comment>'
            );

            return;
        }

        $target = $this->projectDir . '/' . \ltrim($this->storagePath, '/');
        $fs = new Filesystem();
        $this->createDirectory($fs, $target);

        if ($this->holdsFiles($target)) {
            $this->output->writeln(
                \sprintf(
                    '<comment>Storage directory <info>%s</info> already exists and is not empty, skipping creation...</comment>',
                    $target
                )
            );

            return;
        }

        $this->output->writeln(\sprintf('Copying storage directory to <info>%s</info>', $target));

        $fs->mirror($source, $target);
    }

    /**
     * A project may ship the empty directory with a placeholder, as Git keeps no empty directories.
     */
    private function holdsFiles(string $directory): bool
    {
        $files = (new Finder())
            ->files()
            ->ignoreDotFiles(false)
            ->ignoreVCS(false)
            ->ignoreVCSIgnored(false)
            ->notName(['.gitkeep', '.gitignore'])
            ->in($directory);

        return $files->hasResults();
    }

    /**
     * Creates a directory, also where a link on the way leads to one that does not exist yet: a project with the
     * Exponential legacy kernel keeps its files elsewhere and links the storage directory there.
     */
    private function createDirectory(
        Filesystem $filesystem,
        string $directory
    ): void {
        if (\is_dir($directory)) {
            return;
        }

        $parent = \dirname($directory);
        $this->createDirectory($filesystem, $parent);

        if (!\is_link($directory)) {
            $filesystem->mkdir($directory);

            return;
        }

        $target = (string)\readlink($directory);
        $this->createDirectory(
            $filesystem,
            $filesystem->isAbsolutePath($target) ? $target : \realpath($parent) . '/' . $target
        );
    }
}
