<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\IO\IOMetadataHandler;

use DateTime;
use Doctrine\DBAL\DriverManager;
use Ibexa\Contracts\Core\IO\BinaryFileCreateStruct;
use Ibexa\Core\IO\IOMetadataHandler\LegacyDFSCluster;
use PHPUnit\Framework\TestCase;

/**
 * Uses a table as Exponential creates it: not every database has the column "status" there.
 *
 * @covers \Ibexa\Core\IO\IOMetadataHandler\LegacyDFSCluster
 */
final class LegacyDFSClusterTableTest extends TestCase
{
    private const FILE = 'images/a.png';

    public function testAWrittenFileIsFound(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(
            'CREATE TABLE ezdfsfile (name_hash VARCHAR(34) NOT NULL PRIMARY KEY, name VARCHAR(255) NOT NULL,'
            . ' name_trunk VARCHAR(255) NOT NULL, datatype VARCHAR(255) NOT NULL, scope VARCHAR(25) NOT NULL,'
            . ' size BIGINT DEFAULT 0 NOT NULL, mtime BIGINT DEFAULT 0 NOT NULL,'
            . ' expired SMALLINT DEFAULT 0 NOT NULL)'
        );
        $handler = new LegacyDFSCluster($connection);
        $createStruct = new BinaryFileCreateStruct();
        $createStruct->id = self::FILE;
        $createStruct->mimeType = 'image/png';
        $createStruct->size = 456;
        $createStruct->mtime = new DateTime('@1307155200');

        $handler->create($createStruct);

        self::assertTrue($handler->exists(self::FILE));
        self::assertEquals(456, $handler->load(self::FILE)->size);
    }
}
