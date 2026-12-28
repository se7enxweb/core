<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DBALException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySqlPlatform;
use Doctrine\DBAL\Platforms\PostgreSqlPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Query\Query;
use Ibexa\Bundle\RepositoryInstaller\Adoption\ForeignColumnTypes;
use Ibexa\Bundle\RepositoryInstaller\Event\Subscriber\BuildSchemaSubscriber;
use Ibexa\Bundle\RepositoryInstaller\Migration\Exception\MigrationFailedException;
use Ibexa\Bundle\RepositoryInstaller\Migration\ImportDataMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\InstallSchemaMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\TaggedMigrationsRunner;
use Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaMigrationTag;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaOnlyDependencyFactory;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Contracts\DoctrineSchema\Event\SchemaBuilderEvent;
use Ibexa\DoctrineSchema\Database\DbPlatform\SqliteDbPlatform;
use RuntimeException;
use Symfony\Component\Console\Helper\ProgressBar;

/**
 * Installer which creates the core database schema.
 */
class CoreInstaller extends DbBasedInstaller implements Installer
{
    /** @var SchemaBuilderInterface */
    protected $schemaBuilder;

    private bool $doctrineMigrationsEnabled;

    private ?TaggedMigrationsRunner $taggedMigrationsRunner;

    private string $projectDir;

    /**
     * @param string $projectDir Kernel project directory (for locating ezpublish_legacy)
     */
    public function __construct(
        Connection $db,
        SchemaBuilderInterface $schemaBuilder,
        bool $doctrineMigrationsEnabled,
        ?TaggedMigrationsRunner $taggedMigrationsRunner = null,
        string $projectDir = ''
    ) {
        parent::__construct($db);

        $this->schemaBuilder = $schemaBuilder;
        $this->doctrineMigrationsEnabled = $doctrineMigrationsEnabled;
        $this->taggedMigrationsRunner = $taggedMigrationsRunner;
        $this->projectDir = $projectDir;
    }

