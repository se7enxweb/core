<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\Contracts\DoctrineSchema\Database\DatabasePlatformName;
use RuntimeException;

/**
 * Creates the tables of Exponential Layouts, for the installers of projects that have it.
 *
 * Needs the project directory of {@see LegacySchemaImportTrait}.
 */
trait LayoutsSchemaImportTrait
{
    private const array LAYOUTS_CORE_PACKAGES = [
        'se7enxweb/layouts-core',
        'netgen/layouts-core',
    ];

    /** Creates the tables of Exponential Layouts on the databases the package has no SQL file for */
    private const string LAYOUTS_TABLES_FILE = 'lib/Persistence/Doctrine/Schema/LayoutsTables.php';

    private const string LAYOUTS_TABLES_CLASS = 'Netgen\\Layouts\\Persistence\\Doctrine\\Schema\\LayoutsTables';

    private const string LAYOUTS_MIGRATIONS_TABLE = 'nglayouts_migration_versions';

    private const string LAYOUTS_MIGRATIONS_NAMESPACE = 'Netgen\\Layouts\\Migrations\\Doctrine\\';

    /**
     * For a project that works without Exponential Layouts too: it keeps the installation going.
     */
    private function importLayoutsSchemaIfInstalled(): void
    {
        $packages = array_filter(
            self::LAYOUTS_CORE_PACKAGES,
            fn (string $package): bool => is_dir($this->projectDir . '/vendor/' . $package)
        );
        if ($packages === []) {
            return;
        }

        try {
            $hasTables = $this->getLayoutsSchemaFile() === null;
        } catch (RuntimeException) {
            $this->output->writeln(
                '<comment>The tables of Exponential Layouts were not created: its package has none for this database.</comment>'
            );

            return;
        }

        $this->importLayoutsSchema();
        if (!$hasTables) {
            $this->addRootRuleGroup();
        }
    }

    /**
     * Every rule belongs to it. The schema file for SQLite does not have it.
     */
    private function addRootRuleGroup(): void
    {
        if ((int) $this->db->fetchOne('SELECT COUNT(*) FROM nglayouts_rule_group') !== 0) {
            return;
        }

        $this->db->insert('nglayouts_rule_group', [
            'id' => 1,
            'status' => 1,
            'uuid' => '00000000-0000-0000-0000-000000000000',
            'depth' => 0,
            'path' => '/1/',
            'parent_id' => null,
            'name' => 'Root',
            'description' => '',
        ]);
        $this->db->insert(
            'nglayouts_rule_group_data',
            ['rule_group_id' => 1, 'enabled' => true, 'priority' => 0],
            ['enabled' => ParameterType::BOOLEAN]
        );
    }

    /**
     * Creates the Exponential Layouts tables from the layouts-core package, in the dialect of the
     * database. Skipped when they exist already.
     */
    private function importLayoutsSchema(): void
    {
        $schemaFile = $this->getLayoutsSchemaFile();
        if ($schemaFile === null) {
            $this->output->writeln('<comment>Exponential Layouts tables exist already, not created again.</comment>');

            return;
        }

        [$packageDir, $relativeSchemaFile] = $schemaFile;
        if ($relativeSchemaFile === self::LAYOUTS_TABLES_FILE) {
            foreach ($this->getLayoutsStatements() as $statement) {
                $this->db->executeStatement($statement);
            }
        } else {
            $file = $packageDir . '/' . $relativeSchemaFile;
            $this->runQueriesFromFile(realpath($file) ?: $file);
        }
        $this->recordLayoutsMigrations($packageDir . '/migrations/Doctrine');
    }

