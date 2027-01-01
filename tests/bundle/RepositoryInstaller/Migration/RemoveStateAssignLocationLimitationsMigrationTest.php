<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Migration\RemoveStateAssignLocationLimitationsMigration;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A policy must not give more rights after the migration than before.
 *
 * @covers \Ibexa\Bundle\RepositoryInstaller\Migration\RemoveStateAssignLocationLimitationsMigration
 */
final class RemoveStateAssignLocationLimitationsMigrationTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'CREATE TABLE ezrole (id INTEGER, name TEXT, version INTEGER)',
            'CREATE TABLE ezpolicy (id INTEGER, role_id INTEGER, module_name TEXT, function_name TEXT)',
            'CREATE TABLE ezpolicy_limitation (id INTEGER, policy_id INTEGER, identifier TEXT)',
            'CREATE TABLE ezpolicy_limitation_value (id INTEGER, limitation_id INTEGER, value TEXT)',
            "INSERT INTO ezrole VALUES (1, 'Readers', 0), (2, 'Sections', 0)",
            "INSERT INTO ezpolicy VALUES (1, 1, 'content', 'read'), (2, 2, 'state', 'assign')",
            "INSERT INTO ezpolicy_limitation VALUES (1, 1, 'Subtree'), (2, 2, 'Section')",
            "INSERT INTO ezpolicy_limitation_value VALUES (1, 1, '/1/2/'), (2, 2, '1')",
        ] as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    public function testKeepsTheLimitationsAndNamesTheRoles(): void
    {
        foreach ([
            "INSERT INTO ezrole VALUES (3, 'Location', 0), (4, 'Subtree and Section', 0)",
            "INSERT INTO ezpolicy VALUES (3, 3, 'state', 'assign'), (4, 4, 'state', 'assign')",
            "INSERT INTO ezpolicy_limitation VALUES (3, 3, 'Node'), (4, 4, 'Subtree'), (5, 4, 'Section')",
            "INSERT INTO ezpolicy_limitation_value VALUES (3, 3, '2'), (4, 4, '/1/2/'), (5, 5, '1')",
        ] as $sql) {
            $this->connection->executeStatement($sql);
        }
        $before = $this->getRows();

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(self::stringContains(': Location, Subtree and Section. '));
        $this->migrate($logger);

        self::assertSame($before, $this->getRows());
    }

    public function testRemovesValuesWithoutALimitation(): void
    {
        $before = $this->getRows();
        $this->connection->executeStatement("INSERT INTO ezpolicy_limitation_value VALUES (9, 9, '2')");

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $this->migrate($logger);

        self::assertSame($before, $this->getRows());
    }

    private function migrate(LoggerInterface $logger): void
    {
        $schema = new Schema();
        $schema->createTable('ezpolicy_limitation')->addColumn('id', 'integer');

        $migration = new RemoveStateAssignLocationLimitationsMigration($this->connection, $logger);
        $migration->up($schema);
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }

    /**
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function getRows(): array
    {
        return [
            $this->connection->fetchAllAssociative('SELECT * FROM ezpolicy_limitation ORDER BY id'),
            $this->connection->fetchAllAssociative('SELECT * FROM ezpolicy_limitation_value ORDER BY id'),
        ];
    }
}