    /**
     * Imports the core database schema.
     *
     * By default, the schema is built by dispatching the legacy event-driven {@see SchemaBuilderEvent},
     * allowing other packages to contribute their own tables via an event subscriber.
     *
     * When the "ibexa.installer.doctrine_migrations" setting is enabled, the schema is installed by
     * {@see TaggedMigrationsRunner} instead, which runs every not-yet-executed migration tagged with
     * {@see IbexaMigrationTag::TAG} (core's own {@see InstallSchemaMigration} plus any other package's)
     * via the application's Doctrine Migrations DependencyFactory.
     *
     * @throws DBALException
     * @throws RuntimeException if "ibexa.installer.doctrine_migrations" is enabled but
     *     "ibexa/doctrine-migrations" isn't installed/enabled to run the migrations-based path
     * @throws MigrationFailedException if one of those migrations fails
     */
    public function importSchema()
    {
        if (!$this->doctrineMigrationsEnabled) {
            $this->executeQueries($this->getQueriesFromSchemaBuilderEvent());
            $this->importLegacySchemas();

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
        $this->importLegacySchemas();
    }

    /**
     * The Exponential Layouts tables and the legacy kernel's own tables, after the Platform schema.
     */
    private function importLegacySchemas(): void
    {
        $this->importNetgenLayoutsSchema();
        $this->importLegacyKernelSchema();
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
        if ($databasePlatform instanceof SqlitePlatform) {
            $this->allowRowsWithoutId($schema);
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
     * Exponential up to 6.0.14 inserts a row without its id and numbers it right after that, in the same transaction.
     * SQLite numbers rows itself only if the id is the whole key, so in the other tables the id must not be mandatory,
     * as in Exponential's own schema.
     */
    private function allowRowsWithoutId(Schema $schema): void
    {
        foreach ($schema->getTables() as $table) {
            $primaryKey = $table->hasPrimaryKey() ? $table->getPrimaryKey() : null;
            if ($primaryKey === null || count($primaryKey->getColumns()) < 2) {
                continue;
            }
            foreach ($table->getColumns() as $column) {
                if ($column->getAutoincrement()) {
                    $column->setNotnull(false);
                }
            }
        }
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
    }

    /**
     * Imports the core bootstrap data.
     *
     * By default, this imports the DBMS-specific "cleandata.sql" file directly.
     *
     * When the "ibexa.installer.doctrine_migrations" setting is enabled, this is a no-op instead:
     * {@see ImportDataMigration} is tagged and already runs as part of {@see importSchema()}'s call to
     * {@see TaggedMigrationsRunner}.
     *
     * @throws DBALException
     * @throws InvalidArgumentException
     */
    public function importData()
    {
        if (!$this->doctrineMigrationsEnabled) {
            $this->runQueriesFromFile($this->getKernelSQLFileForDBMS('cleandata.sql'));
        }
        $this->importLegacyKernelData();

        // One published version per content item. The legacy kernel and the Platform use the same
        // version statuses (0 draft, 1 published, 2 pending, 3 archived, 5 internal draft): a
        // published version that is not the content item's current version (one the legacy seed
        // data brought in) is an archived one. The current version stays published.
        $this->db->exec(
            'UPDATE ezcontentobject_version SET status = 3'
            . ' WHERE status = 1'
            . ' AND version <> (SELECT current_version FROM ezcontentobject WHERE id = contentobject_id)'
        );

        // Fix ezxmltext data_text values: legacy SQL dumps store newlines as the two-character
        // sequence backslash + n (literal \n) rather than as the real newline character (0x0A).
        // PHP's DOMDocument::loadXML() rejects the literal \n between the XML declaration and
        // the root element with "Start tag expected, '<' not found", so we normalise all stored
        // ezxmltext data_text values to use real newlines after import.
        // MySQL and MariaDB turn \n in a string literal into a newline when the dump is
        // imported, so only SQLite and PostgreSQL keep the two characters. The strings are
        // bound as parameters: CHAR(10) is not PostgreSQL, which failed on it with a syntax error.
        if (!$this->db->getDatabasePlatform() instanceof MySqlPlatform) {
            $this->db->executeStatement(
                'UPDATE ezcontentobject_attribute'
                . ' SET data_text = REPLACE(data_text, ?, ?)'
                . " WHERE data_type_string = 'ezxmltext'",
                ['\\n', "\n"]
            );
        }

        // Remove any SiteAccess limitations — they contain CRC32 hashes of siteaccess
        // names specific to the original eZ Publish demo install and would block
        // anonymous login on any other siteaccess name.
        $this->db->exec(
            'DELETE FROM ezpolicy_limitation_value WHERE limitation_id IN'
            . ' (SELECT id FROM ezpolicy_limitation WHERE identifier = \'SiteAccess\')'
        );
        $this->db->exec("DELETE FROM ezpolicy_limitation WHERE identifier = 'SiteAccess'");
    }

    /**
     * @return list<string>
     */
    protected function getDropSqlStatementsForExistingSchema(
        Schema $newSchema,
        AbstractPlatform $databasePlatform
    ): array {
        ForeignColumnTypes::register($this->db);
        $existingSchema = $this->db->getSchemaManager()->createSchema();
        $statements = [];
        // reverse table order for clean-up (due to FKs)
        $tables = array_reverse($newSchema->getTables());
        // cleanup pre-existing database
        foreach ($tables as $table) {
            if ($existingSchema->hasTable($table->getName())) {
                $statements[] = $databasePlatform->getDropTableSQL($table);
            }
        }

        return $statements;
    }

    /**
     * Handle optional import of binary files to var folder.
     */
    public function importBinaries() {}

    /**
     * {@inheritdoc}
     */
    public function createConfiguration() {}

    /**
     * Import the legacy kernel's own tables (CREATE TABLE IF NOT EXISTS).
     *
     * Uses IF NOT EXISTS to skip tables already created by the Ibexa SchemaBuilder. On SQLite
     * it also imports the ezflow schema when available; on MySQL, MariaDB and PostgreSQL it
     * imports the kernel schema of that platform (importLegacyKernelSchemaForServerPlatform).
     * Silently skipped when ezpublish_legacy is not present.
     */
    private function importLegacyKernelSchema(): void
    {
        if (empty($this->projectDir)) {
            return;
        }

        if (!$this->db->getDatabasePlatform() instanceof SqlitePlatform) {
            $this->importLegacyKernelSchemaForServerPlatform();

            return;
        }

        $legacyDir = $this->projectDir . '/ezpublish_legacy';

        $schemaFile = $legacyDir . '/kernel/sql/sqlite/schema.sql';
        if (\is_readable($schemaFile)) {
            $this->output->writeln('<info>Importing legacy kernel schema...</info>');
            $sql = $this->readSqlFile($schemaFile);
            // Avoid "already exists" for tables created by Ibexa SchemaBuilder, and for all of them in a database
            // Exponential has used
            $sql = $this->replacePattern('/\bCREATE\s+((?:VIRTUAL\s+)?TABLE|(?:UNIQUE\s+)?INDEX)\s+(?!IF\s+NOT\s+EXISTS\b)/', 'CREATE $1 IF NOT EXISTS ', $sql);
            $queries = $this->splitSqlStatements($sql);
            foreach ($queries as $query) {
                // sqlite_sequence is an internal SQLite table; skip any reference to it
                if (\stripos($query, 'sqlite_sequence') !== false) {
                    continue;
                }
                $this->addMissingLegacyColumns($query);
                $this->db->exec($query);
            }
        }

        // ezflow extension schema (if present)
        $ezflowSchema = $legacyDir . '/extension/ezflow/sql/sqlite/sqlite.sql';
        if (\is_readable($ezflowSchema)) {
            $this->output->writeln('<info>Importing ezflow schema...</info>');
            $sql = $this->readSqlFile($ezflowSchema);
            $sql = $this->replacePattern('/\bCREATE\s+((?:VIRTUAL\s+)?TABLE|(?:UNIQUE\s+)?INDEX)\s+(?!IF\s+NOT\s+EXISTS\b)/', 'CREATE $1 IF NOT EXISTS ', $sql);
            $queries = $this->splitSqlStatements($sql);
            foreach ($queries as $query) {
                if (\stripos($query, 'sqlite_sequence') !== false) {
                    continue;
                }
                $this->db->exec($query);
            }
        }
    }

    /**
     * Import the legacy kernel schema on MySQL, MariaDB and PostgreSQL.
     *
     * The Platform schema has no copy of the tables only the legacy kernel uses (ezbasket,
     * ezdiscountrule, ezsession and the rest). Without them every legacy siteaccess failed
     * with "Table ... doesn't exist" as soon as mysqli reports errors as exceptions (PHP 8.1
     * and later). The kernel schema of the database platform is read from
     * ezpublish_legacy/kernel/sql/<mysql|postgresql>/kernel_schema.sql.
     *
     * A table the Platform schema already created keeps its definition, keys and indexes; it
     * only gets the legacy columns it lacks. The statements that would change it (ALTER TABLE,
     * CREATE INDEX on it) are left out, and the rest uses IF NOT EXISTS, so the import can run
     * on a database the installer has filled before. On MySQL and MariaDB the extension tables
     * from ezpublish_legacy/share/legacy_schema.sql follow.
     */
    private function importLegacyKernelSchemaForServerPlatform(): void
    {
        $isPostgreSql = $this->db->getDatabasePlatform() instanceof PostgreSqlPlatform;
        $legacyDir = $this->projectDir . '/ezpublish_legacy';
        $schemaFile = $legacyDir . '/kernel/sql/' . ($isPostgreSql ? 'postgresql' : 'mysql') . '/kernel_schema.sql';
        if (!\is_readable($schemaFile)) {
            return;
        }

        $queries = $this->splitLegacySqlFile($schemaFile);
        $this->output->writeln(\sprintf(
            '<info>Executing %d legacy kernel schema queries from <comment>%s</comment></info>',
            \count($queries),
            $schemaFile
        ));

        $tablesBeforeImport = \array_map('strtolower', $this->db->getSchemaManager()->listTableNames());
        foreach ($queries as $query) {
            if (\preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"]?(\w+)/i', $query, $match)) {
                $query = $this->replacePattern('/^CREATE\s+TABLE\s+(?!IF\s+NOT\s+EXISTS\s)/i', 'CREATE TABLE IF NOT EXISTS ', $query);
                if (\in_array(\strtolower($match[1]), $tablesBeforeImport, true)) {
                    $this->addMissingLegacyColumnsOnServerPlatform($query, \strtolower($match[1]));
                    continue;
                }
            } elseif (
                \preg_match('/^ALTER\s+TABLE\s+(?:ONLY\s+)?[`"]?(\w+)/i', $query, $match)
                || \preg_match('/^CREATE\s+(?:UNIQUE\s+)?INDEX\s+.*?\sON\s+(?:ONLY\s+)?[`"]?(\w+)/is', $query, $match)
            ) {
                if (\in_array(\strtolower($match[1]), $tablesBeforeImport, true)) {
                    continue;
                }
                if ($isPostgreSql) {
                    $query = $this->replacePattern('/^CREATE\s+(UNIQUE\s+)?INDEX\s+(?!IF\s+NOT\s+EXISTS\s)/i', 'CREATE $1INDEX IF NOT EXISTS ', $query);
                }
            } elseif ($isPostgreSql) {
                $query = $this->replacePattern('/^CREATE\s+SEQUENCE\s+(?!IF\s+NOT\s+EXISTS\s)/i', 'CREATE SEQUENCE IF NOT EXISTS ', $query);
            }

            $this->db->executeStatement($query);
        }

        if ($isPostgreSql) {
            return;
        }

        // A mysqldump of the extension tables (ezinformationcollection_attribute, ezenumvalue
        // ...). Its DROP TABLE statements must not run against the tables just created.
        $extensionSchemaFile = $legacyDir . '/share/legacy_schema.sql';
        if (!\is_readable($extensionSchemaFile)) {
            return;
        }
        $queries = \array_filter(
            $this->splitLegacySqlFile($extensionSchemaFile),
            static function (string $query): bool {
                return !\preg_match('/^DROP\s+TABLE/i', $query);
            }
        );
        $this->output->writeln(\sprintf(
            '<info>Executing %d legacy extension schema queries from <comment>%s</comment></info>',
            \count($queries),
            $extensionSchemaFile
        ));
        foreach ($queries as $query) {
            $this->db->executeStatement(
                $this->replacePattern('/^CREATE\s+TABLE\s+(?!IF\s+NOT\s+EXISTS\s)/i', 'CREATE TABLE IF NOT EXISTS ', $query)
            );
        }
    }

    /**
     * The statements of a legacy SQL file, without the comment lines, so that a comment that
     * ends in a semicolon does not split a statement and every statement starts with its verb.
     *
     * @return string[]
     */
    private function splitLegacySqlFile(string $file): array
    {
        $sql = $this->replacePattern('/^\s*--.*$/m', '', $this->readSqlFile($file));

        return \array_values(\array_filter(\array_map('trim', $this->splitSqlStatements($sql))));
    }

    /**
     * The MySQL and PostgreSQL counterpart of addMissingLegacyColumns(): a legacy table the
     * Platform schema already created keeps it, and gets the columns only the legacy kernel's
     * CREATE TABLE has, so that the legacy indexes on them and the legacy queries work.
     *
     * The legacy definition is read by creating it once under a probe name and reading the
     * columns back through the schema manager, so no dialect-specific DDL has to be parsed.
     * A column that is NOT NULL without a default is added as nullable, and AUTOINCREMENT is
     * never added to an existing table.
     *
     * @param string $table lower-case name of the existing table
     */
    private function addMissingLegacyColumnsOnServerPlatform(
        string $query,
        string $table
    ): void {
        if (!\preg_match('/^(CREATE TABLE IF NOT EXISTS\s+)([`"]?)(\w+)\2(?=\s*\()/i', $query, $match)) {
            return;
        }

        $platform = $this->db->getDatabasePlatform();
        $schemaManager = $this->db->getSchemaManager();
        $probe = 'exp_legacy_column_probe';
        if ($schemaManager->tablesExist([$probe])) {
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
                'ALTER TABLE %s ADD %s',
                $platform->quoteIdentifier($table),
                $platform->getColumnDeclarationSQL($platform->quoteIdentifier($column->getName()), $definition)
            ));
            $this->output->writeln(\sprintf(
                '<info>Added legacy column <comment>%s</comment> to <comment>%s</comment></info>',
                $column->getName(),
                $table
            ));
        }
    }

    /**
     * A legacy CREATE TABLE for a table the Ibexa SchemaBuilder already created is skipped by
     * IF NOT EXISTS, so columns only the legacy kernel has (ezcontentobject_trash.trashed_by and
     * trashed_via, for one) would be missing, and the legacy indexes on them fail. Add each such
     * column to the existing table first. SQLite's ADD COLUMN takes no PRIMARY KEY and needs a
     * default for NOT NULL, so those parts are left out where they cannot apply.
     */
    private function addMissingLegacyColumns(string $query): void
    {
        if (!\preg_match('/^\s*CREATE TABLE IF NOT EXISTS\s+[`"]?(\w+)[`"]?\s*\(/i', $query, $table)) {
            return;
        }
        $existing = \array_map(
            'strtolower',
            \array_column($this->db->fetchAllAssociative('PRAGMA table_info("' . $table[1] . '")'), 'name')
        );
        if ($existing === []) {
            return;
        }
        // one column per line: "  `name` type ..." or ",  `name` type ..."; constraints are not quoted
        \preg_match_all('/^\s*,?\s*`(\w+)`\s+(.+?)\s*$/m', $query, $columns, PREG_SET_ORDER);
        foreach ($columns as [, $name, $definition]) {
            if (\in_array(\strtolower($name), $existing, true)) {
                continue;
            }
            $definition = \trim($this->replacePattern('/\b(PRIMARY KEY|AUTOINCREMENT)\b/i', '', \rtrim($definition, ',')));
            if (\stripos($definition, 'NOT NULL') !== false && \stripos($definition, 'DEFAULT') === false) {
                $definition = \trim($this->replacePattern('/\bNOT NULL\b/i', '', $definition));
            }
            $this->db->exec('ALTER TABLE "' . $table[1] . '" ADD COLUMN `' . $name . '` ' . $definition);
        }
    }

    /**
     * Import legacy eZ Publish kernel seed data.
     *
     * Runs AFTER our cleandata.sql so that our customised rows take precedence.
     * Uses INSERT OR IGNORE INTO so duplicate primary keys (shared tables already
     * seeded by our cleandata.sql) are silently skipped.
     * Silently skipped when ezpublish_legacy is not present or on non-SQLite platforms.
     */
    private function importLegacyKernelData(): void
    {
        if (!$this->db->getDatabasePlatform() instanceof SqlitePlatform || empty($this->projectDir)) {
            return;
        }

        $cleanDataFile = $this->projectDir . '/ezpublish_legacy/kernel/sql/sqlite/cleandata.sql';
        if (!\is_readable($cleanDataFile)) {
            return;
        }

        $this->output->writeln('<info>Importing legacy kernel seed data...</info>');
        $sql = $this->readSqlFile($cleanDataFile);
        // The legacy cleandata uses MySQL backslash-escape conventions inside single-quoted
        // string literals: \" means literal double-quote, \' means literal single-quote.
        // MySQL strips the backslash at import time; SQLite stores it verbatim, corrupting
        // PHP serialized values and splitting strings prematurely on \'.
        // Unescape both sequences to SQLite-compatible forms before executing.
        $sql = \str_replace('\\"', '"', $sql);    // \" → "
        $sql = \str_replace("\\'", "''", $sql);   // \' → '' (SQLite single-quote escape)
        // Skip rows that conflict with seed data already inserted by our cleandata.sql
        $sql = $this->replacePattern('/\bINSERT INTO\b/', 'INSERT OR IGNORE INTO', $sql);
        $queries = $this->splitSqlStatements($sql);

        // The legacy seed data has its own copies of the content items our cleandata.sql seeded
        // (content 1 version 6, Media's fields in eng-US, a language this installation does not
        // have). Rows of them that do not collide with a primary key are added by INSERT OR IGNORE
        // all the same, and the Platform admin cannot load them: its versions tab failed with
        // "Could not find 'Content' ... 'versionNo' => 6". Every row the legacy import adds to a
        // content item cleandata.sql seeded is removed again: versions and links that were not
        // seeded, and fields and names added after the seeded ones (rowid beyond the seeded rows).
        $this->db->exec('DROP TABLE IF EXISTS temp.exp_seeded_versions');
        $this->db->exec(
            'CREATE TEMP TABLE exp_seeded_versions AS'
            . ' SELECT contentobject_id, version FROM ezcontentobject_version'
        );
        $lastSeededRow = [];
        foreach (['ezcontentobject_attribute', 'ezcontentobject_name'] as $table) {
            $lastSeededRow[$table] = (int)$this->db->fetchOne('SELECT COALESCE(MAX(rowid), 0) FROM ' . $table);
        }

        foreach ($queries as $query) {
            $this->db->exec($query);
        }

        $seededContent = ' IN (SELECT DISTINCT contentobject_id FROM temp.exp_seeded_versions)';
        $notSeededVersion = ' AND NOT EXISTS (SELECT 1 FROM temp.exp_seeded_versions s'
            . ' WHERE s.contentobject_id = %1$s.%2$s AND s.version = %1$s.%3$s)';
        foreach ([
            ['ezcontentobject_link', 'from_contentobject_id', 'from_contentobject_version'],
            ['ezcontentobject_version', 'contentobject_id', 'version'],
        ] as [$table, $contentColumn, $versionColumn]) {
            $this->db->exec(
                'DELETE FROM ' . $table . ' WHERE ' . $contentColumn . $seededContent
                . \sprintf($notSeededVersion, $table, $contentColumn, $versionColumn)
            );
        }
        foreach ($lastSeededRow as $table => $lastRow) {
            $this->db->exec(
                'DELETE FROM ' . $table . ' WHERE contentobject_id' . $seededContent . ' AND rowid > ' . $lastRow
            );
        }
        $this->db->exec('DROP TABLE temp.exp_seeded_versions');

        $this->renameLegacySeedLanguage();
    }

    /**
     * The legacy seed data is written in eng-US, which it numbers language 2; cleandata.sql
     * seeds language 2 as eng-GB, and INSERT OR IGNORE keeps that row. The content items and
     * content types only the legacy seed has (Setup, Design, Common INI settings ...) then
     * carry language mask 2 but eng-US field, name and translation rows, and the Platform admin
     * failed on them with 'Undefined array key "eng-GB"'. Their eng-US rows are renamed to the
     * locale of language 2, the language their masks name.
     */
    private function renameLegacySeedLanguage(): void
    {
        $legacyLocale = 'eng-US';
        $locale = $this->db->fetchOne('SELECT locale FROM ezcontent_language WHERE id = 2');
        if (!\is_string($locale) || $locale === '' || $locale === $legacyLocale) {
            return;
        }
        if ($this->db->fetchOne('SELECT COUNT(*) FROM ezcontent_language WHERE locale = ?', [$legacyLocale]) > 0) {
            return;
        }

        foreach ([
            ['ezcontentobject_attribute', 'language_code'],
            ['ezcontentobject_name', 'content_translation'],
            ['ezcontentobject_name', 'real_translation'],
            ['ezcontentclass_name', 'language_locale'],
        ] as [$table, $column]) {
            $this->db->executeStatement(
                'UPDATE OR IGNORE ' . $table . ' SET ' . $column . ' = ? WHERE ' . $column . ' = ?',
                [$locale, $legacyLocale]
            );
        }

        // Serialized name and description lists are keyed by locale: s:6:"eng-US"
        $from = 's:' . \strlen($legacyLocale) . ':"' . $legacyLocale . '"';
        $to = 's:' . \strlen($locale) . ':"' . $locale . '"';
        foreach ([
            ['ezcontentclass', 'serialized_name_list'],
            ['ezcontentclass', 'serialized_description_list'],
            ['ezcontentclass_attribute', 'serialized_name_list'],
            ['ezcontentclass_attribute', 'serialized_description_list'],
        ] as [$table, $column]) {
            $this->db->executeStatement(
                'UPDATE ' . $table . ' SET ' . $column . ' = REPLACE(' . $column . ', ?, ?)'
                . ' WHERE ' . $column . ' LIKE ?',
                [$from, $to, '%' . $from . '%']
            );
        }
    }

    /**
     * Creates the tables of Exponential Platform Layouts from the file of the database.
     *
     * The package is looked up under both names it can be installed as: se7enxweb/layouts-core, which replaces
     * netgen/layouts-core, and netgen/layouts-core. When no file is found the installer says so.
     */
    private function importNetgenLayoutsSchema(): void
    {
        $platform = $this->db->getDatabasePlatform();
        $vendorDir = \dirname(__DIR__, 6);

        if ($platform instanceof SqlitePlatform) {
            $relativeSchemaFile = 'tests/_fixtures/schema/schema.sqlite.sql';
            $relativeSeedFile = '/data/sqlite/nglayouts_cleandata.sql';
        } elseif ($platform instanceof PostgreSqlPlatform) {
            $relativeSchemaFile = 'tests/_fixtures/schema/schema.pgsql.sql';
            $relativeSeedFile = '/data/postgresql/nglayouts_cleandata.sql';
        } else {
            $relativeSchemaFile = 'resources/data/schema.mysql.sql';
            $relativeSeedFile = null; // the schema file has the data
        }

        $packages = \array_filter(
            [$vendorDir . '/se7enxweb/layouts-core', $vendorDir . '/netgen/layouts-core'],
            'is_dir'
        );
        if ($packages === []) {
            return;
        }

        $schemaFile = \reset($packages) . '/' . $relativeSchemaFile;
        if (!\is_readable($schemaFile)) {
            $this->output->writeln(\sprintf(
                '<comment>The tables of Exponential Platform Layouts were not created, %s does not exist.</comment>',
                $schemaFile
            ));

            return;
        }

        $this->output->writeln(\sprintf(
            '<info>Creating the tables of Exponential Platform Layouts from <comment>%s</comment></info>',
            $schemaFile
        ));
        $this->runQueriesFromFile($schemaFile);

        if ($relativeSeedFile !== null) {
            $seedFile = \dirname(__DIR__, 4) . $relativeSeedFile;
            if (\is_readable($seedFile)) {
                $this->runQueriesFromFile(\realpath($seedFile));
            }
        }
    }

    private function readSqlFile(string $file): string
    {
        $sql = \file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException(\sprintf('Could not read %s', $file));
        }

        return $sql;
    }

    private function replacePattern(
        string $pattern,
        string $replacement,
        string $subject
    ): string {
        $result = \preg_replace($pattern, $replacement, $subject);
        if ($result === null) {
            throw new RuntimeException(\sprintf('Could not apply %s: PCRE error %d', $pattern, \preg_last_error()));
        }

        return $result;
    }

    /**
     * @return string[]
     */
    private function splitSqlStatements(string $sql): array
    {
        $queries = \preg_split('(;\s*$)m', $sql);
        if ($queries === false) {
            throw new RuntimeException(\sprintf('Could not split the SQL into statements: PCRE error %d', \preg_last_error()));
        }

        return \array_filter($queries);
    }
}

class_alias(CoreInstaller::class, 'EzSystems\PlatformInstallerBundle\Installer\CoreInstaller');
