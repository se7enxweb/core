<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use DateTime;
use Ibexa\Contracts\Core\IO\BinaryFile;
use Ibexa\Contracts\Core\IO\BinaryFileCreateStruct;
use Ibexa\Core\IO\Exception\BinaryFileNotFoundException;
use Ibexa\Core\IO\IOMetadataHandler\MongoDbCluster;
use Ibexa\Core\IO\UrlDecorator;
use PHPUnit\Framework\Attributes\DataProvider;

final class FileClusterTest extends BaseGatewayComparisonTestCase
{
    private MongoDbCluster $cluster;

    protected function setUp(): void
    {
        parent::setUp();
        $prefix = self::createStub(UrlDecorator::class);
        $prefix->method('decorate')->willReturnCallback(static fn (string $id): string => 'var/site/storage/' . $id);
        $this->cluster = new MongoDbCluster($this->storage->getConnection(), $prefix);
    }

    public function testFileIsStoredWhereExponentialLooksForIt(): void
    {
        $file = $this->create('images/a.jpg', 100);

        $path = 'var/site/storage/images/a.jpg';
        self::assertSame('images/a.jpg', $file->id);
        self::assertEquals([
            'name' => $path,
            'name_trunk' => $path,
            'name_hash' => md5($path),
            'datatype' => 'image/jpeg',
            'scope' => 'image',
            'size' => 100,
            'mtime' => 1700000000,
            'expired' => 0,
        ], $this->storage->getConnection()->findOne('ezdfsfile', ['_id' => md5($path)]));
    }

    public function testFileIsLoadedReplacedAndDeleted(): void
    {
        $this->create('images/a.jpg', 100);
        $this->create('images/a.jpg', 200);

        $file = $this->cluster->load('images/a.jpg');
        self::assertSame(['images/a.jpg', 200, 1700000000], [$file->id, $file->size, $file->mtime->getTimestamp()]);
        self::assertTrue($this->cluster->exists('images/a.jpg'));
        self::assertSame('image/jpeg', $this->cluster->getMimeType('images/a.jpg'));

        $this->cluster->delete('images/a.jpg');
        self::assertFalse($this->cluster->exists('images/a.jpg'));
        $this->expectException(BinaryFileNotFoundException::class);
        $this->cluster->delete('images/a.jpg');
    }

    #[DataProvider('provideMarksOfDeletedFiles')]
    public function testFileThatExponentialDeletedIsGoneUntilItIsWrittenAgain(
        int $time,
        int $expired
    ): void {
        $this->create('images/a.jpg', 100);
        $this->storage->getConnection()->update(
            'ezdfsfile',
            ['_id' => md5('var/site/storage/images/a.jpg')],
            ['$set' => ['mtime' => $time, 'expired' => $expired]]
        );
        self::assertFalse($this->cluster->exists('images/a.jpg'));

        $this->create('images/a.jpg', 100);
        self::assertTrue($this->cluster->exists('images/a.jpg'));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function provideMarksOfDeletedFiles(): iterable
    {
        yield 'expired and time' => [-1700000000, 1];
        yield 'only expired' => [1700000000, 1];
        yield 'only time' => [-1700000000, 0];
    }

    public function testDirectoryIsDeletedWithoutItsNeighbors(): void
    {
        foreach (['images/a_1/x.jpg', 'images/a_1/b/y.jpg', 'images/a_10/x.jpg', 'images/aX1/x.jpg'] as $id) {
            $this->create($id, 1);
        }
        $this->cluster->deleteDirectory('images/a_1/');

        self::assertFalse($this->cluster->exists('images/a_1/x.jpg'));
        self::assertFalse($this->cluster->exists('images/a_1/b/y.jpg'));
        self::assertTrue($this->cluster->exists('images/a_10/x.jpg'));
        self::assertTrue($this->cluster->exists('images/aX1/x.jpg'));
    }

    private function create(
        string $id,
        int $size
    ): BinaryFile {
        $file = new BinaryFileCreateStruct();
        $file->id = $id;
        $file->mimeType = 'image/jpeg';
        $file->size = $size;
        $file->mtime = new DateTime('@1700000000');

        return $this->cluster->create($file);
    }
}
