<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Doctrine\Bundle\DoctrineBundle\ConnectionFactory;
use Ibexa\Bundle\RepositoryInstaller\Command\InstallPlatformCommand;
use Ibexa\Bundle\RepositoryInstaller\Installer\CoreInstaller;
use Ibexa\Bundle\RepositoryInstaller\Installer\Installer;
use Ibexa\Contracts\Core\Container\ApiLoader\RepositoryConfigurationProviderInterface;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbConnectionFactory;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(InstallPlatformCommand::class)]
final class InstallCommandTest extends TestCase
{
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
    }

    protected function tearDown(): void
    {
        chdir($this->previousDir);
        (new Filesystem())->remove($this->projectDir);
    }

    public function testDeletesNothing(): void
    {
        // The refusal needs no server
        $tester = $this->runCommand(
            'mongodb://127.0.0.1:1/exponential',
            $this->never(),
            ['--delete-existing-content' => true]
        );

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('deletes nothing', $tester->getDisplay());
    }

    public function testKeepsThePasswordOfASiteInUse(): void
    {
        $url = MongoDbDatabase::getUrl();
        if ($url === null) {
            self::markTestSkipped('The environment variable MONGODB_URL names no server');
        }
        // A database of its own, as the other tests keep theirs
        $url .= '_command';
        $connection = new Connection(ConnectionSettings::fromUrl($url));
        $connection->runOutsideTransaction(['dropDatabase' => 1]);
        $connection->insert('ezcontentobject', ['id' => 1, 'name' => 'Kept']);

        $tester = $this->runCommand($url, $this->once(), [], true);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringNotContainsString('password', $tester->getDisplay());
        self::assertStringContainsString('search index was not changed', $tester->getDisplay());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runCommand(
        string $url,
        InvocationOrder $installations,
        array $input = [],
        bool $interactive = false
    ): CommandTester {
        // The command also calls setOutput(), which the interface does not have
        $installer = $this->createMock(CoreInstaller::class);
        $installer->expects($installations)->method('importData');
        $command = new InstallPlatformCommand(
            (new MongoDbConnectionFactory(new ConnectionFactory()))->createConnection(['url' => $url]),
            new ServiceLocator(['exponential-oss' => static fn (): Installer => $installer]),
            self::createStub(CacheItemPoolInterface::class),
            'test',
            self::createStub(RepositoryConfigurationProviderInterface::class)
        );
        // An option of the console application
        $command->addOption('siteaccess', null, InputOption::VALUE_OPTIONAL);
        $tester = new CommandTester($command);
        $tester->execute(
            ['type' => 'exponential-oss', '--skip-indexing' => true] + $input,
            ['interactive' => $interactive]
        );

        return $tester;
    }
}
