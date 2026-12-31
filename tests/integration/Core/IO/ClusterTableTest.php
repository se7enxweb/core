<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\IO;

use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Ibexa\Contracts\Core\IO\BinaryFileCreateStruct;
use Ibexa\Contracts\Core\Test\IbexaKernelTestCase;
use Ibexa\Core\IO\Exception\BinaryFileNotFoundException;
use Ibexa\Core\IO\IOMetadataHandler\LegacyDFSCluster;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Reads the file cluster from a table as Exponential creates it: "expired" is a number there, not a boolean, and not
 * every database has the column "status".
 */
#[CoversClass(LegacyDFSCluster::class)]
final class ClusterTableTest extends IbexaKernelTestCase
{
    private const string FILE = 'images/a.png';

    private Connection $connection;

    private LegacyDFSCluster $handler;

    private bool $hasTemporaryTable = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = self::getServiceByClassName(Connection::class);
        if (MongoDbDriver::getUrl($this->connection) !== null) {
            self::markTestSkipped('The table is one of an SQL database');
        }
        $platform = $this->connection->getDatabasePlatform();
        // On Oracle and SQL Server the table of the platform has a number already, and a temporary table cannot have the
        // same name
        $this->hasTemporaryTable = !$platform instanceof OraclePlatform && !$platform instanceof SQLServerPlatform;
        if ($this->hasTemporaryTable) {
            // A temporary table hides the one of the platform and needs no change of the schema
            $this->connection->executeStatement(
                $platform->getCreateTemporaryTableSnippetSQL() . ' ' . LegacyDFSCluster::DFS_FILE_TABLE
                . ' (name_hash VARCHAR(34) NOT NULL PRIMARY KEY, name VARCHAR(255) NOT NULL,'
                . ' name_trunk VARCHAR(255) NOT NULL, datatype VARCHAR(255) NOT NULL, scope VARCHAR(25) NOT NULL,'
                . ' size BIGINT DEFAULT 0 NOT NULL, mtime BIGINT DEFAULT 0 NOT NULL,'
                . ' expired SMALLINT DEFAULT 0 NOT NULL)'
            );
        }

        $this->handler = new LegacyDFSCluster($this->connection);
    }

    protected function tearDown(): void
    {
        if ($this->hasTemporaryTable) {
            $this->connection->executeStatement(
                $this->connection->getDatabasePlatform()->getDropTemporaryTableSQL(LegacyDFSCluster::DFS_FILE_TABLE)
            );
        }

        parent::tearDown();
    }

    public function testAFileIsFound(): void
    {
        $this->insertFile(1307155200, 0);

        self::assertTrue($this->handler->exists(self::FILE));
        self::assertSame('image/png', $this->handler->getMimeType(self::FILE));
        $file = $this->handler->load(self::FILE);
        self::assertEquals(123, $file->size);
        self::assertEquals(new DateTime('@1307155200'), $file->mtime);
    }

    public function testAWrittenFileIsFound(): void
    {
        $this->writeFile();

        self::assertEquals(456, $this->handler->load(self::FILE)->size);
    }

    /**
     * The repository stores images inside its transaction. PostgreSQL ends one in which a statement failed.
     */
    public function testADeletedFileIsWrittenInsideATransaction(): void
    {
        $this->insertFile(-1307155200, 1);

        $this->connection->beginTransaction();
        $this->writeFile();
        self::assertEquals(456, $this->handler->load(self::FILE)->size);
        $this->connection->commit();

        self::assertEquals(456, $this->handler->load(self::FILE)->size);
    }

    /**
     * MySQL counts no changed row when a row has the values already.
     */
    public function testAFileIsWrittenTwiceWithEqualValues(): void
    {
        $this->connection->beginTransaction();
        $this->writeFile();
        $this->writeFile();
        $this->connection->commit();

        self::assertEquals(456, $this->handler->load(self::FILE)->size);
    }

    #[DataProvider('provideDeletedFiles')]
    public function testADeletedFileIsNotFound(
        int $time,
        int $expired
    ): void {
        $this->insertFile($time, $expired);

        self::assertFalse($this->handler->exists(self::FILE));
        $this->expectException(BinaryFileNotFoundException::class);
        $this->handler->load(self::FILE);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function provideDeletedFiles(): iterable
    {
        yield 'expired and time' => [-1307155200, 1];
        yield 'only expired' => [1307155200, 1];
        yield 'only time' => [-1307155200, 0];
    }

    private function writeFile(): void
    {
        $createStruct = new BinaryFileCreateStruct();
        $createStruct->id = self::FILE;
        $createStruct->mimeType = 'image/png';
        $createStruct->size = 456;
        $createStruct->mtime = new DateTime('@1307155200');

        $this->handler->create($createStruct);
    }

    private function insertFile(
        int $time,
        int $expired
    ): void {
        $this->connection->insert(LegacyDFSCluster::DFS_FILE_TABLE, [
            'name' => self::FILE,
            'name_trunk' => self::FILE,
            'name_hash' => md5(self::FILE),
            'datatype' => 'image/png',
            'scope' => 'image',
            'size' => 123,
            'mtime' => $time,
            'expired' => $expired,
        ]);
    }
}
