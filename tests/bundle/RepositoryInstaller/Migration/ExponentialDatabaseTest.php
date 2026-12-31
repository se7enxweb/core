<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddContentVersionUniqueIndexMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddExtraLanguageTablesMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddUrlAliasMlLinkIndexMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\ExponentialDatabaseTrait;
use Ibexa\Bundle\RepositoryInstaller\Migration\FixLegacyIdentifiersMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\InstallSchemaMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\RegisterExtraLanguagesSupportMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\RemoveStateAssignLocationLimitationsMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\RenameSchemaTo5_0Migration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\AbstractSqlMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\MigrationRunContext;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesSchemaManagerFactory;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * No migration changes the tables of Exponential, with and without the setting of the shared database. With it, tables
 * that both have are added where they are missing.
 */
#[CoversClass(ExponentialDatabase::class)]
#[CoversTrait(ExponentialDatabaseTrait::class)]
final class ExponentialDatabaseTest extends TestCase
{
    private const string SCHEMA_FILE = __DIR__ . '/../../../../src/bundle/RepositoryInstaller/Migration/sql/install-schema-sqlite.sql';

    /**
     * @param class-string<AbstractSqlMigration> $migration
     */
    #[DataProvider('provideChangingMigrations')]
    #[DataProvider('provideAddingMigrations')]
    #[DataProvider('provideNotingMigrations')]
    public function testRefusesTheDatabaseOfExponential(string $migration): void
    {
        $connection = $this->createDatabase(['ezpublish-version', 'ezpublish-release']);

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessage('This database belongs to an Exponential installation');
        $this->getQueuedSql($connection, $migration);
    }

    /**
     * @param class-string<AbstractSqlMigration> $migration
     */
    #[DataProvider('provideChangingMigrations')]
    #[DataProvider('provideAddingMigrations')]
    #[DataProvider('provideNotingMigrations')]
    public function testRefusesItWhenTheProjectHidesTheTables(string $migration): void
    {
        $connection = $this->createDatabase(['ezpublish-version']);
        $connection->getConfiguration()->setSchemaAssetsFilter(static fn (): bool => false);

        $this->expectException(AbortMigration::class);
        $this->getQueuedSql($connection, $migration);
    }

    /**
     * @param class-string<AbstractSqlMigration> $migration
     */
    #[DataProvider('provideChangingMigrations')]
    #[DataProvider('provideConstraintMigrations')]
    public function testDoesNothingWithTheNamesOfExponential(string $migration): void
    {
        $connection = $this->createSharedDatabase();

        self::assertTrue(ExponentialDatabase::isUsedBy($connection));
        self::assertSame([], $this->getQueuedSql($connection, $migration));
    }

    /**
     * With a release entry of the platform only the settings know that a separate Exponential uses the database.
     *
     * @param class-string<AbstractSqlMigration> $migration
     */
    #[DataProvider('provideChangingMigrations')]
    public function testRefusesTheDatabaseOfTheExponentialInTheSettings(string $migration): void
    {
        $connection = $this->createDatabase(['ezpublish-version', 'ibexa-release']);
        $connection->executeStatement('CREATE TABLE ezworkflow (id INTEGER PRIMARY KEY)');

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessage('The settings say that Exponential uses this database');
        $this->getQueuedSql($connection, $migration, true);
    }

    /**
     * Exponential may be older than the platform there, and not have made these tables yet.
     *
     * @param class-string<AbstractSqlMigration> $migration
     * @param string[] $newTables
     */
    #[DataProvider('provideAddingMigrations')]
    public function testOnlyAddsTablesWithTheNamesOfExponential(
        string $migration,
        array $newTables
    ): void {
        $connection = $this->createSharedDatabase();
        $tables = $this->getTables($connection);

        foreach ($this->getQueuedSql($connection, $migration) as $statement) {
            self::assertMatchesRegularExpression('/^CREATE (TABLE|(UNIQUE )?INDEX) IF NOT EXISTS exp_/', $statement);
            $connection->executeStatement($statement);
        }

        $changed = $this->getTables($connection);
        self::assertSame($tables, array_intersect_key($changed, $tables));
        self::assertEqualsCanonicalizing($newTables, array_keys(array_diff_key($changed, $tables)));
        self::assertSame([], $this->getQueuedSql($connection, $migration));
    }

    public function testNotesTheFurtherLanguagesOnce(): void
    {
        $renamed = $this->createDatabase(['ibexa-release']);
        $renamed->executeStatement('ALTER TABLE ezsite_data RENAME TO ibexa_site_data');
        foreach ([
            'ibexa_site_data' => $renamed,
            'ezsite_data' => $this->createSharedDatabase(),
        ] as $table => $connection) {
            // The entry of another line does not count
            $connection->insert($table, ['name' => ExtraLanguagesGuard::PLATFORM_NAME, 'value' => '5.x 5.0.99.1']);
            $migration = new RegisterExtraLanguagesSupportMigration($connection, new NullLogger(), new MigrationRunContext());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement(), $query->getParameters());
            }

