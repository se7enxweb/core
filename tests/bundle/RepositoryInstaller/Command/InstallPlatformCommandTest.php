<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\RepositoryInstaller\Command\InstallPlatformCommand;
use Ibexa\Bundle\RepositoryInstaller\Installer\CoreInstaller;
use Ibexa\Contracts\Core\Container\ApiLoader\RepositoryConfigurationProviderInterface;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\DoctrineDatabase;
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
     * A "schema_filter" of the project hides the tables of the platform from Doctrine.
     */
    public function testAsksBeforeItDeletesTablesTheProjectHides(): void
    {
        $this->connection->executeStatement('CREATE TABLE ibexa_content (id INTEGER)');
        $this->connection->getConfiguration()->setSchemaAssetsFilter(static function (): bool {
            return false;
        });
        $installer = $this->createMock(CoreInstaller::class);
        $installer->expects(self::never())->method('importSchema');
        $tester = new CommandTester($this->createCommand($installer));
        $tester->setInputs(['no']);

        self::assertSame(Command::SUCCESS, $tester->execute(['type' => 'exponential-oss']));
        self::assertStringContainsString('will delete data', $tester->getDisplay());
    }

    public function testTheContentOfADatabaseWithBothVersionEntriesIsNotDeleted(): void
    {
        $this->createContent(['ezpublish-version', 'ibexa-release']);

        $tester = $this->install(false);

        self::assertSame(InstallPlatformCommand::EXIT_DATABASE_HAS_CONTENT, $tester->getStatusCode());
        self::assertStringContainsString('--delete-existing-content', $tester->getDisplay());
    }

    public function testTheOptionInstallsAllTheSame(): void
    {
        $this->createContent(['ezpublish-version', 'ibexa-release']);

        self::assertSame(Command::SUCCESS, $this->install(true, ['--delete-existing-content' => true])->getStatusCode());
    }

    public function testTheOptionDoesNotOverruleTheRefusalOfADatabaseOfExponential(): void
    {
        $this->createContent(['ezpublish-version'], 'ezsite_data', 'ezcontentobject');

        self::assertSame(
            InstallPlatformCommand::EXIT_DATABASE_USED_BY_EXPONENTIAL,
            $this->install(false, ['--delete-existing-content' => true])->getStatusCode()
        );
    }

    public function testAProjectThePlatformInstalledIsInstalledAgainWithoutTheOption(): void
    {
        $this->createContent(['ibexa-release']);

        self::assertSame(Command::SUCCESS, $this->install(true)->getStatusCode());
    }

    /**
     * The project hides the tables from Doctrine.
     *
     * @param list<string> $versionEntries
     */
    private function createContent(
        array $versionEntries,
        string $siteDataTable = 'ibexa_site_data',
        string $contentTable = 'ibexa_content'
    ): void {
        $this->connection->executeStatement("CREATE TABLE $contentTable (id INTEGER PRIMARY KEY)");
        $this->connection->insert($contentTable, ['id' => 1]);
        $this->connection->executeStatement("CREATE TABLE $siteDataTable (name TEXT PRIMARY KEY, value TEXT)");
        foreach ($versionEntries as $name) {
            $this->connection->insert($siteDataTable, ['name' => $name, 'value' => '6']);
        }
        $this->connection->getConfiguration()->setSchemaAssetsFilter(static fn (): bool => false);
    }

    /**
     * @param array<string, bool> $options
     */
    private function install(
        bool $isInstalled,
        array $options = []
    ): CommandTester {
        $installer = $this->createMock(CoreInstaller::class);
        $installer->expects($isInstalled ? self::once() : self::never())->method('importSchema');

        $tester = new CommandTester($this->createCommand($installer));
        $tester->execute(
            ['type' => 'exponential-oss', '--skip-indexing' => true] + $options,
            ['interactive' => false]
        );

        return $tester;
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
        $tester = new CommandTester($this->createCommand($installer));

        self::assertSame(
            Command::SUCCESS,
            $tester->execute(['type' => 'exponential-oss', '--skip-indexing' => true], ['interactive' => false])
        );
    }

    private function createCommand(CoreInstaller $installer): InstallPlatformCommand
    {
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

        return $command;
    }

    private function getNote(): ?string
    {
        return (new DoctrineDatabase($this->connection))->getValue(ExtraLanguagesGuard::PLATFORM_NAME);
    }
}
