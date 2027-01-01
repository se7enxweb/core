<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\DoctrineSchema\Importer\SchemaImporter;
use RuntimeException;

/**
 * Installer for the "exponential-media" installation type: the media site demo.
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
 * data/convert_media_data_sql.py. A database without files of its own gets the same tables and rows
 * from data/portable, which holds no SQL. The demo data carries the Exponential Layouts root rule group
 * (and its nglayouts_rule_group_data row), which Layouts itself creates in its Doctrine migration
 * Version010300: the installer creates the Layouts tables from the schema files and runs none of
 * those migrations. The demo images and files are copied from the storage directory
 * of netgen/media-site-data.
 *
 * Running the install again on a database that has the demo gives the state of a fresh install.
 */
class ExponentialMediaInstaller extends CoreInstaller
{
    use LayoutsSchemaImportTrait;
    use LegacySchemaImportTrait;
    use MediaSiteStorageTrait;

    /**
     * Core tables the bootstrap data fills that the media data does not cover. They are emptied
     * too, so the database holds the demo exactly.
     */
    private const array CORE_TABLES_WITHOUT_MEDIA_DATA = [
        'ibexa_url_alias',
    ];

    private const string DATA_DIR = __DIR__ . '/../../../../data';

    /** What visitors sent in forms. It is not part of the demo, so a repeated installation keeps it */
    private const array TABLES_TO_KEEP = [
        'ezinfocollection',
        'ezinfocollection_attribute',
    ];

    public function importSchema(): void
    {
        $this->stopIfUsedByExponential();

        // both stop here if there is no schema for this database
        $this->getLegacySchemaFile();
        if ($this->getMediaFile('media_schema.sql') === null) {
            // an older package has none for it
            $this->getLayoutsSchemaFile();
        }
        // The migrations rename the tables of a site of version 4.6, and can refuse to: nothing is dropped before that
        $hasTablesOfOldVersion = $this->tableExists('ezcontentobject') && !$this->tableExists('ibexa_content');
        if (!$hasTablesOfOldVersion) {
            $this->dropMediaTables();
        }

        parent::importSchema();

        if ($hasTablesOfOldVersion) {
            $this->dropMediaTables();
        }

        $this->importLayoutsSchema();
        $this->importLegacySchema();
        $this->importMediaSchema();
    }

    public function importData(): void
    {
        $this->stopIfUsedByExponential();

        $mediaDataFile = $this->getMediaFile('media_data.sql');

        $this->emptyTables(array_merge(
            $mediaDataFile !== null ? $this->getTablesFilledBy($mediaDataFile) : $this->getTablesOfPortableData(),
            self::CORE_TABLES_WITHOUT_MEDIA_DATA
        ));
        if ($mediaDataFile !== null) {
            $this->runQueriesFromFile($mediaDataFile);
        } else {
            $this->importPortableData();
        }
        DatabaseCapabilitiesResolver::resolve($this->db->getDatabasePlatform())->resetIdCounters($this->db);
    }

    /**
     * The SQL file for this database, null when it has none and takes the portable one.
     */
    private function getMediaFile(string $fileName): ?string
    {
        $filePath = self::DATA_DIR . '/' . $this->getDBMSDataDirectoryName() . '/' . $fileName;

        return is_readable($filePath) ? (realpath($filePath) ?: $filePath) : null;
    }

    private function getPortableSchema(): Schema
    {
        return (new SchemaImporter())->importFromFile(self::DATA_DIR . '/portable/media_schema.yaml');
    }

    private function importMediaSchema(): void
    {
        $mediaSchemaFile = $this->getMediaFile('media_schema.sql');
        if ($mediaSchemaFile !== null) {
            $this->runQueriesFromFile($mediaSchemaFile);

            return;
        }

        // A migration of one of the bundles can have created its table already
        $schema = $this->getPortableSchema();
        foreach ($this->getTableNames($schema) as $table) {
            if ($this->tableExists($table)) {
                $schema->dropTable($table);
            }
        }

        foreach ($schema->toSql($this->db->getDatabasePlatform()) as $statement) {
            $this->db->executeStatement($statement);
        }
    }

