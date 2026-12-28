<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use DateTime;
use Doctrine\DBAL\Connection;
use Ibexa\Contracts\Core\IO\BinaryFileCreateStruct;
use Ibexa\Core\IO\Exception\BinaryFileNotFoundException;
use Ibexa\Core\IO\IOMetadataHandler\LegacyDFSCluster;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The platform uses the table of the file cluster that Exponential created.
 */
final class ClusterFilesTest extends KernelTestCase
{
    private const FILE = 'images/a.png';

    private Connection $connection;

    private LegacyDFSCluster $handler;

    protected function setUp(): void
    {
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory === '') {
            self::markTestSkipped('Set EXPONENTIAL_DIR to a checkout of se7enxweb/exponential.');
        }

        self::bootKernel();
        $connection = self::getContainer()->get('ibexa.persistence.connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        (new ExponentialDatabase($connection, $directory))->createCluster();
        $this->handler = new LegacyDFSCluster($connection);
    }

    public function testAFileOfExponentialIsFound(): void
    {
        $this->connection->insert('ezdfsfile', [
            'name' => self::FILE,
            'name_trunk' => self::FILE,
            'name_hash' => md5(self::FILE),
            'datatype' => 'image/png',
            'scope' => 'image',
            'size' => 123,
            'mtime' => 1307155200,
            'expired' => 0,
            'status' => 0,
        ]);

        $this->assertFileIsFound();
    }

    public function testAFileOfThePlatformIsFound(): void
    {
        $this->createFile();

        $this->assertFileIsFound();
    }

    /**
     * Exponential keeps the row of a file it deletes: expired is 1 and the time becomes negative.
     *
     * @dataProvider provideDeletions
     */
    public function testAFileExponentialDeletedIsNotFound(string $change): void
    {
        $this->createFile();
        $this->connection->executeStatement('UPDATE ezdfsfile SET ' . $change);

        self::assertFalse($this->handler->exists(self::FILE));
        $this->expectException(BinaryFileNotFoundException::class);
        $this->handler->load(self::FILE);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDeletions(): iterable
    {
        yield 'expired and time' => ['mtime = -ABS(mtime), expired = 1'];
        yield 'only expired' => ['expired = 1'];
        yield 'only time' => ['mtime = -ABS(mtime)'];
    }

    private function createFile(): void
    {
        $file = new BinaryFileCreateStruct();
        $file->id = self::FILE;
        $file->mimeType = 'image/png';
        $file->size = 123;
        $file->mtime = new DateTime('@1307155200');
        $this->handler->create($file);
    }

    private function assertFileIsFound(): void
    {
        self::assertTrue($this->handler->exists(self::FILE));
        self::assertSame('image/png', $this->handler->getMimeType(self::FILE));
        $file = $this->handler->load(self::FILE);
        self::assertEquals(123, $file->size);
        self::assertEquals(new DateTime('@1307155200'), $file->mtime);
    }
}
