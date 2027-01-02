<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Ibexa\Bundle\RepositoryInstaller\Adoption\ForeignColumnTypes;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaOnlyDependencyFactory;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * The commands of Doctrine that remove the tables they do not know, on a database Exponential uses too.
 */
final class SharedDatabaseCommandsTest extends KernelTestCase
{
    /** A table the platform does not have */
    private const EXPONENTIAL_TABLE = 'ezworkflow';

    private Connection $connection;

    public static function setUpBeforeClass(): void
    {
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory === '') {
            self::markTestSkipped('Set EXPONENTIAL_DIR to a checkout of se7enxweb/exponential.');
        }

        self::bootKernel();
        (new ExponentialDatabase(self::getConnection(), $directory))->create();
        self::ensureKernelShutdown();
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getConnection();
        ForeignColumnTypes::register($this->connection);
    }

    /**
     * What the stopped commands would do.
     */
    public function testComparingTheWholeDatabaseRemovesTablesOfExponential(): void
    {
        $factory = self::getContainer()->get(IbexaOnlyDependencyFactory::SERVICE_ID);
        self::assertInstanceOf(DependencyFactory::class, $factory);
        $sql = $this->connection->getSchemaManager()->createSchema()->getMigrateToSql(
            $factory->getSchemaProvider()->createSchema(),
            $this->connection->getDatabasePlatform()
        );
        self::assertRemovesTableOfExponential($sql);

        self::assertRemovesTableOfExponential($this->getUpdateSql(null, false));
    }

    /**
     * Without --complete Doctrine changes only what the entities describe. The platform has no entity for a table it
     * shares with Exponential, and must not add one through an event of Doctrine either.
     */
    public function testEntitiesOfThePlatformLeaveTablesOfExponentialAlone(): void
    {
        $sql = implode("\n", array_merge($this->getUpdateSql(null, true), $this->getDropSql(null)));

        self::assertDoesNotMatchRegularExpression('/\b(DROP|ALTER)\b/i', $sql);
    }

    /**
     * Why "doctrine:schema:drop", and "doctrine:schema:update" without --complete, stop when a project has such an entity.
     */
    public function testEntityOfAProjectChangesATableOfExponential(): void
    {
        self::assertRemovesTableOfExponential($this->getDropSql('site'));
        // SQLite creates the table anew without the columns
        self::assertMatchesRegularExpression('/\bDROP\b/', implode("\n", $this->getUpdateSql('site', true)));
    }

    /**
     * @dataProvider providerForStoppedCommands
     *
     * @param array<string, mixed> $input
     */
    public function testCommandIsStopped(array $input): void
    {
        $tables = $this->connection->getSchemaManager()->listTableNames();
        self::assertContains(self::EXPONENTIAL_TABLE, $tables);

        $tester = $this->runInApplication($input);

        self::assertSame(ConsoleCommandEvent::RETURN_CODE_DISABLED, $tester->getStatusCode(), $tester->getDisplay());
        $display = (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Exponential uses this database too', $display);
        self::assertStringContainsString(
            $input['command'] === 'doctrine:database:drop' ? 'removes the whole database' : 'doctrine:migrations:generate',
            $display
        );
        self::assertSame($tables, $this->connection->getSchemaManager()->listTableNames());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public function providerForStoppedCommands(): iterable
    {
        yield 'migrations of the project' => [['command' => 'doctrine:migrations:diff']];
        yield 'migrations of the project, entity manager of the platform' => [
            ['command' => 'doctrine:migrations:diff', '--em' => 'ibexa_default'],
        ];
        yield 'migrations of the project, ignored connection' => [
            ['command' => 'doctrine:migrations:diff', '--conn' => 'project'],
        ];
        yield 'migrations of the platform' => [['command' => 'ibexa:doctrine:migrations:diff']];
        yield 'migrations of the platform, ignored entity manager' => [
            ['command' => 'ibexa:doctrine:migrations:diff', '--em' => 'project'],
        ];
        yield 'complete update' => [['command' => 'doctrine:schema:update', '--complete' => true, '--force' => true]];
        yield 'update with an entity for a table of Exponential' => [
            ['command' => 'doctrine:schema:update', '--force' => true, '--em' => 'site'],
        ];
        yield 'drop' => [['command' => 'doctrine:schema:drop', '--force' => true]];
        // Without --force the command would only say what it is going to do
        yield 'drop of the database' => [['command' => 'doctrine:database:drop']];
        yield 'full drop' => [['command' => 'doctrine:schema:drop', '--full-database' => true, '--force' => true]];
    }

    /**
     * @dataProvider providerForOtherCommands
     *
     * @param array<string, mixed> $input
     */
    public function testOtherCommandsRun(array $input): void
    {
        $tables = $this->connection->getSchemaManager()->listTableNames();

        $tester = $this->runInApplication($input);

        self::assertNotSame(ConsoleCommandEvent::RETURN_CODE_DISABLED, $tester->getStatusCode());
        self::assertStringNotContainsString(
            'was not run',
            (string)preg_replace('/\s+/', ' ', $tester->getDisplay())
        );
        self::assertSame([], array_diff($tables, $this->connection->getSchemaManager()->listTableNames()));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public function providerForOtherCommands(): iterable
    {
        yield 'update without removing tables' => [['command' => 'doctrine:schema:update', '--force' => true]];
        yield 'complete update of a database of the project' => [
            ['command' => 'doctrine:schema:update', '--complete' => true, '--force' => true, '--em' => 'project'],
        ];
        yield 'migrations for a database of the project' => [
            ['command' => 'doctrine:migrations:diff', '--em' => 'project'],
        ];
    }

    /**
     * @param string[] $sql
     */
    private static function assertRemovesTableOfExponential(array $sql): void
    {
        self::assertMatchesRegularExpression(
            '/DROP TABLE (IF EXISTS )?["`]?' . self::EXPONENTIAL_TABLE . '\b/',
            implode("\n", $sql)
        );
    }

    /**
     * @return string[]
     */
    private function getUpdateSql(
        ?string $entityManagerName,
        bool $keepsUnknownTables
    ): array {
        $entityManager = $this->getEntityManager($entityManagerName);

        return (new SchemaTool($entityManager))->getUpdateSchemaSql(
            $entityManager->getMetadataFactory()->getAllMetadata(),
            $keepsUnknownTables
        );
    }

    /**
     * @return string[]
     */
    private function getDropSql(?string $entityManagerName): array
    {
        $entityManager = $this->getEntityManager($entityManagerName);

        return (new SchemaTool($entityManager))->getDropSchemaSQL($entityManager->getMetadataFactory()->getAllMetadata());
    }

    private function getEntityManager(?string $name): EntityManagerInterface
    {
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $entityManager = $doctrine->getManager($name);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    /**
     * Unlike CommandTester, this sends the events of the console.
     *
     * @param array<string, mixed> $input
     */
    private function runInApplication(array $input): ApplicationTester
    {
        self::assertNotNull(self::$kernel);
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run($input, ['interactive' => false]);

        return $tester;
    }

    private static function getConnection(): Connection
    {
        $connection = self::getContainer()->get('ibexa.persistence.connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
