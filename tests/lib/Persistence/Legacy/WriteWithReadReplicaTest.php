<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\Location\CreateStruct;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Contracts\Core\Persistence\Filter\Query\CountQueryBuilder;
use Ibexa\Core\FieldType\BinaryFile\BinaryFileStorage\Gateway\DoctrineStorage;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway\DoctrineDatabase;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriteriaConverter;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\SortClauseConverter;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Writes go to the main database, also when a connection has read copies.
 */
#[CoversNothing]
final class WriteWithReadReplicaTest extends TestCase
{
    private string $primaryFile;

    private string $replicaFile;

    protected function setUp(): void
    {
        $this->primaryFile = (string)tempnam(sys_get_temp_dir(), 'primary_');
        $this->replicaFile = (string)tempnam(sys_get_temp_dir(), 'replica_');

        foreach ([$this->primaryFile, $this->replicaFile] as $file) {
            $connection = $this->connectToFile($file);
            $connection->executeStatement(
                'CREATE TABLE ibexa_binary_file (contentobject_attribute_id INTEGER, version INTEGER, ' .
                'filename TEXT, mime_type TEXT, original_filename TEXT, download_count INTEGER)'
            );
            $connection->insert('ibexa_binary_file', [
                'contentobject_attribute_id' => 10,
                'version' => 1,
                'filename' => 'file.pdf',
                'mime_type' => 'application/pdf',
                'original_filename' => 'old.pdf',
                'download_count' => 0,
            ]);
            $connection->executeStatement(
                'CREATE TABLE ' . DoctrineDatabase::NODE_ASSIGNMENT_TABLE . ' (contentobject_id INTEGER, ' .
                'contentobject_version INTEGER, from_node_id INTEGER, is_main INTEGER, op_code INTEGER, ' .
                'parent_node INTEGER, parent_remote_id TEXT, remote_id TEXT, sort_field INTEGER, ' .
                'sort_order INTEGER, priority INTEGER, is_hidden INTEGER)'
            );
            $connection->close();
        }
    }

    protected function tearDown(): void
    {
        @unlink($this->primaryFile);
        @unlink($this->replicaFile);
    }

    public function testFileReferenceIsUpdatedInTheMainDatabase(): void
    {
        $field = new Field([
            'id' => 10,
            'value' => new FieldValue([
                'externalData' => [
                    'id' => 'application/file.pdf',
                    'mimeType' => 'application/pdf',
                    'fileName' => 'new.pdf',
                    'downloadCount' => 0,
                ],
            ]),
        ]);

        $gateway = new DoctrineStorage($this->connectWithReplica());
        $gateway->storeFileReference(new VersionInfo(['versionNo' => 1]), $field);

        $query = 'SELECT original_filename FROM ibexa_binary_file';
        self::assertSame('new.pdf', $this->connectToFile($this->primaryFile)->fetchOne($query));
        self::assertSame('old.pdf', $this->connectToFile($this->replicaFile)->fetchOne($query));
    }

    public function testNodeAssignmentIsCreatedInTheMainDatabase(): void
    {
        $gateway = new DoctrineDatabase(
            $this->connectWithReplica(),
            $this->createMock(MaskGenerator::class),
            $this->createMock(CriteriaConverter::class),
            $this->createMock(SortClauseConverter::class),
            $this->createMock(CountQueryBuilder::class)
        );
        $gateway->createNodeAssignment(
            new CreateStruct([
                'contentId' => 68,
                'contentVersion' => 1,
                'mainLocationId' => true,
                'priority' => 1,
                'remoteId' => 'some_id',
                'sortField' => 2,
                'sortOrder' => 0,
                'hidden' => false,
            ]),
            77
        );

        $query = 'SELECT COUNT(*) FROM ' . DoctrineDatabase::NODE_ASSIGNMENT_TABLE;
        self::assertSame(1, (int)$this->connectToFile($this->primaryFile)->fetchOne($query));
        self::assertSame(0, (int)$this->connectToFile($this->replicaFile)->fetchOne($query));
    }

    private function connectWithReplica(): Connection
    {
        return DriverManager::getConnection([
            'wrapperClass' => PrimaryReadReplicaConnection::class,
            'driver' => 'pdo_sqlite',
            'primary' => ['path' => $this->primaryFile],
            'replica' => [['path' => $this->replicaFile]],
        ]);
    }

    private function connectToFile(string $file): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
    }
}