            self::assertSame([ExtraLanguagesSupport::getEntry()], $connection->fetchFirstColumn(
                "SELECT value FROM $table WHERE name = ?",
                [ExtraLanguagesGuard::PLATFORM_NAME]
            ));
            self::assertSame([], $this->getQueuedSql($connection, RegisterExtraLanguagesSupportMigration::class));
        }
    }

    /**
     * The installer of version 4.6 does not record the migrations.
     */
    public function testAsksForTheMigrationsOfTheVersionBefore(): void
    {
        $connection = $this->createDatabase(['ibexa-release']);

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessage('Run "ibexa:doctrine:migrations:migrate" with version 4.6 first');
        $this->getQueuedSql($connection, InstallSchemaMigration::class);
    }

    /**
     * @param string[] $siteData
     */
    #[DataProvider('provideDatabasesOfThePlatform')]
    public function testUpgradesDatabasesOfThePlatform(array $siteData): void
    {
        $connection = $this->createDatabase($siteData);

        self::assertNotSame([], $this->getQueuedSql($connection, RenameSchemaTo5_0Migration::class));
        self::assertNotSame([], $this->getQueuedSql($connection, FixLegacyIdentifiersMigration::class));
    }

    /**
     * @return iterable<string, array{class-string<AbstractSqlMigration>}>
     */
    public static function provideChangingMigrations(): iterable
    {
        yield 'install' => [InstallSchemaMigration::class];
        yield 'limitations' => [RemoveStateAssignLocationLimitationsMigration::class];
        yield 'index' => [AddUrlAliasMlLinkIndexMigration::class];
        yield 'names of tables and columns' => [RenameSchemaTo5_0Migration::class];
        yield 'names of field types and states' => [FixLegacyIdentifiersMigration::class];
    }

    /**
     * @return iterable<string, array{class-string<AbstractSqlMigration>, string[]}>
     */
    public static function provideAddingMigrations(): iterable
    {
        yield 'tables of further languages' => [AddExtraLanguageTablesMigration::class, Gateway::TABLES];
    }

    /**
     * @return iterable<string, array{class-string<AbstractSqlMigration>}>
     */
    public static function provideNotingMigrations(): iterable
    {
        yield 'support of further languages' => [RegisterExtraLanguagesSupportMigration::class];
    }

    /**
     * @return iterable<string, array{class-string<AbstractSqlMigration>}>
     */
    public static function provideConstraintMigrations(): iterable
    {
        yield 'unique versions' => [AddContentVersionUniqueIndexMigration::class];
    }

    /**
     * @return iterable<string, array{string[]}>
     */
    public static function provideDatabasesOfThePlatform(): iterable
    {
        yield 'installed' => [['ibexa-release']];
        yield 'upgraded from Exponential' => [['ezpublish-version', 'ibexa-release']];
        yield 'version 2 or 3' => [['ezpublish-version', 'ezplatform-release']];
        yield 'without a record' => [[]];
    }

    /**
     * @param string[] $siteData
     */
    private function createDatabase(
        array $siteData,
        ?Configuration $configuration = null
    ): Connection {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $statements = explode(
            AbstractSqlMigration::DEFAULT_SQL_STATEMENT_DELIMITER,
            (string)file_get_contents(self::SCHEMA_FILE)
        );
        foreach (array_filter(array_map('trim', $statements)) as $statement) {
            $connection->executeStatement($statement);
        }
        foreach ($siteData as $name) {
            $connection->insert('ezsite_data', ['name' => $name, 'value' => '6.0']);
        }

        return $connection;
    }

    private function createSharedDatabase(): Connection
    {
        $names = new ExponentialNames();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new NamesMiddleware($names)]);
        $configuration->setSchemaManagerFactory(
            new NamesSchemaManagerFactory(new DefaultSchemaManagerFactory(), $names)
        );

        return $this->createDatabase(['ezpublish-version'], $configuration);
    }

    /**
     * @return array<string, string> the statement each table was made with, by name
     */
    private function getTables(Connection $connection): array
    {
        return $connection->fetchAllKeyValue("SELECT name, sql FROM sqlite_master WHERE type = 'table' ORDER BY name");
    }

    /**
     * @param class-string<AbstractSqlMigration> $class
     *
     * @return string[]
     */
    private function getQueuedSql(
        Connection $connection,
        string $class,
        bool $isUsedByExponential = false
    ): array {
        $migration = new $class($connection, new NullLogger(), new MigrationRunContext());
        if ($isUsedByExponential) {
            self::assertTrue(method_exists($migration, 'setUsedByExponential'));
            $migration->setUsedByExponential(true);
        }
        $migration->up($connection->createSchemaManager()->introspectSchema());

        return array_map(static fn ($query): string => $query->getStatement(), $migration->getSql());
    }
}
