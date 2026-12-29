<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\IO;

use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Ibexa\Contracts\Core\IO\BinaryFileCreateStruct;
use Ibexa\Core\IO\Exception\BinaryFileNotFoundException;
use Ibexa\Core\IO\IOMetadataHandler\LegacyDFSCluster;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The file cluster works with the table of the platform, where "expired" is a boolean, and with the one Exponential
 * creates, where it is a number.
 */
final class ClusterTableTest extends TestCase
{
    private const string FILE = 'images/a.png';

    private Connection $connection;

    private LegacyDFSCluster $handler;

    protected function setUp(): void
    {
        $url = getenv('DATABASE');
        if ($url !== false && preg_match('/^(oci8|sqlsrv):/', $url) === 1) {
            self::markTestSkipped('Ibexa\Tests\Integration\Core\IO\ClusterTableTest has the tests for this database.');
        }

        $this->connection = DriverManager::getConnection(
            (new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql', 'sqlite' => 'pdo_sqlite']))->parse(
                $url === false || $url === '' || str_starts_with($url, 'sqlite') ? 'sqlite:///:memory:' : $url
            )
        );
        $this->handler = new LegacyDFSCluster($this->connection);
    }

    protected function tearDown(): void
    {
        // The temporary table ends with the connection; a skipped test has none
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }

    #[DataProvider('provideTypes')]
    public function testAFileIsFound(
        string $type,
        string $no
    ): void {
        $this->createTable($type, $no);
        self::assertFalse($this->handler->exists(self::FILE));

        $this->createFile(123, 1307155200);

        $this->assertFileIsFound(123, 1307155200);
    }

    /**
     * Exponential keeps the row of a file it deletes: "expired" is set and the time becomes negative.
     */
    #[DataProvider('provideTypes')]
    public function testAFileExponentialDeletedIsNotFoundUntilItIsWrittenAgain(
        string $type,
        string $no,
        string $yes
    ): void {
        $this->createTable($type, $no);
        $this->createFile(123, 1307155200);

        $this->connection->executeStatement("UPDATE ibexa_dfs_file SET expired = $yes");
        $this->assertFileIsNotFound();
        $this->connection->executeStatement('UPDATE ibexa_dfs_file SET mtime = -ABS(mtime)');
        $this->assertFileIsNotFound();

        $this->createFile(456, 1307155300);
        $this->assertFileIsFound(456, 1307155300);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideTypes(): iterable
    {
        yield 'table of the platform' => ['BOOLEAN', 'FALSE', 'TRUE'];
        yield 'table of Exponential' => ['SMALLINT', '0', '1'];
    }

    private function createTable(
        string $type,
        string $no
    ): void {
        $this->connection->executeStatement(
            'CREATE TEMPORARY TABLE ibexa_dfs_file (name_hash VARCHAR(34) NOT NULL PRIMARY KEY, name TEXT NOT NULL, '
            . 'name_trunk TEXT NOT NULL, datatype VARCHAR(255) NOT NULL, scope VARCHAR(25) NOT NULL, '
            . "size BIGINT NOT NULL, mtime INTEGER NOT NULL, expired $type DEFAULT $no NOT NULL, "
            . "status $type DEFAULT $no NOT NULL)"
        );
    }

    private function createFile(
        int $size,
        int $time
    ): void {
        $file = new BinaryFileCreateStruct();
        $file->id = self::FILE;
        $file->mimeType = 'image/png';
        $file->size = $size;
        $file->mtime = new DateTime('@' . $time);
        $this->handler->create($file);
    }

    private function assertFileIsFound(
        int $size,
        int $time
    ): void {
        self::assertTrue($this->handler->exists(self::FILE));
        self::assertSame('image/png', $this->handler->getMimeType(self::FILE));
        $file = $this->handler->load(self::FILE);
        self::assertEquals($size, $file->size);
        self::assertEquals(new DateTime('@' . $time), $file->mtime);
    }

    private function assertFileIsNotFound(): void
    {
        self::assertFalse($this->handler->exists(self::FILE));
        try {
            $this->handler->load(self::FILE);
            self::fail('The file was found.');
        } catch (BinaryFileNotFoundException) {
        }
    }
}
