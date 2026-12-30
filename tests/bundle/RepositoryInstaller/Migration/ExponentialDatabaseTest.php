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
use Doctrine\Migrations\Exception\AbortMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddContentVersionUniqueIndexMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddExtraLanguageTablesMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddUrlAliasMlLinkIndexMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\ExponentialDatabaseTrait;
use Ibexa\Bundle\RepositoryInstaller\Migration\FixLegacyIdentifiersMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\InstallSchemaMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\RemoveStateAssignLocationLimitationsMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\RenameSchemaTo5_0Migration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\AbstractSqlMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\MigrationRunContext;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesSchemaManagerFactory;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * No migration changes the tables of Exponential, with and without the setting of the shared database.
 */
#[CoversClass(ExponentialDatabase::class)]
#[CoversTrait(ExponentialDatabaseTrait::class)]
final class ExponentialDatabaseTest extends TestCase
{
    /**
     * @param class-string<AbstractSqlMigration> $migration
     */
    #[DataProvider('provideChangingMigrations')]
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
        $names = new ExponentialNames();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new NamesMiddleware($names)]);
        $configuration->setSchemaManagerFactory(
            new NamesSchemaManagerFactory(new DefaultSchemaManagerFactory(), $names)
        );
        $connection = $this->createDatabase(['ezpublish-version'], $configuration);

        self::assertTrue(ExponentialDatabase::isUsedBy($connection));
        self::assertSame([], $this->getQueuedSql($connection, $migration));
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
        yield 'tables of further languages' => [AddExtraLanguageTablesMigration::class];
        yield 'names of tables and columns' => [RenameSchemaTo5_0Migration::class];
        yield 'names of field types and states' => [FixLegacyIdentifiersMigration::class];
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
        $connection->executeStatement('CREATE TABLE ezsite_data (name VARCHAR(60) NOT NULL PRIMARY KEY, value CLOB)');
        $connection->executeStatement('CREATE TABLE ezcontentobject (id INTEGER PRIMARY KEY)');
        $connection->executeStatement('CREATE TABLE ezcontentobject_version (id INTEGER PRIMARY KEY)');
        $connection->executeStatement('CREATE TABLE ezpolicy_limitation (id INTEGER PRIMARY KEY)');
        $connection->executeStatement('CREATE TABLE ezurlalias_ml (link INTEGER)');
        foreach ($siteData as $name) {
            $connection->insert('ezsite_data', ['name' => $name, 'value' => '6.0']);
        }

        return $connection;
    }

    /**
     * @param class-string<AbstractSqlMigration> $class
     *
     * @return string[]
     */
    private function getQueuedSql(
        Connection $connection,
        string $class
    ): array {
        $migration = new $class($connection, new NullLogger(), new MigrationRunContext());
        $migration->up($connection->createSchemaManager()->introspectSchema());

        return array_map(static fn ($query): string => $query->getStatement(), $migration->getSql());
    }
}
