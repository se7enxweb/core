<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Ibexa\Bundle\RepositoryInstaller\Installer\CoreInstaller;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A project with an Exponential inside, on a database its kernel has no schema for: the installer must say so, not take
 * the schema of another database.
 *
 * @covers \Ibexa\Bundle\RepositoryInstaller\Installer\CoreInstaller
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
    public function testTheDatabaseIsRefused(
        AbstractPlatform $platform,
        string $directory
    ): void {
        foreach (['mysql/kernel_schema.sql', 'postgresql/kernel_schema.sql', 'sqlite/schema.sql'] as $file) {
            (new Filesystem())->dumpFile(
                $this->projectDirectory . '/ezpublish_legacy/kernel/sql/' . $file,
                'CREATE TABLE exprefused_item (id integer);'
            );
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf(
            'This installer has no schema of the legacy kernel for the database "%s" (expected as %s).',
            $directory,
            $this->projectDirectory . '/ezpublish_legacy/kernel/sql/' . $directory . '/kernel_schema.sql'
        ));

        $this->importLegacySchema($platform);
    }

    /**
     * @dataProvider provideDatabases
     */
    public function testNothingIsMissingWithoutExponential(AbstractPlatform $platform): void
    {
        $this->importLegacySchema($platform);
    }

    private function importLegacySchema(AbstractPlatform $platform): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->expects(self::never())->method('executeStatement');

        $installer = new class($connection, self::createStub(SchemaBuilderInterface::class), false) extends CoreInstaller {
            public string $projectDirectory = '';

            protected function getProjectDirectory(): string
            {
                return $this->projectDirectory;
            }
        };
        $installer->projectDirectory = $this->projectDirectory;
        $installer->setOutput(new BufferedOutput());

        (new ReflectionMethod(CoreInstaller::class, 'importLegacySchema'))->invoke($installer);
    }
}
