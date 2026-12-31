<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Databases;

use Ibexa\Bundle\RepositoryInstaller\Installer\CoreInstaller;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\ApplicationTester;

abstract class TestCase extends KernelTestCase
{
    /** @var list<TestDatabase> */
    private array $databases = [];

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->databases as $database) {
            $database->drop();
        }
        $this->databases = [];
        unset($_ENV[TestKernel::DATABASE]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEngines(): iterable
    {
        foreach (TestDatabase::getTestedEngines() as $engine) {
            yield $engine => [$engine];
        }
    }

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected function createDatabase(
        string $engine,
        string $purpose
    ): TestDatabase {
        return $this->databases[] = TestDatabase::create($engine, $purpose);
    }

    protected function useDatabase(string $url): void
    {
        self::ensureKernelShutdown();
        $_ENV[TestKernel::DATABASE] = $url;
        self::bootKernel();
    }

    protected function install(): void
    {
        $installer = self::getContainer()->get(CoreInstaller::class);
        self::assertInstanceOf(CoreInstaller::class, $installer);
        $installer->setOutput(new BufferedOutput());
        $installer->importSchema();
        $installer->importData();
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function executeCommand(
        string $command,
        array $input = []
    ): ApplicationTester {
        self::assertNotNull(self::$kernel);
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => $command] + $input, ['interactive' => false]);

        return $tester;
    }
}
