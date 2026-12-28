<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedGateway\DatabasePlatform;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Core\Persistence\Legacy\SharedGateway\DatabasePlatform\SqliteGateway;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\Persistence\Legacy\SharedGateway\DatabasePlatform\SqliteGateway
 */
final class SqliteGatewayTest extends TestCase
{
    private const TABLE = 'ezcontentobject_attribute';
    private const SEQUENCE = 'ezcontentobject_attribute_id_seq';
    private const LIMIT = 2147483647;

    private string $file;

    private Connection $connection;

    private SqliteGateway $gateway;

    protected function setUp(): void
    {
        $this->file = (string)tempnam(sys_get_temp_dir(), 'sqlite_gateway_');
        $this->connection = $this->connect();
        $this->connection->executeStatement(
            'CREATE TABLE ' . self::TABLE . ' (id INTEGER NOT NULL, version INTEGER NOT NULL, PRIMARY KEY (id, version))'
        );
        $this->gateway = new SqliteGateway($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        @unlink($this->file);
    }

    public function testFirstIdOfAnEmptyTable(): void
    {
        self::assertSame(1, $this->getNextId());
        self::assertSame(1, $this->gateway->getLastInsertedId(self::SEQUENCE));
    }

    public function testNextIdFollowsTheMaximumOfAllVersions(): void
    {
        $this->insert(7, 1);
        $this->insert(7, 2);
        $this->insert(12, 3);
        $this->insert(9, 4);

        self::assertSame(13, $this->getNextId());
    }

    public function testEveryIdOfOneRequestIsFree(): void
    {
        $ids = [];
        for ($i = 0; $i < 50; ++$i) {
            $ids[] = $id = $this->getNextId();
            $this->insert($id);
        }

        self::assertSame(range(1, 50), $ids);
    }

    public function testTwoCallsWithoutAnInsertGiveTwoIds(): void
    {
        $this->insert(3);

        self::assertSame([4, 5], [$this->getNextId(), $this->getNextId()]);
    }

    public function testIdIsFreeWhenAnotherProcessWritesInTheSameFile(): void
    {
        $this->insert($this->getNextId());

        $other = $this->connect();
        $other->insert(self::TABLE, ['id' => 2, 'version' => 1]);
        $other->insert(self::TABLE, ['id' => 3, 'version' => 1]);
        $other->close();

        self::assertSame(4, $this->getNextId());
    }

    public function testLastFreeIdBeforeTheLimitIsUsed(): void
    {
        $this->insert(self::LIMIT - 1);

        self::assertSame(self::LIMIT, $this->getNextId());
    }

    public function testIdsComeFromTheWidestFreeRangeWhenTheLimitIsReached(): void
    {
        $this->insert(1);
        $this->insert(2);
        $this->insert(500);
        $this->insert(1000000, 1);
        $this->insert(1000000, 2);
        $this->insert(2000000000);
        $this->insert(self::LIMIT);

        self::assertSame(1000001, $this->getNextId());
        $this->insert(1000001);
        self::assertSame(1000002, $this->getNextId());
        $this->insert(1000002);

        // A new request goes on in the same range
        $this->gateway = new SqliteGateway($this->connection);
        self::assertSame(1000003, $this->getNextId());
    }

    public function testIdTakenByAnotherProcessIsSkippedWhenTheLimitIsReached(): void
    {
        $this->insert(self::LIMIT);
        $this->insert($this->getNextId());
        $this->insert(2);

        self::assertSame(3, $this->getNextId());
    }

    public function testIdsAboveTheLimitDoNotHideFreeIds(): void
    {
        $this->insert(10);
        $this->insert(self::LIMIT + 5);

        self::assertSame(11, $this->getNextId());
    }

    public function testSequencesAreIndependent(): void
    {
        $this->connection->executeStatement('CREATE TABLE ezcontentclass (id INTEGER, version INTEGER)');
        $this->insert(20);

        self::assertSame(21, $this->getNextId());
        self::assertSame(
            1,
            $this->gateway->getColumnNextIntegerValue('ezcontentclass', 'id', 'ezcontentclass_id_seq')
        );
        self::assertSame(21, $this->gateway->getLastInsertedId(self::SEQUENCE));
    }

    private function connect(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file]);
    }

    private function insert(
        int $id,
        int $version = 1
    ): void {
        $this->connection->insert(self::TABLE, ['id' => $id, 'version' => $version]);
    }

    private function getNextId(): int
    {
        return (int)$this->gateway->getColumnNextIntegerValue(self::TABLE, 'id', self::SEQUENCE);
    }
}
