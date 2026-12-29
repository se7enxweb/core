<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\RepositoryInstaller\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddUrlAliasMlLinkIndexMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\ImportDataMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\InstallSchemaMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\RemoveStateAssignLocationLimitationsMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\RenameSchemaTo5_0Migration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\AbstractSqlMigration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Runs the migrations of a project on the database of an Exponential installation, as a deployment does. Nobody ran a
 * command that prepares the database before.
 */
final class MigrateExponentialDatabaseTest extends TestCase
{
    private const string SQL_DIR = __DIR__ . '/../../../../src/bundle/RepositoryInstaller/Migration/sql/';

    private string $file;

    private Connection $connection;

    protected function setUp(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'exponential');
        self::assertIsString($file);
        $this->file = $file;
        $_ENV[SharedDatabaseKernel::DATABASE] = $file;
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        foreach (['install-schema-sqlite.sql', 'import-data-sqlite.sql'] as $sqlFile) {
            $this->executeFile($sqlFile);
        }
        $this->connection->executeStatement("UPDATE ezsite_data SET name = 'ezpublish-version', value = '6.0.14'");
        $this->connection->executeStatement(
            "UPDATE ezcobj_state_group SET identifier = 'ez_lock' WHERE identifier = 'ibexa_lock'"
        );
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        unset($_ENV[SharedDatabaseKernel::DATABASE]);
        unlink($this->file);
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('provideCommands')]
    public function testRefusesWithoutTheSetting(
        string $command,
        array $input
    ): void {
        $before = $this->getContents();

        $tester = $this->runCommand('platform', $command, $input);

        $this->assertRefused($tester);
        self::assertSame($before, $this->getContents());
    }

    /**
     * A project of version 4.6 that shared the database has the first migrations on record, so the upgrade to this
     * version starts with the one that renames.
     *
     * @param array<string, mixed> $input
     */
    #[DataProvider('provideCommands')]
    public function testRefusesWhenTheFirstMigrationsAreOnRecord(
        string $command,
        array $input
    ): void {
        foreach (
            [
                InstallSchemaMigration::class,
                ImportDataMigration::class,
                RemoveStateAssignLocationLimitationsMigration::class,
                AddUrlAliasMlLinkIndexMigration::class,
            ] as $migration
        ) {
            $this->record($migration);
        }
        $before = $this->getContents();

        $tester = $this->runCommand('platform', $command, $input);

        $this->assertRefused($tester);
        self::assertSame($before, $this->getContents());
    }

    /**
     * The command of Doctrine is for the migrations of the project. It does not know the ones of the platform, and
     * cannot create them when the project gives it their directory.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testCommandOfDoctrineChangesNothing(bool $isDirectoryConfigured): void
    {
        $before = $this->getContents();

        $tester = $this->runCommand('platform', 'doctrine:migrations:migrate', [], $isDirectoryConfigured);

        self::assertNotSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame($before, $this->getContents());
    }

    public function testChangesNothingWithTheNamesOfExponential(): void
    {
        $before = $this->getContents();

        $tester = $this->runCommand('exponential', 'ibexa:doctrine:migrations:migrate');

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $after = $this->getContents();
        self::assertSame($before, array_intersect_key($after, $before));
        self::assertSame([], preg_grep('/^(ez|ibexa_(content|user|url|object))/', array_keys(array_diff_key($after, $before))));
    }

    public function testUpgradesTheDatabaseOfThePlatform(): void
    {
        $this->connection->executeStatement("UPDATE ezsite_data SET name = 'ibexa-release', value = '4.6'");
        $this->record(InstallSchemaMigration::class);
        $this->record(ImportDataMigration::class);

        $tester = $this->runCommand('platform', 'ibexa:doctrine:migrations:migrate');

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $tables = array_keys($this->getContents());
        self::assertContains('ibexa_content', $tables);
        self::assertNotContains('ezcontentobject', $tables);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function provideCommands(): iterable
    {
        yield 'all migrations' => ['ibexa:doctrine:migrations:migrate', []];
        yield 'only the one that renames' => [
            'ibexa:doctrine:migrations:execute',
            ['versions' => [RenameSchemaTo5_0Migration::class], '--up' => true],
        ];
    }

    private function assertRefused(ApplicationTester $tester): void
    {
        self::assertNotSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString(
            'This database belongs to an Exponential installation',
            (string)preg_replace('/\s+/', ' ', $tester->getDisplay())
        );
    }

    /**
     * @param class-string<AbstractSqlMigration> $migration
     */
    private function record(string $migration): void
    {
        $tester = $this->runCommand('platform', 'ibexa:doctrine:migrations:sync-metadata-storage');
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $tester = $this->runCommand(
            'platform',
            'ibexa:doctrine:migrations:version',
            ['version' => $migration, '--add' => true]
        );
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runCommand(
        string $names,
        string $command,
        array $input = [],
        bool $isDirectoryConfigured = false
    ): ApplicationTester {
        $kernel = new SharedDatabaseKernel($names, $isDirectoryConfigured);
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $application->setCatchErrors(true);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => $command, '--no-interaction' => true] + $input, ['interactive' => false]);
        $kernel->shutdown();
        restore_exception_handler();

        return $tester;
    }

    private function executeFile(string $file): void
    {
        $statements = explode(
            AbstractSqlMigration::DEFAULT_SQL_STATEMENT_DELIMITER,
            (string)file_get_contents(self::SQL_DIR . $file)
        );
        foreach (array_filter(array_map('trim', $statements)) as $statement) {
            $this->connection->executeStatement($statement);
        }
    }

    /**
     * @return array<string, array{string, int, string}> definition, number of rows and sum of the rows of every table
     */
    private function getContents(): array
    {
        $contents = [];
        // The records of the migrations are tables of their own, which Exponential does not have
        /** @var array<string, string> $tables */
        $tables = $this->connection->fetchAllKeyValue(
            "SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite%'"
            . " AND name NOT LIKE '%doctrine_migration_versions' ORDER BY name"
        );
        foreach ($tables as $name => $definition) {
            $rows = $this->connection->fetchAllNumeric(sprintf('SELECT * FROM "%s"', $name));
            $contents[$name] = [$definition, count($rows), md5(serialize($rows))];
        }

        return $contents;
    }
}
