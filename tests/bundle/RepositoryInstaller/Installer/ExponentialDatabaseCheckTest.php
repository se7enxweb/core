<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\RepositoryInstaller\Installer\CoreInstaller;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialDatabaseCheck;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialOssInstaller;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Code that calls an installer without the command must not change the database of Exponential either.
 *
 * @requires extension pdo_sqlite
 *
 * @covers \Ibexa\Bundle\RepositoryInstaller\Installer\CoreInstaller
 * @covers \Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialDatabaseCheck
 * @covers \Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller
 */
final class ExponentialDatabaseCheckTest extends TestCase
{
    /**
     * @param class-string<CoreInstaller> $class
     * @param list<string> $versionEntries
     *
     * @dataProvider provideSteps
     */
    public function testStopsBeforeTheFirstChange(
        string $class,
        bool $isData,
        array $versionEntries,
        bool $isUsedByExponential
    ): void {
        $connection = $this->createDatabase($versionEntries, ['ezcontentobject', 'ezworkflow', 'eztags', 'nglayouts_layout']);
        // The project may hide the tables of Exponential from Doctrine
        $connection->getConfiguration()->setSchemaAssetsFilter(static fn (): bool => false);
        $installer = $this->createInstaller($class, $connection);
        $installer->setUsedByExponential($isUsedByExponential);
        $before = $this->getContents($connection);

        try {
            $isData ? $installer->importData() : $installer->importSchema();
            self::fail('The installer did not stop.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Exponential', $e->getMessage());
            self::assertStringEndsWith('Nothing was changed.', $e->getMessage());
        }

        self::assertSame($before, $this->getContents($connection));
    }

    /**
     * @return iterable<string, array{class-string<CoreInstaller>, bool, list<string>, bool}>
     */
    public static function provideSteps(): iterable
    {
        $steps = [
            'ibexa-oss, schema' => [CoreInstaller::class, false],
            'exponential-oss, schema' => [ExponentialOssInstaller::class, false],
            'ibexa-oss, data' => [CoreInstaller::class, true],
            'exponential-oss, data' => [ExponentialOssInstaller::class, true],
            'exponential-media, schema' => [ExponentialMediaInstaller::class, false],
            'exponential-media, data' => [ExponentialMediaInstaller::class, true],
        ];
        foreach ($steps as $name => [$class, $isData]) {
            yield $name . ', recognized' => [$class, $isData, ['ezpublish-version'], false];
            yield $name . ', in the settings' => [$class, $isData, ['ezpublish-version', 'ibexa-release'], true];
        }
    }

    /**
     * @param list<string> $versionEntries
     * @param list<string> $tables
     *
     * @dataProvider provideDatabasesOfThePlatform
     */
    public function testAllowsTheDatabasesOfThePlatform(
        array $versionEntries,
        array $tables,
        bool $isUsedByExponential
    ): void {
        $connection = $this->createDatabase($versionEntries, $tables);

        self::assertNull(ExponentialDatabaseCheck::getReasonToStop($connection, $isUsedByExponential));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, bool}>
     */
    public static function provideDatabasesOfThePlatform(): iterable
    {
        yield 'empty' => [[], [], false];
        yield 'empty, with the setting' => [[], [], true];
        yield 'installed before' => [['ibexa-release'], ['ibexa_content'], false];
        yield 'with an own Exponential' => [[], ['ibexa_content', 'ezcontentobject', 'ezworkflow'], false];
        yield 'upgraded from Exponential' => [['ezpublish-version', 'ibexa-release'], ['ezworkflow'], false];
    }

    /**
     * @param list<string> $versionEntries
     *
     * @dataProvider provideDatabasesWithContent
     */
    public function testCountsTheContentItemsOfAWebsiteExponentialRecordedItsVersionIn(
        array $versionEntries,
        string $siteDataTable,
        string $contentTable,
        int $expected
    ): void {
        $connection = $this->createDatabase($versionEntries, [$contentTable]);
        if ($versionEntries !== [] && $siteDataTable !== 'ezsite_data') {
            $connection->executeStatement("ALTER TABLE ezsite_data RENAME TO $siteDataTable");
        }
        $connection->getConfiguration()->setSchemaAssetsFilter(static fn (): bool => false);

        self::assertSame($expected, ExponentialDatabaseCheck::countContentItemsOfExponential($connection));
    }