    /**
     * Inserts the rows of the portable file. It is read line by line: an object names a table and its columns, the
     * lists after it are the rows.
     */
    private function importPortableData(): void
    {
        $this->output->writeln('<info>Inserting the media site demo data</info>');

        $capabilities = DatabaseCapabilitiesResolver::resolve($this->db->getDatabasePlatform());
        $this->executeIfAny($capabilities->getForeignKeyChecksSql(false));

        try {
            $this->db->transactional(function (): void {
                $statement = '';
                $current = [];
                foreach ($this->readPortableData() as ['table' => $table, 'columns' => $columns, 'values' => $values]) {
                    if ($current !== [$table, $columns]) {
                        $current = [$table, $columns];
                        $statement = $this->getInsertStatement($table, $columns);
                    }

                    $this->db->executeStatement($statement, $values, array_map(
                        static fn (string | int | null $value): ParameterType => match (true) {
                            $value === null => ParameterType::NULL,
                            is_int($value) => ParameterType::INTEGER,
                            default => ParameterType::STRING,
                        },
                        $values
                    ));
                }
            });
        } finally {
            $this->executeIfAny($capabilities->getForeignKeyChecksSql(true));
        }
    }

    /**
     * @param list<string> $columns
     */
    private function getInsertStatement(
        string $table,
        array $columns
    ): string {
        $platform = $this->db->getDatabasePlatform();

        return sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $platform->quoteSingleIdentifier($table),
            implode(', ', array_map($platform->quoteSingleIdentifier(...), $columns)),
            implode(', ', array_fill(0, count($columns), '?'))
        );
    }

    /**
     * @return iterable<array{table: string, columns: list<string>, values: list<string|int|null>}> one for each row
     */
    private function readPortableData(): iterable
    {
        $filePath = self::DATA_DIR . '/portable/media_data.jsonl';
        $file = @fopen($filePath, 'r');
        if ($file === false) {
            throw new RuntimeException(sprintf('The media site demo data cannot be read: %s', $filePath));
        }

        $table = '';
        /** @var list<string> $columns */
        $columns = [];
        try {
            while (($line = fgets($file)) !== false) {
                $values = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
                if (isset($values['table'], $values['columns'])) {
                    ['table' => $table, 'columns' => $columns] = $values;
                } else {
                    yield ['table' => $table, 'columns' => $columns, 'values' => $values];
                }
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * @return list<string>
     */
    private function getTablesOfPortableData(): array
    {
        $tables = [];
        foreach ($this->readPortableData() as ['table' => $table]) {
            $tables[$table] = $table;
        }

        return array_values($tables);
    }

    /**
     * Drops the tables importMediaSchema() creates, so that it creates them anew, except for
     * {@see self::TABLES_TO_KEEP}.
     */
    private function dropMediaTables(): void
    {
        $platform = $this->db->getDatabasePlatform();
        foreach (array_diff($this->getMediaTables(), self::TABLES_TO_KEEP) as $table) {
            if ($this->tableExists($table)) {
                $this->db->executeStatement($platform->getDropTableSQL($platform->quoteSingleIdentifier($table)));
            }
        }
    }

    /**
     * @return list<string>
     */
    private function getMediaTables(): array
    {
        $mediaSchemaFile = $this->getMediaFile('media_schema.sql');
        if ($mediaSchemaFile === null) {
            return $this->getTableNames($this->getPortableSchema());
        }

        preg_match_all(
            '/CREATE TABLE IF NOT EXISTS\s+[`"]?(\w+)[`"]?/i',
            (string) file_get_contents($mediaSchemaFile),
            $matches
        );

        return array_values(array_unique($matches[1]));
    }

    /**
     * @return list<string>
     */
    private function getTableNames(Schema $schema): array
    {
        return array_map(
            static fn (Table $table): string => $table->getObjectName()->getUnqualifiedName()->getValue(),
            array_values($schema->getTables())
        );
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

        $capabilities = DatabaseCapabilitiesResolver::resolve($platform);
        $this->executeIfAny($capabilities->getForeignKeyChecksSql(false));

        try {
            foreach ($capabilities->getEmptyTablesSql(array_map([$platform, 'quoteIdentifier'], $existing)) as $statement) {
                $this->db->executeStatement($statement);
            }
        } finally {
            $this->executeIfAny($capabilities->getForeignKeyChecksSql(true));
        }
    }

    private function executeIfAny(?string $statement): void
    {
        if ($statement !== null) {
            $this->db->executeStatement($statement);
        }
    }
}
