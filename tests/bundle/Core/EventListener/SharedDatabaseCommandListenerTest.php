<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\EventListener;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ClassMetadataFactory;
use Doctrine\Persistence\ManagerRegistry;
use Ibexa\Bundle\Core\EventListener\SharedDatabaseCommandListener;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class SharedDatabaseCommandListenerTest extends TestCase
{
    private const array EXPONENTIAL = [
        'CREATE TABLE ezcontentobject (id INTEGER)',
        'CREATE TABLE ezsite_data (name TEXT, value TEXT)',
        "INSERT INTO ezsite_data VALUES ('ezpublish-version', '6.0.0')",
    ];

    private const array PLATFORM = [
        'CREATE TABLE ezcontentobject (id INTEGER)',
        'CREATE TABLE ezsite_data (name TEXT, value TEXT)',
        "INSERT INTO ezsite_data VALUES ('ibexa-release', '4.6')",
    ];

    private BufferedOutput $output;

    private Connection $default;

    /** @var list<string> what the entities of the project describe */
    private array $entityTables = [];

    protected function setUp(): void
    {
        $this->output = new BufferedOutput();
    }

    /**
     * @dataProvider providerForCommands
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $settings
     */
    public function testOnlyTheSharedConnectionIsRefused(
        string $command,
        array $input,
        array $settings,
        bool $runs
    ): void {
        self::assertSame($runs, $this->runs($command, $input, self::EXPONENTIAL, $settings), $this->output->fetch());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, string>, bool}>
     */
    public function providerForCommands(): iterable
    {
        $diff = 'doctrine:migrations:diff';
        $update = 'doctrine:schema:update';
        $connection = ['doctrine.migrations.preferred_connection' => 'own'];

        yield 'diff' => [$diff, [], [], false];
        yield 'diff, own entity manager' => [$diff, ['--em' => 'own'], [], true];
        yield 'diff, --conn is ignored by the command' => [$diff, ['--conn' => 'own'], [], false];
        yield 'diff, own entity manager in the settings' => [
            $diff, [], ['doctrine.migrations.preferred_em' => 'own'], true,
        ];
        yield 'diff, own connection in the settings' => [$diff, [], $connection, true];
        yield 'diff, own connection in the settings, --conn' => [$diff, ['--conn' => 'default'], $connection, false];
        yield 'diff, own connection in the settings, --em is ignored' => [
            $diff, ['--em' => 'default'], $connection, true,
        ];
        yield 'diff of the platform' => ['ibexa:doctrine:migrations:diff', ['--em' => 'own'], [], false];
        yield 'update' => [$update, ['--force' => true], [], true];
        yield 'complete update' => [$update, ['--force' => true, '--complete' => true], [], false];
        yield 'complete update, own' => [$update, ['--complete' => true, '--em' => 'own'], [], true];
        yield 'full drop' => ['doctrine:schema:drop', ['--full-database' => true], [], false];
        yield 'drop' => ['doctrine:schema:drop', ['--force' => true], [], false];
        yield 'drop, own' => ['doctrine:schema:drop', ['--force' => true, '--em' => 'own'], [], true];
        $database = 'doctrine:database:drop';
        yield 'drop the database' => [$database, ['--force' => true], [], false];
        yield 'drop the database, by name' => [$database, ['--force' => true, '--connection' => 'default'], [], false];
        yield 'drop the database, only shown' => [$database, [], [], false];
        yield 'drop the database, own' => [$database, ['--force' => true, '--connection' => 'own'], [], true];
        yield 'generate' => ['doctrine:migrations:generate', [], [], true];
        yield 'migrate' => ['doctrine:migrations:migrate', [], [], true];
    }

    /**
     * @dataProvider providerForOtherDatabases
     *
     * @param list<string> $sql
     */
    public function testDatabasesExponentialDoesNotUse(array $sql): void
    {
        $commands = ['doctrine:migrations:diff', 'ibexa:doctrine:migrations:diff', 'doctrine:database:drop'];
        foreach ($commands as $command) {
            self::assertTrue($this->runs($command, [], $sql), $this->output->fetch());
        }
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public function providerForOtherDatabases(): iterable
    {
        yield 'empty' => [[]];
        yield 'other tables' => [['CREATE TABLE app_order (id INTEGER)']];
        yield 'platform' => [self::PLATFORM];
        yield 'platform with its own table names' => [
            str_replace(['ezcontentobject', 'ezsite_data'], ['ibexa_content', 'ibexa_site_data'], self::PLATFORM),
        ];
        yield 'platform that was Exponential before' => [
            array_merge(self::EXPONENTIAL, ["INSERT INTO ezsite_data VALUES ('ibexa-release', '4.6')"]),
        ];
    }

    public function testUpdateStopsWhenAnEntityDescribesATableOfExponential(): void
    {
        $command = 'doctrine:schema:update';

        $this->entityTables = ['app_order'];
        self::assertTrue($this->runs($command, ['--force' => true], self::EXPONENTIAL));

        $this->entityTables = ['app_order', 'ezinfocollection'];
        self::assertTrue($this->runs($command, ['--force' => true], self::PLATFORM));
        self::assertTrue($this->runs($command, ['--force' => true, '--em' => 'own'], self::EXPONENTIAL));
        self::assertFalse($this->runs($command, ['--force' => true], self::EXPONENTIAL));
        self::assertStringContainsString('"ezinfocollection"', $this->output->fetch());

        $this->entityTables = ['expapikey'];
        self::assertFalse($this->runs($command, ['--force' => true], self::EXPONENTIAL));
    }

    public function testFilterOfTheProjectDoesNotHideExponential(): void
    {
        $filter = static function ($asset): bool {
            return strpos((string)($asset instanceof AbstractAsset ? $asset->getName() : $asset), 'ez') !== 0;
        };

        self::assertFalse($this->runs('doctrine:migrations:diff', [], self::EXPONENTIAL, [], $filter));
        self::assertSame($filter, $this->default->getConfiguration()->getSchemaAssetsFilter());
    }

    /**
     * @dataProvider providerForPlatformWithTablesOfExponential
     *
     * @param array<string, mixed> $settings
     * @param list<string> $sql
     */
    public function testPlatformDependsOnExponentialInTheProject(
        array $settings,
        array $sql,
        bool $runs
    ): void {
        foreach (['doctrine:migrations:diff', 'ibexa:doctrine:migrations:diff'] as $command) {
            self::assertSame($runs, $this->runs($command, [], array_merge(self::PLATFORM, $sql), $settings));
            $output = (string)preg_replace('/\s+/', ' ', $this->output->fetch());
            self::assertSame(!$runs, strpos($output, 'Exponential, which is part of this project,') !== false);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>, bool}>
     */
    public function providerForPlatformWithTablesOfExponential(): iterable
    {
        $bridge = ['ezpublish_legacy.enabled' => true];
        $tables = ['CREATE TABLE ezworkflow (id INTEGER)'];

        yield 'Exponential in the project, its tables' => [$bridge, $tables, false];
        yield 'Exponential in the project, no tables of it' => [$bridge, [], true];
        yield 'no Exponential in the project, tables from before an upgrade' => [[], $tables, true];
        yield 'no Exponential in the project, no tables of it' => [[], [], true];
        yield 'Exponential outside the project, its tables' => [
            ['ibexa.shared_database.used_by_exponential' => true],
            $tables,
            false,
        ];
        yield 'no Exponential outside the project' => [['ibexa.shared_database.used_by_exponential' => false], $tables, true];
        yield 'bridge switched off' => [['ezpublish_legacy.enabled' => false], $tables, true];
    }

    public function testDroppingADatabaseThatDoesNotExistIsNotRefused(): void
    {
        self::assertTrue($this->runs('doctrine:database:drop', ['--connection' => 'broken'], self::EXPONENTIAL));
    }

    public function testDroppingTheDatabaseOfASilentServerIsRefused(): void
    {
        self::assertFalse($this->runs('doctrine:database:drop', ['--connection' => 'silent'], []));
        self::assertStringContainsString('could not be found out', $this->getMessage());
    }

    /**
     * SQL Server drops no database someone is connected to, not even with a connection in the pool of ODBC.
     *
     * @dataProvider providerForCommandsOnSqlServer
     *
     * @param list<string> $expected
     */
    public function testConnectionLeavesTheDatabaseOfSqlServerBeforeItIsDropped(
        string $command,
        bool $canLeave,
        array $expected
    ): void {
        $schemaManager = self::createStub(AbstractSchemaManager::class);
        $schemaManager->method('listTableNames')->willReturn([]);
        $calls = [];
        $connection = self::createStub(Connection::class);
        $connection->method('getParams')->willReturn([]);
        $connection->method('getConfiguration')->willReturn(new Configuration());
        $connection->method('getDatabasePlatform')->willReturn(new SQLServerPlatform());
        $connection->method('createSchemaManager')->willReturn($schemaManager);
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql) use (&$calls, $canLeave): int {
                $calls[] = $sql;

                return $canLeave ? 0 : throw new RuntimeException('USE statement is not supported');
            }
        );
        $connection->method('close')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'close';
        });

        self::assertTrue($this->runs($command, [], [], [], null, $connection), $this->output->fetch());
        self::assertSame($expected, $calls);
    }

    /**
     * @return iterable<string, array{string, bool, list<string>}>
     */
    public function providerForCommandsOnSqlServer(): iterable
    {
        yield 'drop the database' => ['doctrine:database:drop', true, ['USE master', 'close']];
        yield 'drop the database, on Azure' => ['doctrine:database:drop', false, ['USE master']];
        yield 'compare the schema' => ['doctrine:schema:drop', true, []];
    }

    public function testMessageAboutTheWholeDatabase(): void
    {
        $this->runs('doctrine:database:drop', ['--force' => true], self::EXPONENTIAL);

        $message = $this->getMessage();
        self::assertStringContainsString('"doctrine:database:drop" was not run', $message);
        self::assertStringContainsString('Exponential uses this database too', $message);
        self::assertStringContainsString('removes the whole database', $message);
        self::assertStringNotContainsString('doctrine:migrations:generate', $message);
    }

    public function testMessageNamesReasonAndWayOut(): void
    {
        $this->runs('doctrine:schema:update', ['--complete' => true], self::EXPONENTIAL);

        $output = (string)preg_replace('/\s+/', ' ', $this->output->fetch());
        self::assertStringContainsString('"doctrine:schema:update" was not run', $output);
        self::assertStringContainsString('Exponential uses this database too', $output);
        self::assertStringContainsString('doctrine:migrations:generate', $output);
    }

    /**
     * @dataProvider providerForUndecided
     *
     * @param list<string> $sql
     * @param array<string, mixed> $input
     */
    public function testStopsWhenItCannotBeDecided(
        array $sql,
        array $input,
        string $reason
    ): void {
        self::assertFalse($this->runs('doctrine:migrations:diff', $input, $sql));

        $output = (string)preg_replace('/\s+/', ' ', $this->output->fetch());
        self::assertStringContainsString('could not be found out', $output);
        self::assertStringContainsString($reason, $output);
    }

    /**
     * @return iterable<string, array{list<string>, array<string, mixed>, string}>
     */
    public function providerForUndecided(): iterable
    {
        yield 'table not listed' => [['CREATE TABLE ezcontentobject (id INTEGER)'], [], 'ezsite_data'];
        yield 'table not readable' => [['CREATE TABLE ezsite_data (value TEXT)'], [], 'name'];
        yield 'no connection' => [[], ['--em' => 'broken'], 'unable to open'];
        yield 'unknown entity manager' => [[], ['--em' => 'missing'], 'missing'];
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string> $sql what the default connection has
     * @param array<string, mixed> $settings
     * @param callable|null $filter the "schema_filter" of the default connection
     * @param Connection|null $default instead of one to SQLite
     */
    private function runs(
        string $name,
        array $input,
        array $sql,
        array $settings = [],
        ?callable $filter = null,
        ?Connection $default = null
    ): bool {
        $default ??= DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $default->getConfiguration()->setSchemaAssetsFilter($filter);
        $this->default = $default;
        foreach ($sql as $statement) {
            $default->executeStatement($statement);
        }
        $connections = [
            'default' => $default,
            'own' => DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
            'silent' => DriverManager::getConnection([
                'driver' => 'pdo_mysql', 'host' => '127.0.0.1', 'port' => 1, 'dbname' => 'site', 'serverVersion' => '8.0.36',
            ]),
            'broken' => DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => '/missing/directory/file.db']),
        ];

        $command = new Command($name);
        $command->addOption('em', null, InputOption::VALUE_REQUIRED);
        if (strpos($name, 'migrations') !== false) {
            $command->addOption('conn', null, InputOption::VALUE_REQUIRED);
            $command->addOption('configuration', null, InputOption::VALUE_REQUIRED);
        } else {
            $command->addOption('force', null, InputOption::VALUE_NONE);
            $command->addOption('connection', null, InputOption::VALUE_REQUIRED);
            $command->addOption('complete', null, InputOption::VALUE_NONE);
            $command->addOption('full-database', null, InputOption::VALUE_NONE);
        }

        $listener = new SharedDatabaseCommandListener(
            new ServiceLocator([
                'doctrine' => function () use ($connections): ManagerRegistry {
                    return $this->createRegistry($connections);
                },
                'platform_connection' => static function () use ($default): Connection {
                    return $default;
                },
            ]),
            new ParameterBag($settings)
        );
        $event = new ConsoleCommandEvent($command, new ArrayInput($input, $command->getDefinition()), $this->output);
        $listener->onConsoleCommand($event);

        return $event->commandShouldRun();
    }

    /**
     * @param array<string, Connection> $connections
     */
    private function createRegistry(array $connections): ManagerRegistry
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerNames')->willReturn(['default' => 'default', 'own' => 'own']);
        $registry->method('getConnection')->willReturnCallback(
            static function (?string $name = null) use ($connections): Connection {
                return $connections[$name ?? 'default'];
            }
        );
        $registry->method('getManager')->willReturnCallback(
            function (?string $name = null) use ($connections): EntityManagerInterface {
                $name = $name ?? 'default';
                if (!isset($connections[$name])) {
                    throw new InvalidArgumentException("No manager named $name");
                }
                $entityManager = $this->createMock(EntityManagerInterface::class);
                $entityManager->method('getConnection')->willReturn($connections[$name]);
                $metadataFactory = $this->createMock(ClassMetadataFactory::class);
                $metadataFactory->method('getAllMetadata')->willReturn(array_map(
                    static function (string $table): ClassMetadata {
                        $metadata = new ClassMetadata(stdClass::class);
                        $metadata->setPrimaryTable(['name' => $table]);

                        return $metadata;
                    },
                    $this->entityTables
                ));
                $entityManager->method('getMetadataFactory')->willReturn($metadataFactory);

                return $entityManager;
            }
        );

        return $registry;
    }

    private function getMessage(): string
    {
        return (string)preg_replace('/\s+/', ' ', $this->output->fetch());
    }
}
