<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\TriggerNumbering;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TriggerNumbering::class)]
final class TriggerNumberingTest extends TestCase
{
    public function testNamesTheColumnsByTable(): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new OraclePlatform());
        $connection->method('fetchAllNumeric')->willReturn([
            ['EZCONTENTOBJECT', 'ID'],
            ['OF_THE_PROJECT', 'CREATED'],
            ['OF_THE_PROJECT', 'ID'],
        ]);

        self::assertSame(
            ['ezcontentobject' => ['id'], 'of_the_project' => ['created', 'id']],
            TriggerNumbering::find($connection)
        );
    }

    public function testAsksOnlyOracle(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new SQLitePlatform());
        $connection->expects($this->never())->method('fetchAllNumeric');

        self::assertSame([], TriggerNumbering::find($connection));
    }
}
