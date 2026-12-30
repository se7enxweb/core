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
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialOssInstaller;
use Ibexa\Bundle\RepositoryInstaller\Installer\Installer;
use Ibexa\Contracts\Core\Container\ApiLoader\RepositoryConfigurationProviderInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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
    private function createCommand(array $installers): InstallPlatformCommand
    {
        return new InstallPlatformCommand(
            $this->connection,
            new ServiceLocator($installers),
            $this->createMock(CacheItemPoolInterface::class),
            'test',
            $this->createMock(RepositoryConfigurationProviderInterface::class)
        );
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
        array $input = []
    ): CommandTester {
        $installer = $this->createMock(CoreInstaller::class);
        $installer->expects($installations)->method('importData');
        $command = $this->createCommand(['exponential-oss' => static fn (): Installer => $installer]);
        // An option of the console application
        $command->addOption('siteaccess', null, InputOption::VALUE_OPTIONAL);
        $tester = new CommandTester($command);
        $tester->execute(['type' => 'exponential-oss', '--skip-indexing' => true] + $input, ['interactive' => false]);

        return $tester;
    }
}
