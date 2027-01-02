<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Database;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Adoption\DatabaseContentInspector;
use Ibexa\Bundle\RepositoryInstaller\Adoption\SchemaAdopter;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckPurpose;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckResult;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckStatus;
use Ibexa\Bundle\RepositoryInstaller\Database\DatabaseReadiness;
use Ibexa\Bundle\RepositoryInstaller\Database\ReadinessReport;
use Ibexa\Bundle\RepositoryInstaller\Database\SqlDatabaseCheck;
use Ibexa\Bundle\RepositoryInstaller\Database\SqliteCheck;
use Ibexa\Bundle\RepositoryInstaller\Database\SupportLevel;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Contracts\DoctrineSchema\Database\Collation\CollationCheckInterface;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesSchemaManagerFactory;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(SqlDatabaseCheck::class)]
#[CoversClass(SqliteCheck::class)]
#[CoversClass(DatabaseReadiness::class)]
#[CoversClass(ReadinessReport::class)]
#[CoversClass(CheckResult::class)]
final class SqlDatabaseCheckTest extends TestCase
{
    private string $directory;

    private string $file;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/' . uniqid('check', true);
        (new Filesystem())->mkdir($this->directory);
        $this->file = $this->directory . '/site.db';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file]);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        (new Filesystem())->remove($this->directory);
    }

    public function testMissingFileIsNotCreated(): void
    {
        $report = $this->check(CheckPurpose::Installation);
        self::assertTrue($report->isReady());
        self::assertTrue($report->isDatabaseMissing());

        self::assertFalse($this->check(CheckPurpose::Use)->isReady());
        self::assertFileDoesNotExist($this->file);
    }

    public function testEmptyDatabase(): void
    {
        $this->connection->executeStatement('CREATE TABLE t (id INTEGER)');
        $this->connection->executeStatement('DROP TABLE t');

        $report = $this->check(CheckPurpose::Installation);
        self::assertTrue($report->isReady());
        self::assertFalse($report->isDatabaseMissing());
        self::assertSame(['The database is empty.'], $this->getErrors($this->check(CheckPurpose::Use)));
    }

    public function testCompleteDatabase(): void
    {
        $this->connection->executeStatement('CREATE TABLE ibexa_content (id INTEGER PRIMARY KEY, name VARCHAR(10))');

        $report = $this->check(CheckPurpose::Use);

        self::assertSame([], $this->getErrors($report));
        self::assertSame([], $report->getWarnings());
        self::assertSame('SQLite', $report->database?->product);
        self::assertSame(SupportLevel::Supported, $report->database->level);
        self::assertTrue($report->toArray()['ready']);
    }

    public function testMissingColumn(): void
    {
        $this->connection->executeStatement('CREATE TABLE ibexa_content (id INTEGER PRIMARY KEY)');

        $errors = $this->check(CheckPurpose::Use)->getErrors();

        self::assertCount(1, $errors);
        self::assertSame(['ibexa_content.name'], $errors[0]->details);
        self::assertStringContainsString('ibexa:doctrine:migrations:migrate', (string)$errors[0]->remedy);
    }

    public function testDatabaseOfExponentialWithoutTheSetting(): void
    {
        $this->connection->executeStatement('CREATE TABLE ezcontentobject (id INTEGER PRIMARY KEY)');

        $errors = $this->check(CheckPurpose::Use)->getErrors();

        self::assertSame(['shared'], array_column($errors, 'name'));
        self::assertStringContainsString('ibexa.shared_database.names', (string)$errors[0]->remedy);
    }

    public function testDatabaseOfThePlatformWithTheSetting(): void
    {
        $this->connection->executeStatement('CREATE TABLE ibexa_content (id INTEGER PRIMARY KEY, name VARCHAR(10))');
        $this->useNamesOfExponential();

        $errors = $this->check(CheckPurpose::Use)->getErrors();

        self::assertSame(['shared'], array_column($errors, 'name'));
        self::assertStringContainsString('Set "ibexa.shared_database.names: platform"', (string)$errors[0]->remedy);
    }

    public function testProjectWithTheKernelOfExponential(): void
    {
        $this->createBothContentTables('ibexa_content');

        $report = $this->check(CheckPurpose::Use);

        self::assertSame([], $this->getErrors($report));
        self::assertSame([], $report->getWarnings());
    }

    public function testProjectWithTheKernelOfExponentialAndTheSetting(): void
    {
        $this->createBothContentTables('ibexa_content');
        $this->useNamesOfExponential();

        $errors = $this->check(CheckPurpose::Use)->getErrors();

        self::assertSame(['shared'], array_column($errors, 'name'));
        self::assertStringContainsString('set "ibexa.shared_database.names: platform"', (string)$errors[0]->remedy);
    }

    public function testContentOfExponentialBesideEmptyTablesOfThePlatform(): void
    {
        $this->createBothContentTables('ezcontentobject');

        $errors = $this->check(CheckPurpose::Use)->getErrors();
        self::assertSame(['shared'], array_column($errors, 'name'));
        self::assertStringContainsString('names: exponential', (string)$errors[0]->remedy);

        $this->useNamesOfExponential();
        self::assertSame([], $this->getErrors($this->check(CheckPurpose::Use)));
    }

    public function testDatabaseOfOtherSoftware(): void
    {
        $this->connection->executeStatement('CREATE TABLE customer (id INTEGER PRIMARY KEY)');

        self::assertSame(['schema'], array_column($this->check(CheckPurpose::Use)->getErrors(), 'name'));
    }

    public function testFileThatIsNoDatabase(): void
    {
        $check = $this->createCheck(DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'path' => $this->directory,
        ]));

        $results = [];
        foreach ($check->check(CheckPurpose::Use) as $result) {
            $results[$result->name] = $result;
        }

        self::assertSame(CheckStatus::Error, $results['connection']->status);
    }

    public function testMissingExtension(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getParams')->willReturn(['driver' => 'not_there']);
        $connection->expects($this->never())->method('getServerVersion');

        $results = iterator_to_array($this->createCheck($connection)->check(CheckPurpose::Installation), false);

        self::assertSame(['php extension'], array_column($results, 'name'));
        self::assertSame(CheckStatus::Error, $results[0]->status);
    }

    public function testMongoDbHasACheckOfItsOwn(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getParams')->willReturn(['driverClass' => MongoDbDriver::class]);

        self::assertFalse($this->createCheck($connection)->supports());

        $report = (new DatabaseReadiness([$this->createCheck($connection)]))->check(CheckPurpose::Use);
        self::assertFalse($report->isReady());
        self::assertNull($report->database);
    }

    public function testTablesWithAnotherCollationAreNamed(): void
    {
        $this->connection->executeStatement('CREATE TABLE ibexa_content (id INTEGER PRIMARY KEY, name VARCHAR(10))');
        $collationCheck = $this->createMock(CollationCheckInterface::class);
        $collationCheck->expects($this->once())
            ->method('findDifferences')
            ->with($this->connection, ['ibexa_content'])
            ->willReturn([
                'ibexa_content' => ['utf8mb3_general_ci', 'utf8mb4_general_ci', 'utf8mb4_unicode_ci'],
                // The database can compare these texts
                'ibexa_section' => ['utf8mb3_general_ci'],
            ]);

        $report = (new DatabaseReadiness([$this->createCheck($this->connection, $collationCheck)]))
            ->check(CheckPurpose::Use);

        $warnings = array_values(array_filter(
            $report->results,
            static fn (CheckResult $result): bool => $result->name === 'collation'
        ));
        self::assertCount(1, $warnings);
        self::assertSame(CheckStatus::Warning, $warnings[0]->status);
        self::assertSame(['ibexa_content: utf8mb4_general_ci, utf8mb4_unicode_ci'], $warnings[0]->details);
        self::assertTrue($report->isReady());
    }

    private function createBothContentTables(string $tableWithContent): void
    {
        foreach (['ibexa_content', 'ezcontentobject'] as $table) {
            $this->connection->executeStatement("CREATE TABLE $table (id INTEGER PRIMARY KEY, name VARCHAR(10))");
        }
        $this->connection->executeStatement("INSERT INTO $tableWithContent (id) VALUES (1)");
    }

    private function useNamesOfExponential(): void
    {
        $this->connection->close();
        $names = new ExponentialNames();
        $configuration = (new Configuration())->setMiddlewares([new NamesMiddleware($names)]);
        $configuration->setSchemaManagerFactory(new NamesSchemaManagerFactory(new DefaultSchemaManagerFactory(), $names));
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file], $configuration);
    }

    private function check(CheckPurpose $purpose): ReadinessReport
    {
        return (new DatabaseReadiness([$this->createCheck($this->connection)]))->check($purpose);
    }

    private function createCheck(
        Connection $connection,
        ?CollationCheckInterface $collationCheck = null
    ): SqlDatabaseCheck {
        $schema = new Schema();
        $content = $schema->createTable('ibexa_content');
        $content->addColumn('id', 'integer');
        $content->addColumn('name', 'string', ['length' => 10, 'notnull' => false]);
        $content->setPrimaryKey(['id']);
        $builder = $this->createMock(SchemaBuilderInterface::class);
        $builder->method('buildSchema')->willReturn($schema);

        return new SqlDatabaseCheck(
            $connection,
            new DatabaseContentInspector($connection),
            new SchemaAdopter($connection, $builder),
            $collationCheck
        );
    }

    /**
     * @return list<string>
     */
    private function getErrors(ReadinessReport $report): array
    {
        return array_column($report->getErrors(), 'message');
    }
}
