<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\DB2Platform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Ibexa\Bundle\RepositoryInstaller\Installer\DbBasedInstaller;
use Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Bundle\RepositoryInstaller\Installer\DbBasedInstaller
 */
final class DatabaseWithoutInstallerFilesTest extends TestCase
{
    /**
     * @return iterable<string, array{AbstractPlatform, string}>
     */
    public static function provideDatabasesWithFiles(): iterable
    {
        yield 'MySQL' => [new MySQLPlatform(), 'mysql'];
        yield 'MariaDB' => [new MariaDBPlatform(), 'mysql'];
        yield 'PostgreSQL' => [new PostgreSQLPlatform(), 'postgresql'];
        yield 'SQLite' => [new SqlitePlatform(), 'sqlite'];
    }

    /**
     * @dataProvider provideDatabasesWithFiles
     */
    public function testEveryDatabaseHasItsOwnFile(
        AbstractPlatform $platform,
        string $directory
    ): void {
        self::assertStringEndsWith("/data/$directory/cleandata.sql", $this->getFile($platform));
    }

    public function testAnUnknownDatabaseIsNotTakenForMySql(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(DB2Platform::class);

        $this->getFile(new DB2Platform());
    }

    private function getFile(AbstractPlatform $platform): string
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);

        $installer = new class($connection) extends DbBasedInstaller {
            public function getFile(string $name): string
            {
                return $this->getKernelSQLFileForDBMS($name);
            }
        };

        return $installer->getFile('cleandata.sql');
    }
}
