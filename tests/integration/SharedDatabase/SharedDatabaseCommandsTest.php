<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Ibexa\Bundle\RepositoryInstaller\Adoption\UntypedTables;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaOnlyDependencyFactory;
use PHPUnit\Framework\Attributes\DataProvider;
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
    private const string EXPONENTIAL_TABLE = 'ezworkflow';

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

    public static function tearDownAfterClass(): void
    {
        self::bootKernel();
        (new ExponentialDatabase(self::getConnection(), (string)getenv('EXPONENTIAL_DIR')))->drop();
        self::ensureKernelShutdown();

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getConnection();
    }

    /**
     * What the stopped commands would do.
     */
    public function testComparingTheWholeDatabaseRemovesTablesOfExponential(): void
    {
        $factory = self::getContainer()->get(IbexaOnlyDependencyFactory::SERVICE_ID);
        self::assertInstanceOf(DependencyFactory::class, $factory);
        $diffProvider = $factory->getSchemaDiffProvider();
        self::assertRemovesTable(self::EXPONENTIAL_TABLE, $diffProvider->getSqlDiffToMigrate(
            $diffProvider->createFromSchema(),
            $factory->getSchemaProvider()->createSchema()
        ));

        // On SQLite Doctrine cannot read the tables that have columns without a type
        $untypedTables = UntypedTables::find($this->connection);
        $this->connection->getConfiguration()->setSchemaAssetsFilter(
            static fn (string | AbstractAsset $asset): bool => !isset(
                $untypedTables[$asset instanceof AbstractAsset ? $asset->getName() : $asset]
            )
        );
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $entityManager = $doctrine->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $schemaTool = new SchemaTool($entityManager);
        $classes = array_values($entityManager->getMetadataFactory()->getAllMetadata());
        self::assertRemovesTable(self::EXPONENTIAL_TABLE, $schemaTool->getUpdateSchemaSql($classes));
        // The connection translates the name to "ezcontentobject"
        self::assertRemovesTable('ibexa_content', $schemaTool->getDropSchemaSQL($classes));
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('provideStoppedCommands')]
    public function testCommandIsStopped(array $input): void
    {
        $tables = $this->getTableNames();
        self::assertContains(self::EXPONENTIAL_TABLE, $tables);

        $tester = $this->runInApplication($input);

        self::assertSame(ConsoleCommandEvent::RETURN_CODE_DISABLED, $tester->getStatusCode(), $tester->getDisplay());
        $display = (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Exponential uses this database too', $display);
        self::assertStringContainsString('doctrine:migrations:generate', $display);
        self::assertSame($tables, $this->getTableNames());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideStoppedCommands(): iterable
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
        yield 'update' => [['command' => 'doctrine:schema:update', '--force' => true]];
        yield 'drop' => [['command' => 'doctrine:schema:drop', '--force' => true]];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('provideOtherCommands')]
    public function testOtherCommandsRun(array $input): void
    {
        $tables = $this->getTableNames();

        $tester = $this->runInApplication($input);

        self::assertNotSame(ConsoleCommandEvent::RETURN_CODE_DISABLED, $tester->getStatusCode());
        self::assertStringNotContainsString(
            'was not run',
            (string)preg_replace('/\s+/', ' ', $tester->getDisplay())
        );
        self::assertSame([], array_diff($tables, $this->getTableNames()));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideOtherCommands(): iterable
    {
        yield 'update of a database of the project' => [
            ['command' => 'doctrine:schema:update', '--force' => true, '--em' => 'project'],
        ];
        yield 'migrations for a database of the project' => [
            ['command' => 'doctrine:migrations:diff', '--em' => 'project'],
        ];
    }

    /**
     * @param string[] $sql
     */
    private static function assertRemovesTable(
        string $table,
        array $sql
    ): void {
        self::assertMatchesRegularExpression('/DROP TABLE (IF EXISTS )?["`]?' . $table . '\b/', implode("\n", $sql));
    }

    /**
     * @return string[]
     */
    private function getTableNames(): array
    {
        return array_map(
            static fn (OptionallyQualifiedName $name): string => $name->getUnqualifiedName()->getValue(),
            array_values($this->connection->createSchemaManager()->introspectTableNames())
        );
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
