<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Ibexa\Bundle\RepositoryInstaller\Installer\CoreInstaller;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A project with an Exponential inside, on a database its kernel has no schema for: the installer must say so, not take
 * the schema of another database.
 *
 * @covers \Ibexa\Bundle\RepositoryInstaller\Installer\CoreInstaller
 * @covers \Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller
 */
final class DatabaseWithoutLegacySchemaTest extends TestCase
{
    private string $projectDirectory;

    protected function setUp(): void
    {
        $this->projectDirectory = sys_get_temp_dir() . '/' . uniqid('database-without-legacy-schema-', true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDirectory);
    }

    /**
     * @return iterable<string, array{AbstractPlatform, string}>
     */
    public static function provideDatabases(): iterable
    {
        yield 'Oracle' => [new OraclePlatform(), 'oracle'];
        yield 'SQL Server' => [new SQLServerPlatform(), 'sqlserver'];
    }

    /**
     * @dataProvider provideDatabases
     */
    public function testTheDatabaseIsRefusedBeforeItChanges(
        AbstractPlatform $platform,
        string $directory
    ): void {
        $this->addExponential();

        foreach ([false, true] as $doctrineMigrationsEnabled) {
            $installer = new class($this->createConnection($platform), $this->createSchemaBuilder(), $doctrineMigrationsEnabled) extends CoreInstaller {
                public string $projectDirectory = '';

                protected function getProjectDirectory(): string
                {
                    return $this->projectDirectory;
                }
            };
            $installer->projectDirectory = $this->projectDirectory;
            $this->assertIsRefused($installer, $directory);
        }
    }

    /**
     * The installer of the demo drops the tables of an earlier one itself.
     *
     * @dataProvider provideDatabases
     */
    public function testTheDatabaseIsRefusedByTheInstallerOfTheDemo(
        AbstractPlatform $platform,
        string $directory
    ): void {
        $this->addExponential();
        $installer = new class($this->createConnection($platform), $this->createSchemaBuilder(), false) extends ExponentialMediaInstaller {
            public string $projectDirectory = '';

            protected function getProjectDirectory(): string
            {
                return $this->projectDirectory;
            }

            protected function findLayoutsSchemaFile(): string
            {
                return 'schema.sql';
            }
        };
        $installer->projectDirectory = $this->projectDirectory;

        $this->assertIsRefused($installer, $directory);
    }

    /**
     * @dataProvider provideDatabases
     */
    public function testNothingIsMissingWithoutExponential(AbstractPlatform $platform): void
    {
        $installer = new class($this->createConnection($platform), $this->createSchemaBuilder(), false) extends CoreInstaller {
            public string $projectDirectory = '';

            public function check(): void
            {
                $this->checkSchemaFiles();
            }

            protected function getProjectDirectory(): string
            {
                return $this->projectDirectory;
            }
        };
        $installer->projectDirectory = $this->projectDirectory;

        $installer->check();
    }

    private function assertIsRefused(
        CoreInstaller $installer,
        string $directory
    ): void {
        $installer->setOutput(new BufferedOutput());

        try {
            $installer->importSchema();
            self::fail('The installation went on without the tables of the legacy kernel.');
        } catch (RuntimeException $e) {
            self::assertSame(
                sprintf(
                    'This installer has no schema of the legacy kernel for the database "%s" (expected as %s).',
                    $directory,
                    $this->projectDirectory . '/ezpublish_legacy/kernel/sql/' . $directory . '/kernel_schema.sql'
                ),
                $e->getMessage()
            );
        }
    }

    private function addExponential(): void
    {
        foreach (['mysql/kernel_schema.sql', 'postgresql/kernel_schema.sql', 'sqlite/schema.sql'] as $file) {
            (new Filesystem())->dumpFile(
                $this->projectDirectory . '/ezpublish_legacy/kernel/sql/' . $file,
                'CREATE TABLE exprefused_item (id integer);'
            );
        }
    }

    private function createConnection(AbstractPlatform $platform): Connection
    {
        // an empty database: the installer looks for tables of an Exponential in it first
        $schemaManager = $this->createMock(AbstractSchemaManager::class);
        $schemaManager->method('tablesExist')->willReturn(false);

        $connection = $this->createMock(Connection::class);
        $connection->method('getConfiguration')->willReturn(new Configuration());
        $connection->method('createSchemaManager')->willReturn($schemaManager);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->expects(self::never())->method('executeStatement');

        return $connection;
    }

    private function createSchemaBuilder(): SchemaBuilderInterface
    {
        $schemaBuilder = $this->createMock(SchemaBuilderInterface::class);
        $schemaBuilder->expects(self::never())->method('buildSchema');

        return $schemaBuilder;
    }
}