    /**
     * Stops when this database or the project has no schema of Exponential Layouts.
     *
     * @return array{string, string}|null directory of the package and the file in it, null when the tables exist
     */
    private function getLayoutsSchemaFile(): ?array
    {
        if ($this->tableExists('nglayouts_layout')) {
            return null;
        }

        $platformName = DatabaseCapabilitiesResolver::resolve($this->db->getDatabasePlatform())->getName();
        $relativeSchemaFile = match ($platformName) {
            DatabasePlatformName::MySQL => 'resources/data/schema.mysql.sql',
            DatabasePlatformName::PostgreSQL => 'resources/data/schema.pgsql.sql',
            DatabasePlatformName::SQLite => 'tests/_fixtures/schema/schema.sqlite.sql',
            DatabasePlatformName::SQLServer, DatabasePlatformName::Oracle => self::LAYOUTS_TABLES_FILE,
        };

        $candidateFiles = [];
        foreach (self::LAYOUTS_CORE_PACKAGES as $package) {
            $packageDir = $this->projectDir . '/vendor/' . $package;
            $candidateFiles[] = $candidateFile = $packageDir . '/' . $relativeSchemaFile;
            if (is_readable($candidateFile)) {
                if ($relativeSchemaFile === self::LAYOUTS_TABLES_FILE) {
                    $this->getLayoutsStatements();
                }

                return [$packageDir, $relativeSchemaFile];
            }
        }

        throw new RuntimeException(sprintf(
            'The media site demo needs the Exponential Layouts tables, but no layouts-core package was found (looked for %s).',
            implode(' and ', $candidateFiles)
        ));
    }

    /**
     * The statements of the layouts-core package that create its tables with the root rule group.
     *
     * @return list<string>
     *
     * @throws RuntimeException when the package is older than its tables with ids of their own for this database
     */
    private function getLayoutsStatements(): array
    {
        $platform = $this->db->getDatabasePlatform();
        $createSchema = [self::LAYOUTS_TABLES_CLASS, 'createSchema'];
        $getCreateStatements = [self::LAYOUTS_TABLES_CLASS, 'getCreateStatements'];
        $schema = is_callable($createSchema) ? $createSchema($platform) : null;
        if (
            !$schema instanceof Schema
            || !is_callable($getCreateStatements)
            || !$schema->getTable('nglayouts_layout')->getColumn('id')->getAutoincrement()
        ) {
            throw new RuntimeException(sprintf(
                'The media site demo needs a newer layouts-core package on the database "%s": the tables of the installed one give new layouts no id there.',
                DatabaseCapabilitiesResolver::resolve($platform)->getName()->value
            ));
        }

        /** @var list<string> $statements */
        $statements = $getCreateStatements($platform);

        return $statements;
    }

    /**
     * Records the migrations of Exponential Layouts as executed, because the schema file creates the tables in their
     * final form. The MySQL schema file brings this table with its rows, the other ones do not have it.
     */
    private function recordLayoutsMigrations(string $migrationsDir): void
    {
        $migrationFiles = glob($migrationsDir . '/Version*.php') ?: [];
        if ($migrationFiles === [] || $this->tableExists(self::LAYOUTS_MIGRATIONS_TABLE)) {
            return;
        }

        $table = new Table(self::LAYOUTS_MIGRATIONS_TABLE);
        $table->addColumn('version', Types::STRING, ['length' => 191]);
        $table->addColumn('executed_at', Types::DATETIME_MUTABLE, ['notnull' => false]);
        $table->addColumn('execution_time', Types::INTEGER, ['notnull' => false]);
        $table->addPrimaryKeyConstraint(
            PrimaryKeyConstraint::editor()->setUnquotedColumnNames('version')->create()
        );
        $this->db->createSchemaManager()->createTable($table);

        $now = new DateTimeImmutable();
        foreach ($migrationFiles as $migrationFile) {
            $this->db->insert(
                self::LAYOUTS_MIGRATIONS_TABLE,
                [
                    'version' => self::LAYOUTS_MIGRATIONS_NAMESPACE . basename($migrationFile, '.php'),
                    'executed_at' => $now,
                ],
                ['executed_at' => Types::DATETIME_IMMUTABLE]
            );
        }
    }
}
