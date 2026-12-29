<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\IO\IOMetadataHandler;

use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Ibexa\Contracts\Core\IO\BinaryFile as SPIBinaryFile;
use Ibexa\Contracts\Core\IO\BinaryFileCreateStruct as SPIBinaryFileCreateStruct;
use Ibexa\Core\IO\Exception\BinaryFileNotFoundException;
use Ibexa\Core\IO\IOMetadataHandler\LegacyDFSCluster;
use Ibexa\Core\IO\UrlDecorator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class LegacyDFSClusterTest extends TestCase
{
    private LegacyDFSCluster $handler;

    private Connection & MockObject $dbalMock;

    /** @var QueryBuilder&MockObject */
    private QueryBuilder & MockObject $qbMock;

    private UrlDecorator & MockObject $urlDecoratorMock;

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
    public static function providerCreate(): iterable
    {
        return [
            ['prefix/my/file.png', 'image/png', 123, new DateTime('@1307155200'), new DateTime('@1307155200')],
            ['prefix/my/file.png', 'image/png', 123, new DateTime('@1307155200'), new DateTime('@1307155200')], // Duplicate, should not fail
            ['prefix/my/file.png', 'image/png', 123, new DateTime('@1307155242'), new DateTime('@1307155242')],
        ];
    }

    #[DataProvider('providerCreate')]
    public function testCreate(
        string $id,
        string $mimeType,
        int $size,
        DateTime $mtime,
        DateTime $mtimeExpected
    ): void {
        $this->dbalMock
            ->expects($this->once())
            ->method('insert')
            ->with(LegacyDFSCluster::DFS_FILE_TABLE);

        $spiCreateStruct = new SPIBinaryFileCreateStruct();
        $spiCreateStruct->id = $id;
        $spiCreateStruct->mimeType = $mimeType;
        $spiCreateStruct->size = $size;
        $spiCreateStruct->mtime = $mtime;

        $spiBinary = $this->handler->create($spiCreateStruct);

        self::assertEquals($mtimeExpected, $spiBinary->mtime);
    }

    /**
     * PostgreSQL ends the transaction of the caller when an INSERT meets a row.
     */
    public function testCreateWritesAnExistingRowWithoutAnInsert(): void
    {
        $this->dbalMock
            ->expects($this->once())
            ->method('update')
            ->with(LegacyDFSCluster::DFS_FILE_TABLE, self::callback(static function (array $values): bool {
                return $values['expired'] === 0;
            }))
            ->willReturn(1);
        $this->dbalMock
            ->expects($this->never())
            ->method('insert');

        $this->handler->create($this->getCreateStruct());
    }

    public function testCreateWritesTheRowOfAFasterProcess(): void
    {
        $this->dbalMock
            ->expects($this->exactly(2))
            ->method('update')
            ->willReturnOnConsecutiveCalls(0, 1);
        $this->dbalMock
            ->expects($this->once())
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

    public function testDelete(): void
    {
        $this->dbalMock
            ->expects($this->once())
            ->method('delete')
            ->with(LegacyDFSCluster::DFS_FILE_TABLE)
            ->willReturn(1);

        $this->handler->delete('prefix/my/file.png');
    }

    public function testDeleteNotFound(): void
    {
        $this->dbalMock
            ->expects($this->once())
            ->method('delete')
            ->with(LegacyDFSCluster::DFS_FILE_TABLE)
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
            ->expects($this->once())
            ->method('decorate')
            ->willReturn('prefix/images/_alias/subfolder');

        $this->qbMock
            ->expects($this->once())
            ->method('delete')
            ->with(LegacyDFSCluster::DFS_FILE_TABLE)
            ->willReturnSelf();

        $this->qbMock
            ->expects($this->once())
            ->method('where')
            ->with('name LIKE :spiPath ESCAPE :esc')
            ->willReturnSelf();
        $matcher = $this->exactly(2);

        $this->qbMock
            ->expects($matcher)
            ->method('setParameter')->willReturnCallback(function (...$parameters) use ($matcher): QueryBuilder & MockObject {
                if ($matcher->numberOfInvocations() === 1) {
                    self::assertSame('esc', $parameters[0]);
                    self::assertSame('\\', $parameters[1]);
                }
                if ($matcher->numberOfInvocations() === 2) {
                    self::assertSame('spiPath', $parameters[0]);
                    self::assertSame('prefix/images/\_alias/subfolder/%', $parameters[1]);
                }

                return $this->qbMock;
            });

        $this->qbMock
            ->expects($this->once())
            ->method('executeStatement')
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
    private function setupQueryBuilderLoad(array | false $result): void
    {
        $resultMock = $this->createMock(Result::class);
        $resultMock
            ->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn($result);

        $this->qbMock
            ->expects($this->once())
            ->method('select')
            ->willReturnSelf();

        $this->qbMock
            ->expects($this->once())
            ->method('from')
            ->willReturnSelf();

        $this->qbMock
            ->method('andWhere')
            ->willReturnSelf();

        $this->qbMock
            ->method('setParameter')
            ->willReturnSelf();

        $this->qbMock
            ->method('executeQuery')
            ->willReturn($resultMock);
    }
}
