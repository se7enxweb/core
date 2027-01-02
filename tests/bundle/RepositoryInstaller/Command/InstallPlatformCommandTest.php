<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Command;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Ibexa\Bundle\Core\Command\ReindexCommand;
use Ibexa\Bundle\RepositoryInstaller\Command\InstallPlatformCommand;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckPurpose;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckResult;
use Ibexa\Bundle\RepositoryInstaller\Database\DatabaseCheck;
use Ibexa\Bundle\RepositoryInstaller\Database\DatabaseDescription;
use Ibexa\Bundle\RepositoryInstaller\Database\DatabaseReadiness;
use Ibexa\Bundle\RepositoryInstaller\Database\SupportLevel;
use Ibexa\Bundle\RepositoryInstaller\Installer\CoreInstaller;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialOssInstaller;
use Ibexa\Bundle\RepositoryInstaller\Installer\Installer;
use Ibexa\Contracts\Core\Container\ApiLoader\RepositoryConfigurationProviderInterface;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesSchemaManagerFactory;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\DoctrineDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(InstallPlatformCommand::class)]
final class InstallPlatformCommandTest extends TestCase
{
    private Connection $connection;

    private string $projectDir;

    private string $previousDir;

    protected function setUp(): void
    {
        $this->previousDir = (string)getcwd();
        $this->projectDir = sys_get_temp_dir() . '/' . uniqid('install', true);
        $filesystem = new Filesystem();
        $filesystem->mkdir([$this->projectDir . '/public', $this->projectDir . '/bin']);
        $filesystem->dumpFile($this->projectDir . '/bin/console', '<?php exit(0);');
        chdir($this->projectDir);
        $this->connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'path' => $this->projectDir . '/content.db',
        ]);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        chdir($this->previousDir);
        (new Filesystem())->remove($this->projectDir);
    }

    #[DataProvider('providerForContentTables')]
    public function testRefusesToDeleteContent(string $table): void
    {
        $this->createContent($table);

        $tester = $this->runInstaller($this->never());

        self::assertSame(InstallPlatformCommand::EXIT_DATABASE_HAS_CONTENT, $tester->getStatusCode());
        self::assertStringContainsString('exponential:database:adopt', $tester->getDisplay());
        self::assertStringContainsString('--delete-existing-content', $tester->getDisplay());
    }

    /**
     * @return iterable<array{string}>
     */
    public static function providerForContentTables(): iterable
    {
        yield ['ezcontentobject'];
        yield ['ibexa_content'];
    }

    /**
     * A "schema_filter" of the project hides the tables of the platform from Doctrine.
     *
     * @param class-string<CoreInstaller> $installer
     */
    #[DataProvider('providerForInstallers')]
    public function testRefusesWhenTheProjectHidesTheTables(
        string $type,
        string $installer
    ): void {
        $this->createContent('ibexa_content');
        $this->connection->getConfiguration()->setSchemaAssetsFilter(static fn (): bool => false);

        $tester = new CommandTester($this->createCommand([$type => fn (): Installer => new $installer($this->connection)]));
        $tester->execute(['type' => $type], ['interactive' => false]);

        self::assertSame(InstallPlatformCommand::EXIT_DATABASE_HAS_CONTENT, $tester->getStatusCode());
        self::assertStringContainsString('holds 1 content items', $tester->getDisplay());
    }

    /**
     * @param class-string<CoreInstaller> $installer
     */
    #[DataProvider('providerForInstallers')]
    public function testAsksWhenTheProjectHidesTheTables(
        string $type,
        string $installer
    ): void {
        $this->createContent('ibexa_content');
        $this->connection->getConfiguration()->setSchemaAssetsFilter(static fn (): bool => false);

        $tester = new CommandTester($this->createCommand([$type => fn (): Installer => new $installer($this->connection)]));
        $tester->setInputs(['no']);
        $tester->execute(['type' => $type, '--delete-existing-content' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('The database is not empty.', $tester->getDisplay());
        self::assertSame(1, $this->connection->fetchOne('SELECT COUNT(*) FROM ibexa_content'));
    }

    /**
     * @return iterable<array{string, class-string<CoreInstaller>}>
     */
    public static function providerForInstallers(): iterable
    {
        yield ['exponential-oss', ExponentialOssInstaller::class];
        yield ['exponential-media', ExponentialMediaInstaller::class];
    }

    public function testInstallsWhenToldToDeleteContent(): void
    {
        $this->createContent('ezcontentobject');
        $this->connection->executeStatement('CREATE TABLE of_exponential (without_type)');

        $tester = $this->runInstaller($this->once(), ['--delete-existing-content' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
    }

    public function testInstallsOnAnEmptyDatabase(): void
    {
        self::assertSame(Command::SUCCESS, $this->runInstaller($this->once())->getStatusCode());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function providerForTestTellsWhenTheSearchIndexIsNotComplete(): iterable
    {
        yield 'complete' => [0, Command::SUCCESS];
        yield 'some content is missing' => [ReindexCommand::EXIT_CONTENT_NOT_INDEXED, InstallPlatformCommand::EXIT_CONTENT_NOT_INDEXED];
    }

    #[DataProvider('providerForTestTellsWhenTheSearchIndexIsNotComplete')]
    public function testTellsWhenTheSearchIndexIsNotComplete(
        int $exitCodeOfReindex,
        int $expected
    ): void {
        (new Filesystem())->dumpFile($this->projectDir . '/bin/console', "<?php exit($exitCodeOfReindex);");

        $tester = $this->runInstaller($this->once(), ['--skip-indexing' => false]);

        self::assertSame($expected, $tester->getStatusCode());
        self::assertSame($expected !== Command::SUCCESS, str_contains($tester->getDisplay(), 'the search index lacks the content items'));
    }

    public function testInstallsWhenTheContentTableIsEmpty(): void
    {
        $this->connection->executeStatement('CREATE TABLE ezcontentobject (id INTEGER)');

        self::assertSame(Command::SUCCESS, $this->runInstaller($this->once())->getStatusCode());
    }

    public function testStopsBeforeAnythingIsWrittenWhenTheDatabaseIsNotReady(): void
    {
        $check = $this->createCheck([CheckResult::error('rights', 'No right to create tables.', 'Give it.')]);
        $check->expects($this->once())->method('check')->with(CheckPurpose::Installation);

        $tester = $this->runInstaller($this->never(), [], $check);

        self::assertSame(InstallPlatformCommand::EXIT_DATABASE_NOT_READY, $tester->getStatusCode());
        self::assertStringContainsString('No right to create tables.', $tester->getDisplay());
        self::assertStringContainsString('Give it.', $tester->getDisplay());
        self::assertFileDoesNotExist($this->projectDir . '/content.db');
    }

    public function testInstallsWithWarnings(): void
    {
        $tester = $this->runInstaller(
            $this->once(),
            [],
            $this->createCheck([CheckResult::warning('level', 'Not tested on this database.')])
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Not tested on this database.', $tester->getDisplay());
    }

    public function testLooksAgainOnceTheDatabaseIsCreated(): void
    {
        $check = $this->createMock(DatabaseCheck::class);
        $check->method('supports')->willReturn(true);
        $check->method('getDatabase')->willReturn(new DatabaseDescription('SQLite', null, SupportLevel::Supported));
        $check->expects($this->exactly(2))->method('check')->willReturnOnConsecutiveCalls(
            [CheckResult::ok(CheckResult::MISSING_DATABASE, 'The file is created.')],
            [CheckResult::error('rights', 'No right to create tables.')]
        );

        self::assertSame(
            InstallPlatformCommand::EXIT_DATABASE_NOT_READY,
            $this->runInstaller($this->never(), [], $check)->getStatusCode()
        );
    }

    /**
     * @param list<CheckResult> $results
     */
    private function createCheck(array $results): DatabaseCheck & MockObject
    {
        $check = $this->createMock(DatabaseCheck::class);
        $check->method('supports')->willReturn(true);
        $check->method('getDatabase')->willReturn(new DatabaseDescription('SQLite', null, SupportLevel::Supported));
        $check->method('check')->willReturn($results);

        return $check;
    }

    /**
     * @param class-string<CoreInstaller> $installer
     */
    #[DataProvider('providerForWhatTheTypesDo')]
    public function testTellsWhatTheTypeDoesWithTheContent(
        string $type,
        string $installer,
        string $expected,
        string $unexpected
    ): void {
        $this->createContent('ibexa_content');
        $command = $this->createCommand([$type => fn (): Installer => new $installer($this->connection)]);

        $tester = new CommandTester($command);
        $tester->execute(['type' => $type], ['interactive' => false]);
        $display = (string)preg_replace('/\s+/', ' ', $tester->getDisplay());

        self::assertSame(InstallPlatformCommand::EXIT_DATABASE_HAS_CONTENT, $tester->getStatusCode());
        self::assertStringContainsString($expected, $display);
        self::assertStringNotContainsString($unexpected, $display);
    }

    /**
     * @return iterable<string, array{string, class-string<CoreInstaller>, string, string}>
     */
    public static function providerForWhatTheTypesDo(): iterable
    {
        $keeps = 'keeps them, runs the open migrations and adds missing tables';
        $deletes = 'would delete';
        $installerOfAProject = new class(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])) extends CoreInstaller {};

        yield 'ibexa-oss' => ['ibexa-oss', CoreInstaller::class, $keeps, $deletes];
        yield 'exponential-oss' => ['exponential-oss', ExponentialOssInstaller::class, $keeps, $deletes];
        yield 'exponential-media' => ['exponential-media', ExponentialMediaInstaller::class, $deletes, $keeps];
        yield 'an installer of a project, which may delete content' => ['project', $installerOfAProject::class, $deletes, $keeps];
    }

    public function testTheOptionTellsWhatTheTypesDo(): void
    {
        $description = $this->createCommand([])->getDefinition()->getOption('delete-existing-content')->getDescription();

        self::assertStringContainsString('"exponential-media" deletes them', $description);
        self::assertStringContainsString('"ibexa-oss" and "exponential-oss" keep them', $description);
    }

    /**
     * @param array<string, callable(): Installer> $installers
     */
    private function createCommand(
        array $installers,
        ?DatabaseCheck $check = null
    ): InstallPlatformCommand {
        return new InstallPlatformCommand(
            $this->connection,
            new ServiceLocator($installers),
            $this->createMock(CacheItemPoolInterface::class),
            'test',
            $this->createMock(RepositoryConfigurationProviderInterface::class),
            databaseReadiness: $check === null ? null : new DatabaseReadiness([$check])
        );
    }

    /**
     * Also when the project hides the tables of the platform from Doctrine.
     */
    public function testNotesThatMoreThan62LanguagesAreSupported(): void
    {
        $this->connection->getConfiguration()->setSchemaAssetsFilter(static function (): bool {
            return false;
        });

        $this->installWithTables(array_merge(['ibexa_site_data'], Gateway::TABLES));

        self::assertSame(ExtraLanguagesSupport::getEntry(), $this->getNote());
    }

    public function testNotesNothingWithoutTheTablesOfTheseLanguages(): void
    {
        $this->installWithTables(['ibexa_site_data']);

        self::assertNull($this->getNote());
    }

    /**
     * With "ibexa.shared_database.names: exponential" the database has the table names of Exponential.
     */
    public function testNotesItInADatabaseWithTheNamesOfExponential(): void
    {
        $names = new ExponentialNames();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new NamesMiddleware($names)]);
        $configuration->setSchemaManagerFactory(
            new NamesSchemaManagerFactory(new DefaultSchemaManagerFactory(), $names)
        );
        $this->connection = DriverManager::getConnection(
            ['driver' => 'pdo_sqlite', 'path' => $this->projectDir . '/content.db'],
            $configuration
        );

        $this->installWithTables(array_merge(['ibexa_site_data'], Gateway::TABLES));

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->projectDir . '/content.db']);
        self::assertSame(
            ExtraLanguagesSupport::getEntry(),
            $connection->fetchOne('SELECT value FROM ezsite_data WHERE name = ?', [ExtraLanguagesGuard::PLATFORM_NAME])
        );
    }

    /**
     * @param string[] $tables
     */
    private function installWithTables(array $tables): void
    {
        $installer = $this->createMock(CoreInstaller::class);
        $installer->expects($this->once())->method('importSchema')->willReturnCallback(function () use ($tables): void {
            foreach ($tables as $table) {
                $this->connection->executeStatement("CREATE TABLE $table (name TEXT, value TEXT)");
            }
        });
        $command = new InstallPlatformCommand(
            $this->connection,
            new ServiceLocator(['exponential-oss' => static function () use ($installer): CoreInstaller {
                return $installer;
            }]),
            $this->createMock(CacheItemPoolInterface::class),
            'test',
            $this->createMock(RepositoryConfigurationProviderInterface::class),
            extraLanguagesSupport: new ExtraLanguagesSupport(new DoctrineDatabase($this->connection))
        );
        // An option of the console application
        $command->addOption('siteaccess', null, InputOption::VALUE_OPTIONAL);
        $tester = new CommandTester($command);

        self::assertSame(
            Command::SUCCESS,
            $tester->execute(['type' => 'exponential-oss', '--skip-indexing' => true], ['interactive' => false])
        );
    }

    private function getNote(): ?string
    {
        return (new DoctrineDatabase($this->connection))->getValue(ExtraLanguagesGuard::PLATFORM_NAME);
    }

    private function createContent(string $table): void
    {
        $this->connection->executeStatement("CREATE TABLE $table (id INTEGER)");
        $this->connection->executeStatement("INSERT INTO $table VALUES (1)");
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runInstaller(
        InvocationOrder $installations,
        array $input = [],
        ?DatabaseCheck $check = null
    ): CommandTester {
        $installer = $this->createMock(CoreInstaller::class);
        $installer->expects($installations)->method('importData');
        $command = $this->createCommand(['exponential-oss' => static fn (): Installer => $installer], $check);
        // An option of the console application
        $command->addOption('siteaccess', null, InputOption::VALUE_OPTIONAL);
        $tester = new CommandTester($command);
        $tester->execute($input + ['type' => 'exponential-oss', '--skip-indexing' => true], ['interactive' => false]);

        return $tester;
    }
}