    /**
     * @return iterable<string, array{list<string>, string, string, int}>
     */
    public static function provideDatabasesWithContent(): iterable
    {
        $both = ['ezpublish-version', 'ibexa-release'];
        yield 'both entries, names of Exponential' => [$both, 'ezsite_data', 'ezcontentobject', 1];
        yield 'both entries, names of the platform' => [$both, 'ibexa_site_data', 'ibexa_content', 1];
        yield 'both entries, no content' => [$both, 'ibexa_site_data', 'ibexa_url', 0];
        yield 'installed by the platform' => [['ibexa-release'], 'ibexa_site_data', 'ibexa_content', 0];
        yield 'installed by the platform 4.6' => [['ibexa-release'], 'ezsite_data', 'ezcontentobject', 0];
        yield 'no version entries' => [[], 'ibexa_site_data', 'ibexa_content', 0];
    }

    /**
     * The migrations can refuse a database of version 4.6. The tables of the demo have to be there then.
     */
    public function testMediaInstallerDropsNothingBeforeTheMigrationsOfAnOldDatabase(): void
    {
        $connection = $this->createDatabase(['ibexa-release'], ['ezcontentobject', 'eztags']);
        $before = $this->getContents($connection);

        // Without a runner the step with the migrations fails
        $this->importSchemaWithoutMigrations($connection);

        self::assertSame($before, $this->getContents($connection));
    }

    public function testMediaInstallerReplacesItsTablesInADatabaseOfThisVersion(): void
    {
        $connection = $this->createDatabase([], ['ibexa_content', 'ezcontentobject', 'eztags']);

        $this->importSchemaWithoutMigrations($connection);

        self::assertSame(['ezcontentobject', 'ibexa_content'], array_keys($this->getContents($connection)));
    }

    private function importSchemaWithoutMigrations(Connection $connection): void
    {
        $schemaBuilder = $this->createMock(SchemaBuilderInterface::class);
        // The installer asks for a file of Exponential Platform Layouts first, which this package does not have
        $installer = new class($connection, $schemaBuilder, true) extends ExponentialMediaInstaller {
            protected function findLayoutsSchemaFile(): string
            {
                return __FILE__;
            }
        };
        $installer->setOutput(new BufferedOutput());
        try {
            $installer->importSchema();
            self::fail('The migrations cannot run in this test.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('ibexa/doctrine-migrations', $e->getMessage());
        }
    }

    /**
     * @param class-string<CoreInstaller> $class
     */
    private function createInstaller(
        string $class,
        Connection $connection
    ): CoreInstaller {
        // The schema comes from an event by default, without the migrations and their check
        $schemaBuilder = $this->createMock(SchemaBuilderInterface::class);
        $schemaBuilder->expects(self::never())->method('buildSchema');
        $installer = new $class($connection, $schemaBuilder, false);
        $installer->setOutput(new BufferedOutput());

        return $installer;
    }

    /**
     * @param list<string> $versionEntries
     * @param list<string> $tables
     */
    private function createDatabase(
        array $versionEntries,
        array $tables
    ): Connection {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ($tables as $table) {
            $connection->executeStatement(sprintf('CREATE TABLE %s (id INTEGER PRIMARY KEY)', $table));
            $connection->insert($table, ['id' => 1]);
        }
        if ($versionEntries !== []) {
            $connection->executeStatement('CREATE TABLE ezsite_data (name TEXT PRIMARY KEY, value TEXT)');
            foreach ($versionEntries as $name) {
                $connection->insert('ezsite_data', ['name' => $name, 'value' => '6']);
            }
        }

        return $connection;
    }

    /**
     * @return array<string, int> number of rows of every table
     */
    private function getContents(Connection $connection): array
    {
        $contents = [];
        /** @var list<string> $tables */
        $tables = $connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name");
        foreach ($tables as $table) {
            $contents[$table] = (int)$connection->fetchOne(sprintf('SELECT COUNT(*) FROM "%s"', $table));
        }

        return $contents;
    }
}
