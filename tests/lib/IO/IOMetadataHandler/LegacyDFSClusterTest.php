<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Tests\Core\IO\IOMetadataHandler;

use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Ibexa\Contracts\Core\IO\BinaryFile as SPIBinaryFile;
use Ibexa\Contracts\Core\IO\BinaryFileCreateStruct as SPIBinaryFileCreateStruct;
use Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException;
use Ibexa\Core\IO\Exception\BinaryFileNotFoundException;
use Ibexa\Core\IO\IOMetadataHandler;
use Ibexa\Core\IO\IOMetadataHandler\LegacyDFSCluster;
use Ibexa\Core\IO\UrlDecorator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class LegacyDFSClusterTest extends TestCase
{
    /** @var IOMetadataHandler&MockObject */
    private $handler;

    /** @var Connection&MockObject */
    private $dbalMock;

    /** @var QueryBuilder&MockObject */
    private $qbMock;

    /** @var UrlDecorator&MockObject */
    private $urlDecoratorMock;

    protected function setUp(): void
    {
        $this->dbalMock = $this->createMock(Connection::class);

        $this->qbMock = $this->getMockBuilder(QueryBuilder::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->dbalMock->method('createQueryBuilder')->willReturn($this->qbMock);
        $this->urlDecoratorMock = $this->createMock(UrlDecorator::class);

        $this->handler = new LegacyDFSCluster(
            $this->dbalMock,
            $this->urlDecoratorMock
        );
    }

    /**
     * @return iterable<array{string, string, int, DateTime, DateTime}>
     */
    public function providerCreate(): iterable
    {
        return [
            ['prefix/my/file.png', 'image/png', 123, new DateTime('@1307155200'), new DateTime('@1307155200')],
            ['prefix/my/file.png', 'image/png', 123, new DateTime('@1307155200'), new DateTime('@1307155200')], // Duplicate, should not fail
            ['prefix/my/file.png', 'image/png', 123, new DateTime('@1307155242'), new DateTime('@1307155242')],
        ];
    }

    /**
     * @dataProvider providerCreate
     */
    public function testCreate(
        string $id,
        string $mimeType,
        int $size,
        DateTime $mtime,
        DateTime $mtimeExpected
    ): void {
        $this->dbalMock
            ->expects(self::once())
            ->method('insert')
            ->with('ezdfsfile');

        $spiCreateStruct = new SPIBinaryFileCreateStruct();
        $spiCreateStruct->id = $id;
        $spiCreateStruct->mimeType = $mimeType;
        $spiCreateStruct->size = $size;
        $spiCreateStruct->mtime = $mtime;

        $spiBinary = $this->handler->create($spiCreateStruct);

        self::assertInstanceOf(SPIBinaryFile::class, $spiBinary);
        self::assertEquals($mtimeExpected, $spiBinary->mtime);
    }

    /**
     * PostgreSQL ends the transaction of the caller when an INSERT meets a row.
     */
    public function testCreateWritesAnExistingRowWithoutAnInsert(): void
    {
        $this->dbalMock
            ->expects(self::once())
            ->method('update')
            ->with('ezdfsfile', self::callback(static function (array $values): bool {
                return $values['expired'] === 0;
            }))
            ->willReturn(1);
        $this->dbalMock
            ->expects(self::never())
            ->method('insert');

        $this->handler->create($this->getCreateStruct());
    }

    public function testCreateWritesTheRowOfAFasterProcess(): void
    {
        $this->dbalMock
            ->expects(self::exactly(2))
            ->method('update')
            ->willReturnOnConsecutiveCalls(0, 1);
        $this->dbalMock
            ->expects(self::once())
            ->method('insert')
            ->willThrowException($this->createMock(UniqueConstraintViolationException::class));

        $this->handler->create($this->getCreateStruct());
    }

    private function getCreateStruct(): SPIBinaryFileCreateStruct
    {
        $spiCreateStruct = new SPIBinaryFileCreateStruct();
        $spiCreateStruct->id = 'prefix/my/file.png';
        $spiCreateStruct->mimeType = 'image/png';
        $spiCreateStruct->size = 123;
        $spiCreateStruct->mtime = new DateTime('@1307155200');

        return $spiCreateStruct;
    }

    public function testCreateInvalidArgument(): void
    {
        $this->dbalMock
            ->expects(self::never())
            ->method('insert');

        $spiCreateStruct = new SPIBinaryFileCreateStruct();
        $spiCreateStruct->id = 'prefix/my/file.png';
        $spiCreateStruct->mimeType = 'image/png';
        $spiCreateStruct->size = 123;
        $spiCreateStruct->mtime = 1307155242; // Invalid, should be a DateTime

        $this->expectException(InvalidArgumentException::class);
        $this->handler->create($spiCreateStruct);
    }

    public function testDelete(): void
    {
        $this->dbalMock
            ->expects(self::once())
            ->method('delete')
            ->with('ezdfsfile')
            ->willReturn(1);

        $this->handler->delete('prefix/my/file.png');
    }

    public function testDeleteNotFound(): void
    {
        $this->dbalMock
            ->expects(self::once())
            ->method('delete')
            ->with('ezdfsfile')
            ->willReturn(0);

        $this->expectException(BinaryFileNotFoundException::class);
        $this->handler->delete('prefix/my/file.png');
    }

    public function testLoad(): void
    {
        $this->setupQueryBuilderLoad(['size' => 123, 'datatype' => 'image/png', 'mtime' => 1307155200]);

        $expectedSpiBinaryFile = new SPIBinaryFile();
        $expectedSpiBinaryFile->id = 'prefix/my/file.png';
        $expectedSpiBinaryFile->size = 123;
        $expectedSpiBinaryFile->mtime = new DateTime('@1307155200');
        $expectedSpiBinaryFile->mimeType = 'image/png';

        self::assertEquals(
            $expectedSpiBinaryFile,
            $this->handler->load('prefix/my/file.png')
        );
    }

    public function testLoadNotFound(): void
    {
        $this->setupQueryBuilderLoad(false);

        $this->expectException(BinaryFileNotFoundException::class);
        $this->handler->load('prefix/my/file.png');
    }

    public function testExists(): void
    {
        $this->setupQueryBuilderLoad(['name_hash' => md5('prefix/my/file.png')]);

        self::assertTrue($this->handler->exists('prefix/my/file.png'));
    }

    public function testExistsNot(): void
    {
        $this->setupQueryBuilderLoad(false);

        self::assertFalse($this->handler->exists('prefix/my/file.png'));
    }

    public function testDeletedirectory(): void
    {
        $this->urlDecoratorMock
            ->expects(self::once())
            ->method('decorate')
            ->willReturn('prefix/images/_alias/subfolder');

        $this->qbMock
            ->expects(self::once())
            ->method('delete')
            ->with('ezdfsfile')
            ->willReturnSelf();

        $this->qbMock
            ->expects(self::once())
            ->method('where')
            ->with("name LIKE :spiPath ESCAPE '!'")
            ->willReturnSelf();

        $this->qbMock
            ->expects(self::once())
            ->method('setParameter')
            ->with(':spiPath', 'prefix/images/!_alias/subfolder/%')
            ->willReturnSelf();

        $this->qbMock
            ->expects(self::once())
            ->method('execute')
            ->willReturn(1);

        $this->handler->deleteDirectory('images/_alias/subfolder/');
    }

    /**
     * @return MockObject
     */
    protected function createDbalStatementMock()
    {
        return $this->createMock(Statement::class);
    }

    /**
     * @param array<mixed>|false $result
     */
    private function setupQueryBuilderLoad($result): void
    {
        $resultMock = $this->createMock(Result::class);
        $resultMock
            ->expects(self::once())
            ->method('fetchAssociative')
            ->willReturn($result);

        $this->qbMock
            ->expects(self::once())
            ->method('select')
            ->willReturnSelf();

        $this->qbMock
            ->expects(self::once())
            ->method('from')
            ->willReturnSelf();

        $this->qbMock
            ->method('andWhere')
            ->willReturnSelf();

        $this->qbMock
            ->method('setParameter')
            ->willReturnSelf();

        $this->qbMock
            ->method('execute')
            ->willReturn($resultMock);
    }
}
