<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialOssInstaller;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The repository knows more databases than these installers have schema files for. Such a database has to end in an
 * error that names the database and the file.
 */
#[CoversClass(ExponentialOssInstaller::class)]
#[CoversClass(ExponentialMediaInstaller::class)]
final class DatabaseWithoutInstallerFilesTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/installer-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->projectDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testLegacySchema(): void
    {
        (new Filesystem())->mkdir($this->projectDir . '/ezpublish_legacy');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'This installer has no schema of the legacy kernel for the database "oracle" (expected as '
            . $this->projectDir . '/ezpublish_legacy/kernel/sql/oracle/kernel_schema.sql).'
        );
        $this->call(new ExponentialOssInstaller($this->createConnection()), 'importLegacySchema');
    }

    public function testLegacySchemaIsNotNeededWithoutTheLegacyKernel(): void
    {
        $connection = $this->createConnection();
        $connection->expects($this->never())->method('executeStatement');

        $this->call(new ExponentialOssInstaller($connection), 'importLegacySchema');
    }

    public function testLayoutsSchema(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'This installer has no schema of Exponential Layouts for the database "oracle" (expected as '
            . 'resources/data/schema.oracle.sql in se7enxweb/layouts-core or netgen/layouts-core).'
        );
        $this->call(new ExponentialMediaInstaller($this->createConnection()), 'importLayoutsSchema');
    }

    private function call(
        ExponentialOssInstaller | ExponentialMediaInstaller $installer,
        string $method
    ): void {
        $installer->setProjectDir($this->projectDir);
        (new ReflectionMethod($installer, $method))->invoke($installer);
    }

    private function createConnection(): Connection & MockObject
    {
        $schemaManager = $this->createMock(AbstractSchemaManager::class);
        $schemaManager->method('listTableNames')->willReturn([]);

        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new OraclePlatform());
        $connection->method('getConfiguration')->willReturn(new Configuration());
        $connection->method('createSchemaManager')->willReturn($schemaManager);

        return $connection;
    }
}
