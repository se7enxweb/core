<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\User\Role\Gateway;

use Doctrine\DBAL\DBALException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Ibexa\Contracts\Core\Persistence\User\Role;
use Ibexa\Core\Persistence\Legacy\User\Role\Gateway\DoctrineDatabase;
use Ibexa\Tests\Core\Persistence\Legacy\TestCase;

/**
 * @covers \Ibexa\Core\Persistence\Legacy\User\Role\Gateway\DoctrineDatabase
 */
class DoctrineDatabaseTest extends TestCase
{
    /**
     * Database gateway to test.
     *
     * @var DoctrineDatabase
     */
    protected $databaseGateway;

    /**
     * Inserts DB fixture.
     *
     * @throws \Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->insertDatabaseFixture(
            __DIR__ . '/../../_fixtures/roles.php'
        );
    }

    /**
     * @throws DBALException
     */
    public function testCreateRole(): void
    {
        $gateway = $this->getDatabaseGateway();

        $spiRole = new Role([
            'identifier' => 'new_role',
            'status' => Role::STATUS_DRAFT,
        ]);
        $gateway->createRole($spiRole);
        $query = $this->getDatabaseConnection()->createQueryBuilder();

        $this->assertQueryResult(
            [
                [
                    'id' => '6',
                    'name' => 'new_role',
                    'version' => -1,
                ],
            ],
            $query
                ->select('id', 'name', 'version')
                ->from('ezrole')
                ->where(
                    $query->expr()->eq(
                        'name',
                        $query->createPositionalParameter('new_role', ParameterType::STRING)
                    )
                )
        );
    }

    /**
     * @throws DBALException
     */
    public function testLoadRoleAssignment(): void
    {
        $gateway = $this->getDatabaseGateway();

        $this->assertEquals(
            [
                [
                    'contentobject_id' => '12',
                    'id' => '25',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '2',
                ],
            ],
            $gateway->loadRoleAssignment(25)
        );
    }

    /**
     * @throws DBALException
     */
    public function testLoadRoleAssignmentsByGroupId(): void
    {
        $gateway = $this->getDatabaseGateway();

        $this->assertEquals(
            [
                [
                    'contentobject_id' => '11',
                    'id' => '28',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '1',
                ],
                [
                    'contentobject_id' => '11',
                    'id' => '34',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '5',
                ],
                [
                    'contentobject_id' => '11',
                    'id' => '40',
                    'limit_identifier' => 'Section',
                    'limit_value' => '3',
                    'role_id' => '4',
                ],
            ],
            $gateway->loadRoleAssignmentsByGroupId(11)
        );
    }

    /**
     * @throws DBALException
     */
    public function testLoadRoleAssignmentsByRoleId(): void
    {
        $gateway = $this->getDatabaseGateway();

        $this->assertEquals(
            [
                [
                    'contentobject_id' => '11',
                    'id' => '28',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '1',
                ],
                [
                    'contentobject_id' => '42',
                    'id' => '31',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '1',
                ],
                [
                    'contentobject_id' => '59',
                    'id' => '37',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '1',
                ],
            ],
            $gateway->loadRoleAssignmentsByRoleId(1)
        );
    }

    /**
     * @covers \Ibexa\Core\Persistence\Legacy\User\Role\Gateway\DoctrineDatabase::loadRoleAssignmentsByRoleIdWithOffsetAndLimit
     */
    public function testLoadRoleAssignmentsByRoleIdWithOffsetAndLimit(): void
    {
        $gateway = $this->getDatabaseGateway();

        self::assertEquals(
            [
                [
                    'contentobject_id' => '11',
                    'id' => '28',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '1',
                ],
                [
                    'contentobject_id' => '42',
                    'id' => '31',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '1',
                ],
            ],
            $gateway->loadRoleAssignmentsByRoleIdWithOffsetAndLimit(1, 0, 2)
        );
    }

    /**
     * The rows are stored in reverse, and SQLite is told to reverse every result that has no order of its own.
     * A query without a complete order therefore fails here every time, not only now and then.
     */
    public function testRolesPoliciesAndAssignmentsHaveFixedOrder(): void
    {
        $this->insertDatabaseFixture(__DIR__ . '/../../_fixtures/roles_in_reverse.php');

        $connection = $this->getDatabaseConnection();
        $isSqlite = $connection->getDatabasePlatform() instanceof SqlitePlatform;
        if ($isSqlite) {
            $connection->executeStatement('PRAGMA reverse_unordered_selects = ON');
        }

        try {
            $this->assertFixedOrder($this->getDatabaseGateway());
        } finally {
            if ($isSqlite) {
                $connection->executeStatement('PRAGMA reverse_unordered_selects = OFF');
            }
        }
    }

    private function assertFixedOrder(DoctrineDatabase $gateway): void
    {
        $role101 = [
            [101, 201, 'Section', '2'],
            [101, 201, 'Section', '1'],
            [101, 201, 'Language', 'eng-US'],
            [101, 202, null, null],
        ];

        self::assertSame(
            [[103, 204, 'Section', '2'], [103, 204, 'Language', 'eng-US']],
            $this->getPolicyRows($gateway->loadRoleDraftByRoleId(101))
        );
        self::assertSame(
            [...$role101, [102, 203, null, null]],
            $this->getPolicyRows($gateway->loadRolesForContentObjects([301, 302]))
        );

        $roleIds = array_column($this->getPolicyRows($gateway->loadRoles()), 0);
        $sortedRoleIds = $roleIds;
        sort($sortedRoleIds);
        self::assertSame($sortedRoleIds, $roleIds);
        self::assertContains(105, $roleIds);

        self::assertSame([412, 413], $this->getIds($gateway->loadRoleAssignmentsByGroupId(303)));
        self::assertSame([411, 412], $this->getIds($gateway->loadRoleAssignmentsByRoleId(104)));
    }

    /**
     * Reduces rows to role ID, policy ID, limitation and value.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array{int, int|null, string|null, string|null}>
     */
    private function getPolicyRows(array $rows): array
    {
        return array_map(
            static fn (array $row): array => [
                (int)$row['ezrole_id'],
                $row['ezpolicy_id'] === null ? null : (int)$row['ezpolicy_id'],
                $row['ezpolicy_limitation_identifier'],
                $row['ezpolicy_limitation_value_value'],
            ],
            $rows
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return int[]
     */
    private function getIds(array $rows): array
    {
        return array_map('intval', array_column($rows, 'id'));
    }

    /**
     * Returns a ready to test DoctrineDatabase gateway.
     *
     * @return DoctrineDatabase
     *
     * @throws DBALException
     */
    protected function getDatabaseGateway(): DoctrineDatabase
    {
        if (!isset($this->databaseGateway)) {
            $this->databaseGateway = new DoctrineDatabase(
                $this->getDatabaseConnection()
            );
        }

        return $this->databaseGateway;
    }
}

class_alias(DoctrineDatabaseTest::class, 'eZ\Publish\Core\Persistence\Legacy\Tests\User\Role\Gateway\DoctrineDatabaseTest');
