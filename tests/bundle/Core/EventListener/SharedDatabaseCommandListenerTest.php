<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\EventListener;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Ibexa\Bundle\Core\EventListener\SharedDatabaseCommandListener;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ServiceLocator;

#[CoversClass(SharedDatabaseCommandListener::class)]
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

    protected function setUp(): void
    {
        $this->output = new BufferedOutput();
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $settings
     */
    #[DataProvider('provideCommands')]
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
    public static function provideCommands(): iterable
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
        yield 'update' => [$update, ['--force' => true], [], false];
        yield 'update, own' => [$update, ['--em' => 'own'], [], true];
        yield 'drop' => ['doctrine:schema:drop', ['--force' => true], [], false];
        yield 'drop, own' => ['doctrine:schema:drop', ['--force' => true, '--em' => 'own'], [], true];
        $database = 'doctrine:database:drop';
        yield 'drop the database' => [$database, ['--force' => true], [], false];
        yield 'drop the database, by name' => [$database, ['--force' => true, '--connection' => 'default'], [], false];
        yield 'drop the database, only shown' => [$database, [], [], false];
        yield 'drop the database, own' => [$database, ['--force' => true, '--connection' => 'own'], [], true];
        yield 'generate' => ['doctrine:migrations:generate', [], [], true];
        yield 'migrate' => ['doctrine:migrations:migrate', [], [], true];
        yield 'adopt' => ['exponential:database:adopt', [], [], true];
    }

    /**
     * @param list<string> $sql
     */
    #[DataProvider('provideOtherDatabases')]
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
    public static function provideOtherDatabases(): iterable
    {
        yield 'empty' => [[]];
        yield 'other tables' => [['CREATE TABLE app_order (id INTEGER)']];
        yield 'platform' => [self::PLATFORM];
        yield 'platform that was Exponential before' => [
            array_merge(self::EXPONENTIAL, ["INSERT INTO ezsite_data VALUES ('ibexa-release', '4.6')"]),
        ];
    }

    public function testFilterOfTheProjectDoesNotHideExponential(): void
    {
        $filter = static function (string $asset): bool {
            return !str_starts_with($asset, 'ez');
        };

        self::assertFalse($this->runs('doctrine:migrations:diff', [], self::EXPONENTIAL, [], $filter));
        self::assertSame($filter, $this->default->getConfiguration()->getSchemaAssetsFilter());
    }

    /**
     * @param array<string, mixed> $settings
     * @param list<string> $sql
     */
    #[DataProvider('providePlatformWithTablesOfExponential')]
    public function testPlatformDependsOnExponentialInTheProject(
        array $settings,
        array $sql,
        bool $runs
    ): void {
        foreach (['doctrine:migrations:diff', 'ibexa:doctrine:migrations:diff'] as $command) {
            self::assertSame($runs, $this->runs($command, [], array_merge(self::PLATFORM, $sql), $settings));
            $output = (string)preg_replace('/\s+/', ' ', $this->output->fetch());
            self::assertSame(!$runs, str_contains($output, 'uses this database too'));
            self::assertSame(
                !$runs && isset($settings['ezpublish_legacy.enabled']),
                str_contains($output, 'Exponential, which is part of this project,')
            );
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>, bool}>
     */
    public static function providePlatformWithTablesOfExponential(): iterable
    {
        $bridge = ['ezpublish_legacy.enabled' => true];
        $tables = ['CREATE TABLE ezworkflow (id INTEGER)'];

        yield 'Exponential in the project, its tables' => [$bridge, $tables, false];
        yield 'Exponential in the project, no tables of it' => [$bridge, [], true];
        yield 'no Exponential in the project, tables from before an upgrade' => [[], $tables, true];
        yield 'no Exponential in the project, no tables of it' => [[], [], true];
        yield 'bridge switched off' => [['ezpublish_legacy.enabled' => false], $tables, true];
        yield 'Exponential outside the project' => [
            ['ibexa.shared_database.used_by_exponential' => true], $tables, false,
        ];
        yield 'names of Exponential' => [['ibexa.shared_database.exponential_names' => true], $tables, false];
        yield 'no Exponential outside the project' => [
            ['ibexa.shared_database.used_by_exponential' => false], $tables, true,
        ];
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
     * @param list<string> $expected
     */
    #[DataProvider('provideCommandsOnSqlServer')]
    public function testConnectionLeavesTheDatabaseOfSqlServerBeforeItIsDropped(
        string $command,
        bool $canLeave,
        array $expected
    ): void {
        $calls = [];
        $connection = self::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new SQLServerPlatform());
        $connection->method('createSchemaManager')->willReturn(self::createStub(AbstractSchemaManager::class));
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
    public static function provideCommandsOnSqlServer(): iterable
    {
        yield 'drop the database' => ['doctrine:database:drop', true, ['USE master', 'close']];
        yield 'drop the database, on Azure' => ['doctrine:database:drop', false, ['USE master']];
        yield 'diff' => ['doctrine:migrations:diff', true, []];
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
        $this->runs('doctrine:schema:update', ['--force' => true], self::EXPONENTIAL);

        $output = (string)preg_replace('/\s+/', ' ', $this->output->fetch());
        self::assertStringContainsString('"doctrine:schema:update" was not run', $output);
        self::assertStringContainsString('Exponential uses this database too', $output);
        self::assertStringContainsString('doctrine:migrations:generate', $output);
    }

    /**
     * @param list<string> $sql
     * @param array<string, mixed> $input
     */
    #[DataProvider('provideUndecided')]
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
    public static function provideUndecided(): iterable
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
        if ($filter !== null) {
            $default->getConfiguration()->setSchemaAssetsFilter($filter);
        }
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
        if (str_contains($name, 'migrations')) {
            $command->addOption('conn', null, InputOption::VALUE_REQUIRED);
            $command->addOption('configuration', null, InputOption::VALUE_REQUIRED);
        } else {
            $command->addOption('force', null, InputOption::VALUE_NONE);
            $command->addOption('connection', null, InputOption::VALUE_REQUIRED);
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
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getManagerNames')->willReturn(['default' => 'default', 'own' => 'own']);
        $registry->method('getConnection')->willReturnCallback(
            static function (?string $name = null) use ($connections): Connection {
                return $connections[$name ?? 'default'];
            }
        );
        $registry->method('getManager')->willReturnCallback(
            static function (?string $name = null) use ($connections): EntityManagerInterface {
                $name ??= 'default';
                if (!isset($connections[$name])) {
                    throw new InvalidArgumentException("No manager named $name");
                }
                $entityManager = self::createStub(EntityManagerInterface::class);
                $entityManager->method('getConnection')->willReturn($connections[$name]);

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
