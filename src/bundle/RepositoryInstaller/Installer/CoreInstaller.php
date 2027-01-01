<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Query\Query;
use Ibexa\Bundle\RepositoryInstaller\Event\Subscriber\BuildSchemaSubscriber;
use Ibexa\Bundle\RepositoryInstaller\Migration\CurrentSchemaData;
use Ibexa\Bundle\RepositoryInstaller\Migration\Exception\MigrationFailedException;
use Ibexa\Bundle\RepositoryInstaller\Migration\ImportDataMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\InstallSchemaMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\TaggedMigrationsRunner;
use Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaMigrationTag;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaOnlyDependencyFactory;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\Contracts\DoctrineSchema\Database\DatabasePlatformName;
use Ibexa\Contracts\DoctrineSchema\Event\SchemaBuilderEvent;
use Ibexa\DoctrineSchema\Database\DbPlatform\OracleDbPlatform;
use Ibexa\DoctrineSchema\Database\DbPlatform\SqliteDbPlatform;
use RuntimeException;
use Symfony\Component\Console\Helper\ProgressBar;

/**
 * Installer which creates the core database schema.
 */
class CoreInstaller extends DbBasedInstaller implements Installer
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

    /** The first one that is installed is used. */
    private const array LAYOUTS_PACKAGES = ['se7enxweb/layouts-core', 'netgen/layouts-core'];

    /** The core data, the legacy kernel and Exponential Layouts have SQL files for these databases. */
    private const array DATABASES_WITH_OWN_FILES = [
        DatabasePlatformName::MySQL,
        DatabasePlatformName::PostgreSQL,
        DatabasePlatformName::SQLite,
    ];

    /** @var SchemaBuilderInterface */
    protected $schemaBuilder;

    private bool $doctrineMigrationsEnabled;

    private ?TaggedMigrationsRunner $taggedMigrationsRunner;

    private bool $isUsedByExponential = false;

    private bool $isDatabaseChecked = false;

    public function __construct(
        Connection $db,
        SchemaBuilderInterface $schemaBuilder,
        bool $doctrineMigrationsEnabled,
        ?TaggedMigrationsRunner $taggedMigrationsRunner = null
    ) {
        parent::__construct($db);

        $this->schemaBuilder = $schemaBuilder;
        $this->doctrineMigrationsEnabled = $doctrineMigrationsEnabled;
        $this->taggedMigrationsRunner = $taggedMigrationsRunner;
    }

    /**
     * Whether an Exponential outside the project uses the database, from "ibexa.shared_database.used_by_exponential".
     */
    public function setUsedByExponential(bool $isUsedByExponential): void
    {
        $this->isUsedByExponential = $isUsedByExponential;
    }

    /**
     * Has to come before the first change of the database.
     *
     * @throws RuntimeException if Exponential works on the database
     */
    protected function stopIfUsedByExponential(): void
    {
        // Only once: the installation itself creates tables of Exponential in a project that brings one
        if ($this->isDatabaseChecked) {
            return;
        }

        $reason = ExponentialDatabaseCheck::getReasonToStop($this->db, $this->isUsedByExponential);
        if ($reason !== null) {
            throw new RuntimeException($reason);
        }
        $this->isDatabaseChecked = true;
    }

    /**
     * Imports the core database schema.
     *
     * By default, the schema is built by dispatching the legacy event-driven {@see SchemaBuilderEvent},
     * allowing other packages to contribute their own tables via an event subscriber. This is deprecated
     * since 5.0.12 and won't be possible in 6.0.
     *
     * When the "ibexa.installer.doctrine_migrations" setting is enabled, the schema is installed by
     * {@see TaggedMigrationsRunner} instead, which runs every not-yet-executed migration tagged with
     * {@see IbexaMigrationTag::TAG} (core's own {@see InstallSchemaMigration} plus any other package's)
     * via the application's Doctrine Migrations DependencyFactory.
     *
     * @throws Exception
     * @throws RuntimeException if "ibexa.installer.doctrine_migrations" is enabled but
     *     "ibexa/doctrine-migrations" isn't installed/enabled to run the migrations-based path
     * @throws MigrationFailedException if one of those migrations fails
     */
    public function importSchema()
    {
        $this->stopIfUsedByExponential();
        $this->checkSchemaFiles();

        if (!$this->doctrineMigrationsEnabled) {
            $this->triggerSchemaBuilderEventInstallDeprecation();
            $this->executeQueries($this->getQueriesFromSchemaBuilderEvent());

            return;
        }

        if ($this->taggedMigrationsRunner === null) {
            throw new RuntimeException(
                'Enabling "ibexa.installer.doctrine_migrations" requires the "' .
                IbexaOnlyDependencyFactory::SERVICE_ID . '" service (provided by "ibexa/doctrine-migrations", ' .
                'with Ibexa\Bundle\DoctrineMigrations\IbexaDoctrineMigrationsBundle registered) to be available.'
            );
        }

        $this->reportExecutedQueries($this->taggedMigrationsRunner->run());
    }

    /**
     * Has to come before the first change of the database: an installation that cannot be finished must not remove the
     * tables of the one before.
     *
     * @throws RuntimeException if the project has a part without tables for this database
     */
    protected function checkSchemaFiles(): void
    {
        $this->findLayoutsSchemaFile();
        $this->findLegacySchemaFile();
    }

    private function triggerSchemaBuilderEventInstallDeprecation(): void
    {
        $message = 'Running "ibexa:install" without the "ibexa.installer.doctrine_migrations" setting enabled ' .
            'is deprecated and won\'t be possible in 6.0. Enable it to install the database schema and the ' .
            'core bootstrap data by running the Doctrine Migrations provided by "ibexa/doctrine-migrations".';

        trigger_deprecation('ibexa/core', '5.0.12', $message);

        $this->output->writeln(sprintf('<comment>Deprecated since ibexa/core 5.0.12: %s</comment>', $message));
    }

    /**
     * Builds the schema using the event-driven Schema Builder API from the Ibexa DoctrineSchema bundle.
     *
     * If you wish to extend the schema, implement your own EventSubscriber.
     *
     * @see SchemaBuilderEvent
     * @see BuildSchemaSubscriber
     *
     * @return list<Query>
     */
    private function getQueriesFromSchemaBuilderEvent(): array
    {
        $schema = $this->schemaBuilder->buildSchema();
        $databasePlatform = $this->db->getDatabasePlatform();
        // SQLite: substitute SqliteDbPlatform so composite-PK tables don't get
        // AUTOINCREMENT on non-integer columns (SQLite doesn't support that).
        if ($databasePlatform instanceof SqlitePlatform && !($databasePlatform instanceof SqliteDbPlatform)) {
            $databasePlatform = new SqliteDbPlatform();
        }
        $sqls = array_merge(
            $this->getDropSqlStatementsForExistingSchema($schema, $databasePlatform),
            $schema->toSql($databasePlatform)
        );

        return array_map(
            static fn (string $sql): Query => new Query($sql),
            $sqls,
            []
        );
    }

    /**
     * Reports the queries {@see TaggedMigrationsRunner} already executed (and recorded) via the Doctrine
     * Migrations DependencyFactory.
     *
     * @param Query[] $queries
     */
    private function reportExecutedQueries(array $queries): void
    {
        $this->output->writeln(
            sprintf(
                '<info>Executed %d queries on database <comment>%s</comment> (<comment>%s</comment>)</info>',
                count($queries),
                $this->db->getDatabase(),
                $this->db->getDatabasePlatform()->getName()
            )
        );
    }

    /**
     * @param Query[] $queries
     */
    private function executeQueries(array $queries): void
    {
        $queriesCount = count($queries);
        $this->output->writeln(
            sprintf(
                '<info>Executing %d queries on database <comment>%s</comment> (<comment>%s</comment>)</info>',
                $queriesCount,
                $this->db->getDatabase(),
                $this->db->getDatabasePlatform()->getName()
            )
        );
        $progressBar = new ProgressBar($this->output);
        $progressBar->start($queriesCount);

        foreach ($queries as $query) {
            $this->db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            $progressBar->advance(1);
        }

        $progressBar->finish();
        // go to the next line after ProgressBar::finish and add one more extra blank line for readability
        $this->output->writeln(PHP_EOL);
        // clear any leftover progress bar parts in the output buffer
        $progressBar->clear();

        $this->importNetgenLayoutsSchema();
        $this->importLegacySchema();
    }

    /**
     * The file with the nglayouts_* tables for the current database, or null when no layouts-core package is installed.
     */
    protected function findLayoutsSchemaFile(): ?string
    {
        foreach ($this->getLayoutsSchemaCandidates() as $candidateFile) {
            if (\is_readable($candidateFile)) {
                return \realpath($candidateFile) ?: $candidateFile;
            }
        }

        $platformName = DatabaseCapabilitiesResolver::resolve($this->db->getDatabasePlatform())->getName();
        if (!\in_array($platformName, self::DATABASES_WITH_OWN_FILES, true)) {
            foreach (self::LAYOUTS_PACKAGES as $package) {
                if (\is_dir($this->getVendorDirectory() . '/' . $package)) {
                    throw new RuntimeException(\sprintf(
                        'This installer has no schema of Exponential Layouts for the database "%s" (expected as %s in %s).',
                        $platformName->value,
                        $this->getLayoutsSchemaFileName($platformName),
                        $package
                    ));
                }
            }
        }

        return null;
    }

    /**
     * @return string[]
     */
    private function getLayoutsSchemaCandidates(): array
    {
        $relativeSchemaFile = $this->getLayoutsSchemaFileName(
            DatabaseCapabilitiesResolver::resolve($this->db->getDatabasePlatform())->getName()
        );

        return \array_map(
            fn (string $package): string => $this->getVendorDirectory() . '/' . $package . '/' . $relativeSchemaFile,
            self::LAYOUTS_PACKAGES
        );
    }

    private function getLayoutsSchemaFileName(DatabasePlatformName $platformName): string
    {
        return match ($platformName) {
            DatabasePlatformName::MySQL => 'resources/data/schema.mysql.sql',
            DatabasePlatformName::PostgreSQL => 'resources/data/schema.pgsql.sql',
            DatabasePlatformName::SQLite => 'tests/_fixtures/schema/schema.sqlite.sql',
            default => 'resources/data/schema.' . $platformName->value . '.sql',
        };
    }

    /**
     * Seven directory levels up when this package is installed via Composer
     * (vendor/se7enxweb/exponential-platform-dxp-core/src/bundle/RepositoryInstaller/Installer).
     */
    protected function getProjectDirectory(): string
    {
        return \dirname(__DIR__, 7);
    }

    private function getVendorDirectory(): string
    {
        return \dirname(__DIR__, 6);
    }

    /**
     * Load the DBMS-specific Exponential Layouts DDL and create the nglayouts_* tables.
     *
     * The package is looked up under both names it can be installed as:
     * se7enxweb/layouts-core (the fork, which replaces netgen/layouts-core)
     * and netgen/layouts-core (upstream). The first one that carries the
     * schema file for the current database platform is used. When neither
     * is installed the step is skipped, and the installer says so.
     */
    private function importNetgenLayoutsSchema(): void
    {
        $platform = $this->db->getDatabasePlatform();
        $candidateFiles = $this->getLayoutsSchemaCandidates();
        $schemaFile = $this->findLayoutsSchemaFile();

        if ($schemaFile === null) {
            $this->output->writeln(
                \sprintf(
                    '<comment>Exponential Layouts schema not imported: no layouts-core package found. Looked for %s</comment>',
                    \implode(' and ', $candidateFiles)
                )
            );

            return;
        }

        $this->output->writeln(
            \sprintf(
                '<info>Importing Exponential Layouts schema from <comment>%s</comment></info>',
                $schemaFile
            )
        );

        $this->prepareLayoutsTables($schemaFile);
        $this->runQueriesFromFile($schemaFile);

        if ($platform instanceof SqlitePlatform) {
            $seedFile = \dirname(__DIR__, 4) . '/data/sqlite/nglayouts_cleandata.sql';
            if (\is_readable($seedFile)) {
                $this->runQueriesFromFile(\realpath($seedFile));
            }
        }
    }

    /**
     * Called before the schema file of Exponential Platform Layouts runs. Its tables can exist from an earlier
     * installation.
     *
     * @throws Exception
     */
    protected function prepareLayoutsTables(string $schemaFile): void {}

    /**
     * Load the DBMS-specific eZ Publish legacy kernel SQL schema.
     *
     * Creates legacy ez_* tables that exist in ezpublish_legacy/kernel/sql but
     * have no direct Ibexa DXP 5.x equivalent (e.g. ezbasket, ezdiscountrule).
     * Tables that map 1:1 to ibexa_* counterparts are created as lightweight stubs;
     * all legacy SQL queries against those are transparently redirected to their
     * ibexa_* equivalents by the sevenx_exponential_platform_v5_database_connections
     * extension at query time, so stub rows are never written to directly.
     *
     * The installer can run again: what exists is kept, be it a table, a sequence, an
     * index or a constraint. sqlite_sequence (auto-created by SQLite for AUTOINCREMENT
     * tables) does not cause a duplicate-table error.
     *
     * Silently skipped if ezpublish_legacy/kernel/sql is not present.
     */
    private function importLegacySchema(): void
    {
        $platform = $this->db->getDatabasePlatform();
        $schemaFile = $this->findLegacySchemaFile();
        if ($schemaFile === null) {
            return;
        }

        // Rewrite every CREATE TABLE → CREATE TABLE IF NOT EXISTS so that
        // re-running the installer does not fail on existing tables.
        // A statement that already says IF NOT EXISTS keeps it once.
        $sql = (string)\preg_replace(
            '/\bCREATE\s+(VIRTUAL\s+)?TABLE\s++(?!IF\s+NOT\s+EXISTS\b)/i',
            'CREATE $1TABLE IF NOT EXISTS ',
            (string)\file_get_contents($schemaFile)
        );

        // PostgreSQL index names share one namespace per schema, so a legacy index named like
        // a Platform index (sort_key_int on ezcontentobject_attribute and on the Platform's
        // content field table) fails with "relation already exists". The legacy kernel reaches
        // those tables through the Platform tables, so an index that exists is left as it is.
        // MySQL has its indexes in the CREATE TABLE statements, and knows no IF NOT EXISTS for the others.
        if ($platform instanceof PostgreSQLPlatform || $platform instanceof SqlitePlatform) {
            $sql = (string)\preg_replace(
                '/\bCREATE\s+(UNIQUE\s+INDEX|INDEX|SEQUENCE)\s++(?!IF\s+NOT\s+EXISTS\b)/i',
                'CREATE $1 IF NOT EXISTS ',
                $sql
            );
        }

        $queries = \array_filter(\preg_split('(;\s*$)m', $sql));

        // SQLite reserves the sqlite_sequence table for its own AUTOINCREMENT
        // bookkeeping.  The legacy sqlite/schema.sql lists it explicitly as a
        // plain CREATE TABLE statement, which errors even with IF NOT EXISTS
        // ("object name reserved for internal use").  Strip it out.
        $queries = \array_filter($queries, static function (string $q): bool {
            return \stripos(\trim($q), 'create table if not exists sqlite_sequence') === false;
        });

        if (!$this->output->isQuiet()) {
            $this->output->writeln(
                \sprintf(
                    '<info>Executing %d legacy schema queries from <comment>%s</comment> on database <comment>%s</comment></info>',
                    \count($queries),
                    $schemaFile,
                    $this->db->getDatabase()
                )
            );
        }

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
     * The file with the tables of the legacy kernel for the current database, or null when the project has none.
     */
    private function findLegacySchemaFile(): ?string
    {
        $legacyDirectory = $this->getProjectDirectory() . '/ezpublish_legacy';
        if (!\is_dir($legacyDirectory)) {
            return null;
        }

        $platformName = DatabaseCapabilitiesResolver::resolve($this->db->getDatabasePlatform())->getName();
        $schemaDirectory = $legacyDirectory . '/kernel/sql/';
        $schemaFile = $schemaDirectory . match ($platformName) {
            DatabasePlatformName::MySQL => 'mysql/kernel_schema.sql',
            DatabasePlatformName::PostgreSQL => 'postgresql/kernel_schema.sql',
            DatabasePlatformName::SQLite => 'sqlite/schema.sql',
            default => throw new RuntimeException(\sprintf(
                'This installer has no schema of the legacy kernel for the database "%s" (expected as %s).',
                $platformName->value,
                $schemaDirectory . $platformName->value . '/kernel_schema.sql'
            )),
        };

        return \is_readable($schemaFile) ? (\realpath($schemaFile) ?: $schemaFile) : null;
    }

    /**
     * Whether the statement is an ALTER TABLE that adds an index or a constraint the table has already, from an
     * earlier installation in the same database. Neither MySQL nor PostgreSQL has an IF NOT EXISTS for it.
     *
     * @throws Exception
     */
    private function addsWhatExists(string $query): bool
    {
        if (!\preg_match(
            '/^(?:\s|--[^\n]*\n)*ALTER\s+TABLE\s+(?:ONLY\s+)?[`"]?(?<table>\w+)[`"]?\s+ADD\s+'
            . '(?:CONSTRAINT|(?:(?:FULLTEXT|UNIQUE)\s+)?(?:INDEX|KEY))\s+[`"]?(?<name>\w+)[`"]?(?<primary>\s+PRIMARY\s+KEY)?/i',
            $query,
            $match
        )) {
            return false;
        }

        if (!$this->db->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return (int)$this->db->fetchOne(
                'SELECT COUNT(*) FROM information_schema.statistics '
                . 'WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
                [$match['table'], $match['name']]
            ) > 0;
        }

        // A table has one primary key, whatever its name is
        $isPrimaryKey = isset($match['primary']);

        return (int)$this->db->fetchOne(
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
     *
     * @throws Exception
     */
    private function addsColumnThatExists(string $query): bool
    {
        if (
            !$this->db->getDatabasePlatform() instanceof PostgreSQLPlatform
            || !\preg_match(
                '/^(?:\s|--[^\n]*\n)*ALTER\s+TABLE\s+(?:ONLY\s+)?(?<table>\w+)\s+ADD\s+COLUMN\s+(?<column>\w+)\s/i',
                $query,
                $match,
                PREG_OFFSET_CAPTURE
            )
        ) {
            return false;
        }

        [$table, $position] = $match['table'];
        $column = \strtolower($match['column'][0]);
        $definition = $this->getPostgreSqlColumnDefinition($table, $column);
        if ($definition === null) {
            return false;
        }

        $probe = self::LEGACY_COLUMN_PROBE_TABLE;
        $this->db->executeStatement("DROP TABLE IF EXISTS $probe");
        $this->db->executeStatement("CREATE TABLE $probe (LIKE $table)");
        try {
            $this->db->executeStatement("ALTER TABLE $probe DROP COLUMN $column");
            $this->db->executeStatement(\substr_replace($query, $probe, $position, \strlen($table)));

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
     *
     * @throws Exception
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
     * Give tables that already existed before the legacy schema import the columns the
     * legacy kernel's own CREATE TABLE has and they lack.
     *
     * Two cases are covered, on SQLite, PostgreSQL and MySQL alike:
     *
     * - The legacy table itself already existed. Its CREATE TABLE IF NOT EXISTS is then a
     *   no-op, and the legacy kernel's queries (and the legacy indexes that follow) would
     *   reference columns the table never got.
     * - The legacy kernel reaches the table through a Platform table at query time (the legacy
     *   database handler rewrites the table name, see LEGACY_TABLES_ON_PLATFORM_TABLES). The
     *   legacy table is only a stub then, and the Platform table has to carry the legacy
     *   columns, e.g. ezcontentbrowsebookmark.folder_id and priority on ibexa_content_bookmark.
     *
     * The legacy definition is read by creating it once under a probe name and reading the
     * columns back through the schema manager, so no dialect-specific DDL has to be parsed.
     * A column that is NOT NULL without a default is added as nullable, and AUTOINCREMENT is
     * never added to an existing table.
     *
     * @param string[] $tablesBeforeImport lower-case names of the tables that existed before the import
     *
     * @throws Exception
     */
    private function addMissingLegacyColumns(
        string $query,
        array $tablesBeforeImport
    ): void {
        if (!\preg_match('/^(\s*CREATE TABLE IF NOT EXISTS\s+)([`"]?)(\w+)\2(?=\s*\()/i', $query, $match)) {
            return;
        }

        $legacyTable = \strtolower($match[3]);
        $targets = [];
        if (\in_array($legacyTable, $tablesBeforeImport, true)) {
            $targets[] = $legacyTable;
        }
        $platformTable = self::LEGACY_TABLES_ON_PLATFORM_TABLES[$legacyTable] ?? null;
        if ($platformTable !== null && \in_array($platformTable, $tablesBeforeImport, true)) {
            $targets[] = $platformTable;
        }
        if ($targets === []) {
            return;
        }

        $platform = $this->db->getDatabasePlatform();
        $schemaManager = $this->db->createSchemaManager();
        $probe = self::LEGACY_COLUMN_PROBE_TABLE;
        if (\in_array($probe, $this->listAllTableNames(), true)) {
            $schemaManager->dropTable($probe);
        }

        $this->db->executeStatement(
            \substr_replace($query, $match[1] . $match[2] . $probe . $match[2], 0, \strlen($match[0]))
        );
        try {
            $legacyColumns = $schemaManager->listTableColumns($probe);
        } finally {
            $schemaManager->dropTable($probe);
        }

        foreach ($targets as $table) {
            $existing = [];
            foreach ($schemaManager->listTableColumns($table) as $column) {
                $existing[\strtolower($column->getName())] = true;
            }

            foreach ($legacyColumns as $column) {
                if (isset($existing[\strtolower($column->getName())])) {
                    continue;
                }

                $definition = $column->toArray();
                $definition['autoincrement'] = false;
                if ($column->getNotnull() && $column->getDefault() === null) {
                    $definition['notnull'] = false;
                }

                $this->db->executeStatement(\sprintf(
                    'ALTER TABLE %s ADD COLUMN %s',
                    $platform->quoteIdentifier($table),
                    $platform->getColumnDeclarationSQL($platform->quoteIdentifier($column->getName()), $definition)
                ));

                if (!$this->output->isQuiet()) {
                    $this->output->writeln(\sprintf(
                        '<info>Added legacy column <comment>%s</comment> to <comment>%s</comment></info>',
                        $column->getName(),
                        $table
                    ));
                }
            }
        }
    }

    /**
     * Load the full eZ Publish legacy extension SQL schema.
     *
     * Creates legacy ez_* tables used by extensions and admin modules (e.g.
     * ezinformationcollection_attribute, ezenumvalue) that are not in the
     * core kernel schema. The dump lives in ezpublish_legacy/share/ and is
     * a mysqldump of the full legacy table set.
     *
     * Silently skipped if ezpublish_legacy/share/legacy_schema.sql is not present.
     *
     * The dump is MySQL syntax (AUTO_INCREMENT, ENGINE=, /*!...*\/ blocks), so it only runs on
     * MySQL and MariaDB; SQLite and PostgreSQL get the legacy tables from the kernel schema of
     * their own platform (importLegacyKernelSchema above).
     */
    private function importLegacyExtensionSchema(): void
    {
        $platform = $this->db->getDatabasePlatform();
        if (DatabaseCapabilitiesResolver::resolve($platform)->getName() !== DatabasePlatformName::MySQL) {
            return;
        }

        $schemaFile = $this->getProjectDirectory() . '/ezpublish_legacy/share/legacy_schema.sql';

        if (!\is_readable($schemaFile)) {
            return;
        }

        $schemaFile = \realpath($schemaFile) ?: $schemaFile;

        $sql = \file_get_contents($schemaFile);
        if ($sql === false) {
            throw new RuntimeException(\sprintf('Could not read the legacy extension schema from %s', $schemaFile));
        }

        // The dump contains DROP TABLE IF EXISTS statements; they must not run
        // because the database already contains data. Strip them and use IF NOT EXISTS.
        // A failed replacement stops the import, so a DROP TABLE is never executed.
        $sql = \preg_replace('/^DROP TABLE IF EXISTS `[^`]+`;\s*$/m', '', $sql);
        if ($sql === null) {
            throw new RuntimeException(\sprintf('Could not strip the DROP TABLE statements from %s', $schemaFile));
        }
        $sql = \str_ireplace('CREATE TABLE `', 'CREATE TABLE IF NOT EXISTS `', $sql);

        $queries = \array_filter(\preg_split('/;\s*$/m', $sql) ?: []);

        if (!$this->output->isQuiet()) {
            $this->output->writeln(
                \sprintf(
                    '<info>Executing %d legacy extension schema queries from <comment>%s</comment> on database <comment>%s</comment></info>',
                    \count($queries),
                    $schemaFile,
                    $this->db->getDatabase()
                )
            );
        }

        foreach ($queries as $query) {
            $query = \trim($query);
            if ($query === '') {
                continue;
            }
            $this->db->executeStatement($query);
        }
    }

    /**
     * Imports the core bootstrap data.
     *
     * By default, this imports the DBMS-specific "cleandata.sql" file directly. This is deprecated since
     * 5.0.12 and won't be possible in 6.0.
     *
     * When the "ibexa.installer.doctrine_migrations" setting is enabled, this is a no-op instead:
     * {@see ImportDataMigration} is tagged and already runs as part of {@see importSchema()}'s call to
     * {@see TaggedMigrationsRunner}.
     *
     * @throws Exception
     * @throws InvalidArgumentException
     */
    public function importData()
    {
        $this->stopIfUsedByExponential();

        if (!$this->doctrineMigrationsEnabled) {
            $this->importCoreData();
        }
        $this->resetPostgreSqlSequences();
    }

    /**
     * Databases without an SQL file of their own get the rows of the file that is the same for every database.
     *
     * @throws Exception
     */
    private function importCoreData(): void
    {
        $platform = $this->db->getDatabasePlatform();
        $platformName = DatabaseCapabilitiesResolver::resolve($platform)->getName();
        if (\in_array($platformName, self::DATABASES_WITH_OWN_FILES, true)) {
            $this->runQueriesFromFile($this->getKernelSQLFileForDBMS('cleandata.sql'));

            return;
        }

        foreach (CurrentSchemaData::getStatements($platform) as [$statement, $values, $types]) {
            $this->db->executeStatement($statement, $values, $types);
        }
    }

    /**
     * @deprecated 5.0.12 Will be removed in 6.0, together with installing without "ibexa.installer.doctrine_migrations" enabled.
     *
     * @return list<string>
     */
    protected function getDropSqlStatementsForExistingSchema(
        Schema $newSchema,
        AbstractPlatform $databasePlatform
    ): array {
        // Also the tables the project hides from Doctrine, which would be created a second time
        $configuration = $this->db->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(null);
        try {
            $existingSchema = $this->db->getSchemaManager()->createSchema();
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
        $statements = [];
        // reverse table order for clean-up (due to FKs)
        $tables = array_reverse($newSchema->getTables());
        // cleanup pre-existing database
        foreach ($tables as $table) {
            if ($existingSchema->hasTable($table->getName())) {
                // the plain statement of Oracle leaves the table in the recycle bin, and is refused while another table
                // points to this one
                $statements[] = $databasePlatform instanceof OracleDbPlatform
                    ? $databasePlatform->getDropTableForReinstallationSQL($table)
                    : $databasePlatform->getDropTableSQL($table);
            }
        }

        return $statements;
    }

    /**
     * Handle optional import of binary files to var folder.
     */
    public function importBinaries() {}
}
