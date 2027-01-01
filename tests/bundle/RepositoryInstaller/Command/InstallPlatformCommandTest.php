<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\Core\ApiLoader\RepositoryConfigurationProvider;
use Ibexa\Bundle\RepositoryInstaller\Command\InstallPlatformCommand;
use Ibexa\Bundle\RepositoryInstaller\Installer\CoreInstaller;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\DoctrineDatabase;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @covers \Ibexa\Bundle\RepositoryInstaller\Command\InstallPlatformCommand
 */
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

    /**
     * @dataProvider providerForContentTables
     */
    public function testRefusesToDeleteContent(string $table): void
    {
        $this->createContent($table);

        $tester = $this->runInstaller($this->never());

        self::assertSame(InstallPlatformCommand::EXIT_DATABASE_HAS_CONTENT, $tester->getStatusCode());
        self::assertStringContainsString('exponential:database:adopt', $tester->getDisplay());
        self::assertStringContainsString('--delete-existing-content', $tester->getDisplay());
    }

    /**
     * A "schema_filter" of the project hides the tables of the platform from Doctrine.
     *
     * @dataProvider providerForContentTables
     */
    public function testRefusesToDeleteContentTheProjectHides(string $table): void
    {
        $this->createContent($table);
        $this->connection->getConfiguration()->setSchemaAssetsFilter(static function (): bool {
            return false;
        });

        self::assertSame(
            InstallPlatformCommand::EXIT_DATABASE_HAS_CONTENT,
            $this->runInstaller($this->never())->getStatusCode()
        );
    }

    public function testAsksBeforeItDeletesTablesTheProjectHides(): void
    {
        $this->createContent('ezcontentobject');
        $this->connection->getConfiguration()->setSchemaAssetsFilter(static function (): bool {
            return false;
        });

        $tester = $this->runInstaller($this->never(), ['--delete-existing-content' => true], ['no']);

        self::assertStringContainsString('will delete data', $tester->getDisplay());
    }

    /**
     * @return iterable<array{string}>
     */
    public function providerForContentTables(): iterable
    {
        yield ['ezcontentobject'];
        yield ['ibexa_content'];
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

    public function testInstallsWhenTheContentTableIsEmpty(): void
    {
        $this->connection->executeStatement('CREATE TABLE ezcontentobject (id INTEGER)');

        self::assertSame(Command::SUCCESS, $this->runInstaller($this->once())->getStatusCode());
    }

    /**
     * Also when the project hides the tables of the platform from Doctrine.
     */
    public function testNotesThatMoreThan62LanguagesAreSupported(): void
    {
        $this->connection->getConfiguration()->setSchemaAssetsFilter(static function (): bool {
            return false;
        });

        $this->installWithTables(array_merge(['ezsite_data'], Gateway::TABLES));

        self::assertSame(ExtraLanguagesSupport::getEntry(), $this->getNote());
    }

    public function testNotesNothingWithoutTheTablesOfTheseLanguages(): void
    {
        $this->installWithTables(['ezsite_data']);

        self::assertNull($this->getNote());
    }

    /**
     * @param string[] $tables
     */
    private function installWithTables(array $tables): void
    {
        $installer = $this->createMock(CoreInstaller::class);
        $installer->expects(self::once())->method('importSchema')->willReturnCallback(function () use ($tables): void {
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
            $this->createMock(RepositoryConfigurationProvider::class),
            $this->projectDir,
            null,
            new ExtraLanguagesSupport(new DoctrineDatabase($this->connection))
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
     * @param string[] $answers
     */
    private function runInstaller(
        InvocationOrder $installations,
        array $input = [],
        array $answers = []
    ): CommandTester {
        $installer = $this->createMock(CoreInstaller::class);
        $installer->expects($installations)->method('importData');
        $command = new InstallPlatformCommand(
            $this->connection,
            new ServiceLocator(['exponential-oss' => static function () use ($installer): CoreInstaller {
                return $installer;
            }]),
            $this->createMock(CacheItemPoolInterface::class),
            'test',
            $this->createMock(RepositoryConfigurationProvider::class),
            $this->projectDir
        );
        // An option of the console application
        $command->addOption('siteaccess', null, InputOption::VALUE_OPTIONAL);
        $tester = new CommandTester($command);
        $tester->setInputs($answers);
        $tester->execute(
            ['type' => 'exponential-oss', '--skip-indexing' => true] + $input,
            ['interactive' => $answers !== []]
        );

        return $tester;
    }
}
