<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\User\Policy;
use Ibexa\Contracts\Core\Persistence\User\Role;
use Ibexa\Contracts\Core\Persistence\User\RoleUpdateStruct;
use Ibexa\Core\Persistence\Legacy\User\Role\Gateway;
use Ibexa\Core\Persistence\Legacy\User\Role\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\User\Role\Gateway\MongoDb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class RoleGatewayTest extends BaseGatewayComparisonTestCase
{
    /**
     * @param callable(Gateway): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testSameAsSql(callable $call): void
    {
        $sql = new DoctrineDatabase($this->getDatabaseConnection());
        $mongoDb = new MongoDb($this->storage);

        $this->assertSameBehavior(
            static fn (): mixed => $call($sql),
            static fn (): mixed => $call($mongoDb),
            [
                Gateway::ROLE_TABLE,
                Gateway::POLICY_TABLE,
                Gateway::POLICY_LIMITATION_TABLE,
                Gateway::POLICY_LIMITATION_VALUE_TABLE,
                Gateway::USER_ROLE_TABLE,
            ]
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'load' => [static fn (Gateway $g): array => [
            $g->loadRole(1),
            $g->loadRole(4711),
            $g->loadRole(1, Role::STATUS_DRAFT),
            $g->loadRoleByIdentifier('Anonymous'),
            $g->loadRoleByIdentifier('Nobody'),
        ]];
        yield 'load all' => [static fn (Gateway $g): string => implode(',', array_map(
            static fn (array $row): string => $row['ibexa_role_id'] . '.' . $row['ibexa_policy_id'],
            $g->loadRoles()
        ))];
        yield 'drafts' => [static function (Gateway $g): array {
            self::createDraft($g);

            return [$g->loadRoles(Role::STATUS_DRAFT), $g->loadRoleDraftByRoleId(1), $g->loadRoles()];
        }];
        yield 'new role' => [static function (Gateway $g): string {
            $role = new Role(['identifier' => 'Writer', 'status' => Role::STATUS_DRAFT]);
            $created = $g->createRole($role);
            $copied = $g->copyRole(new Role(['identifier' => 'Copy', 'status' => Role::STATUS_DEFINED]));

            return $created->id . ' ' . $created->originalId . ' ' . $copied->id;
        }];
        yield 'publish a draft' => [static function (Gateway $g): void {
            $draftId = self::createDraft($g);
            $g->deleteRole(1);
            $g->publishRoleDraft($draftId, 1);
        }];
        yield 'publish a new role' => [static function (Gateway $g): void {
            $g->publishRoleDraft(self::createDraft($g));
        }];
        yield 'roles of content' => [static fn (Gateway $g): array => $g->loadRolesForContentObjects([11, 42])];
        yield 'roles of content, not there' => [
            static fn (Gateway $g): array => $g->loadRolesForContentObjects([4711]),
        ];
        yield 'drafts for content' => [static function (Gateway $g): array {
            self::createDraft($g);

            return $g->loadRolesForContentObjects([11, 42], Role::STATUS_DRAFT);
        }];
        yield 'policies of a user' => [
            static fn (Gateway $g): array => [$g->loadPoliciesByUserId(10), $g->loadPoliciesByUserId(14)],
        ];
        yield 'assignments' => [static fn (Gateway $g): array => [
            $g->loadRoleAssignment(25),
            $g->loadRoleAssignmentsByGroupId(11),
            $g->loadRoleAssignmentsByGroupId(10, true),
            $g->loadRoleAssignmentsByRoleId(1),
            [$g->countRoleAssignments(1), $g->countRoleAssignments(4711)],
            $g->loadRoleAssignmentsByRoleIdWithOffsetAndLimit(1, 0, 10),
            [count($g->loadRoleAssignmentsByRoleIdWithOffsetAndLimit(1, 1, 1))],
        ]];
        yield 'update' => [static function (Gateway $g): void {
            $struct = new RoleUpdateStruct();
            $struct->id = 1;
            $struct->identifier = 'Visitor';
            $g->updateRole($struct);
        }];
        yield 'delete' => [static function (Gateway $g): void {
            $g->deleteRole(1);
        }];
        yield 'delete a draft' => [static function (Gateway $g): void {
            $g->deleteRole(1, Role::STATUS_DRAFT);
            $g->deleteRole(self::createDraft($g), Role::STATUS_DRAFT);
        }];
        yield 'policies' => [static function (Gateway $g): array {
            $first = $g->addPolicy(1, new Policy([
                'module' => 'content',
                'function' => 'read',
                'limitations' => ['Section' => [2, 1], 'Class' => ['3']],
            ]));
            $second = $g->addPolicy(1, new Policy(['module' => '*', 'function' => '*', 'limitations' => '*']));
            $third = $g->addPolicy(1, new Policy([
                'module' => 'content',
                'function' => 'edit',
                'limitations' => ['Section' => [3]],
            ]));
            $g->addPolicyLimitations($second->id, ['Node' => []]);
            $g->removePolicyLimitations($first->id);
            $g->removePolicy($third->id);

            return [[$first->id, $second->id, $third->id, $third->roleId], $g->loadRole(1)];
        }];
    }

    private static function createDraft(Gateway $gateway): int
    {
        $draft = $gateway->createRole(
            new Role(['id' => 1, 'identifier' => 'Anonymous', 'status' => Role::STATUS_DRAFT])
        );
        $gateway->addPolicy($draft->id, new Policy([
            'module' => 'content',
            'function' => 'read',
            'originalId' => 1,
            'limitations' => ['Section' => [1]],
        ]));

        return $draft->id;
    }
}
