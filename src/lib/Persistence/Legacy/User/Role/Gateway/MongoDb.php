<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\User\Role\Gateway;

use Ibexa\Contracts\Core\Persistence\User\Handler;
use Ibexa\Contracts\Core\Persistence\User\Policy;
use Ibexa\Contracts\Core\Persistence\User\Role;
use Ibexa\Contracts\Core\Persistence\User\RoleUpdateStruct;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\User\Role\Gateway;

/**
 * @internal Gateway implementation is considered internal. Use Persistence User Handler instead.
 *
 * @see Handler
 */
final class MongoDb extends Gateway
{
    /** Marks the draft of a role that was never published */
    private const int NEW_ROLE = -1;

    public function __construct(private readonly Storage $storage) {}

    public function createRole(Role $role): Role
    {
        // The column "version" of a draft holds the id of the role it was made from
        $originalId = $role->status === Role::STATUS_DRAFT
            ? ($role->id ?: self::NEW_ROLE)
            : Role::STATUS_DEFINED;
        $id = $this->insertRole($role->identifier, $originalId);
        if (!isset($role->id) || (int)$role->id < 1 || $role->status === Role::STATUS_DRAFT) {
            $role->id = $id;
        }
        $role->originalId = $originalId;

        return $role;
    }

    public function copyRole(Role $role): Role
    {
        $role->id = $this->insertRole($role->identifier, $role->status);

        return $role;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadRole(
        int $roleId,
        int $status = Role::STATUS_DEFINED
    ): array {
        return $this->findRolesWithPolicies(['id' => $roleId] + $this->getStatusFilter($status));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadRoleByIdentifier(
        string $identifier,
        int $status = Role::STATUS_DEFINED
    ): array {
        return $this->findRolesWithPolicies(['name' => $identifier] + $this->getStatusFilter($status));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadRoleDraftByRoleId(int $roleId): array
    {
        return $this->findRolesWithPolicies(['version' => $roleId]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadRoles(int $status = Role::STATUS_DEFINED): array
    {
        return $this->findRolesWithPolicies($this->getStatusFilter($status));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadRolesForContentObjects(
        array $contentIds,
        int $status = Role::STATUS_DEFINED
    ): array {
        return $this->storage->readAtOnce(fn (): array => $this->findRolesOfContent($contentIds, $status));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadRoleAssignment(int $roleAssignmentId): array
    {
        return $this->findAssignments(['id' => $roleAssignmentId]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadRoleAssignmentsByGroupId(
        int $groupId,
        bool $inherited = false
    ): array {
        return $this->storage->readAtOnce(function () use ($groupId, $inherited): array {
            $groupIds = $inherited ? $this->fetchUserGroups($groupId) : [];
            $groupIds[] = $groupId;

            return $this->findAssignments(['contentobject_id' => ['in' => $groupIds]]);
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadRoleAssignmentsByRoleId(int $roleId): array
    {
        return $this->findAssignments(['role_id' => $roleId]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadRoleAssignmentsByRoleIdWithOffsetAndLimit(
        int $roleId,
        int $offset,
        ?int $limit
    ): array {
        return array_slice($this->findAssignmentsOfPublished($roleId), $offset, $limit);
    }

    public function countRoleAssignments(int $roleId): int
    {
        return count($this->findAssignmentsOfPublished($roleId));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadPoliciesByUserId(int $userId): array
    {
        return $this->storage->readAtOnce(function () use ($userId): array {
            $groupIds = $this->fetchUserGroups($userId);
            $groupIds[] = $userId;

            return $this->loadRolesForContentObjects($groupIds);
        });
    }

    public function updateRole(RoleUpdateStruct $role): void
    {
        $this->storage->update(self::ROLE_TABLE, ['id' => $role->id], ['name' => $role->identifier]);
    }

    public function deleteRole(
        int $roleId,
        int $status = Role::STATUS_DEFINED
    ): void {
        if ($status !== Role::STATUS_DRAFT) {
            $this->storage->delete(self::USER_ROLE_TABLE, ['role_id' => $roleId]);
        }
        $this->storage->delete(self::ROLE_TABLE, ['id' => $roleId] + $this->getStatusFilter($status));
    }

    public function publishRoleDraft(
        int $roleDraftId,
        ?int $originalRoleId = null
    ): void {
        // The published role gets the id of the one its draft was made from
        $this->storage->update(
            self::ROLE_TABLE,
            ['id' => $roleDraftId],
            ['version' => Role::STATUS_DEFINED] + ($originalRoleId === null ? [] : ['id' => $originalRoleId])
        );
        $this->storage->update(
            self::POLICY_TABLE,
            ['role_id' => $roleDraftId],
            ['original_id' => 0] + ($originalRoleId === null ? [] : ['role_id' => $originalRoleId])
        );
    }

    public function addPolicy(
        int $roleId,
        Policy $policy
    ): Policy {
        $policy->id = (int)$this->storage->insert(self::POLICY_TABLE, [
            'function_name' => $policy->function,
            'module_name' => $policy->module,
            'original_id' => $policy->originalId ?? 0,
            'role_id' => $roleId,
        ]);
        $policy->roleId = $roleId;

        // The only other value is "*", for which nothing is stored
        if (is_array($policy->limitations)) {
            $this->addPolicyLimitations($policy->id, $policy->limitations);
        }

        return $policy;
    }

    /**
     * @param array<string, string[]> $limitations
     */
    public function addPolicyLimitations(
        int $policyId,
        array $limitations
    ): void {
        foreach ($limitations as $identifier => $values) {
            $limitationId = $this->storage->insert(
                self::POLICY_LIMITATION_TABLE,
                ['identifier' => $identifier, 'policy_id' => $policyId]
            );
            foreach ($values as $value) {
                $this->storage->insert(
                    self::POLICY_LIMITATION_VALUE_TABLE,
                    ['value' => $value, 'limitation_id' => $limitationId]
                );
            }
        }
    }

    public function removePolicy(int $policyId): void
    {
        $this->removePolicyLimitations($policyId);
        $this->storage->delete(self::POLICY_TABLE, ['id' => $policyId]);
    }

    public function removePolicyLimitations(int $policyId): void
    {
        if ($this->storage->count(self::POLICY_TABLE, ['id' => $policyId]) === 0) {
            return;
        }

        $limitationIds = $this->storage->findColumn(self::POLICY_LIMITATION_TABLE, 'id', ['policy_id' => $policyId]);
        $this->storage->delete(self::POLICY_LIMITATION_VALUE_TABLE, ['limitation_id' => ['in' => $limitationIds]]);
        $this->storage->delete(self::POLICY_LIMITATION_TABLE, ['policy_id' => $policyId]);
    }

    private function insertRole(
        string $identifier,
        int $version
    ): int {
        return (int)$this->storage->insert(
            self::ROLE_TABLE,
            ['is_new' => 0, 'name' => $identifier, 'value' => 0, 'version' => $version]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getStatusFilter(int $status): array
    {
        return $status === Role::STATUS_DEFINED
            ? ['version' => Role::STATUS_DEFINED]
            : ['version' => ['not' => Role::STATUS_DEFINED]];
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array<int, array<string, mixed>>
     */
    private function findAssignments(array $filter): array
    {
        return $this->storage->find(self::USER_ROLE_TABLE, $filter, ['id' => 1]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function findAssignmentsOfPublished(int $roleId): array
    {
        $assignments = $this->findAssignments(['role_id' => $roleId]);
        $published = array_flip($this->storage->findColumn(ContentGateway::CONTENT_ITEM_TABLE, 'id', [
            'id' => ['in' => array_values(array_unique(array_column($assignments, 'contentobject_id')))],
            'status' => ContentInfo::STATUS_PUBLISHED,
        ]));

        return array_values(array_filter(
            $assignments,
            static fn (array $assignment): bool => isset($published[$assignment['contentobject_id']])
        ));
    }

    /**
     * @return int[] content of all locations above the user, and the user
     */
    private function fetchUserGroups(int $userId): array
    {
        $locationIds = [];
        foreach ($this->storage->findColumn(
            LocationGateway::CONTENT_TREE_TABLE,
            'path_string',
            ['contentobject_id' => $userId]
        ) as $path) {
            foreach (array_filter(explode('/', $path)) as $locationId) {
                $locationIds[(int)$locationId] = (int)$locationId;
            }
        }
        $contentIds = $this->storage->findColumn(
            LocationGateway::CONTENT_TREE_TABLE,
            'contentobject_id',
            ['node_id' => ['in' => array_values($locationIds)]]
        );

        // The root location has no content
        return $this->storage->findColumn(
            ContentGateway::CONTENT_ITEM_TABLE,
            'id',
            ['id' => ['in' => array_values(array_unique($contentIds))]]
        );
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array<int, array<string, mixed>>
     */
    private function findRolesWithPolicies(array $filter): array
    {
        return $this->storage->readAtOnce(function () use ($filter): array {
            $roles = $this->storage->find(self::ROLE_TABLE, $filter, ['id' => 1]);
            $policies = $this->loadPolicies($roles);
            $rows = [];
            foreach ($roles as $role) {
                array_push($rows, ...$this->getRoleRows($role, $policies));
            }

            return $rows;
        });
    }

    /**
     * @param int[] $contentIds
     *
     * @return array<int, array<string, mixed>>
     */
    private function findRolesOfContent(
        array $contentIds,
        int $status
    ): array {
        $roleIds = $this->storage->findColumn(
            self::USER_ROLE_TABLE,
            'role_id',
            ['contentobject_id' => ['in' => $contentIds]]
        );
        $key = $status === Role::STATUS_DEFINED ? 'id' : 'version';
        $roles = $this->storage->find(self::ROLE_TABLE, [$key => ['in' => array_values(array_unique($roleIds))]]);
        $policies = $this->loadPolicies($roles);

        $assignees = [];
        foreach ($this->storage->find(
            self::USER_ROLE_TABLE,
            ['role_id' => ['in' => array_column($roles, 'id')]],
            ['id' => 1]
        ) as $assignment) {
            $assignees[$assignment['role_id']][] = $assignment['contentobject_id'];
        }

        $rolesByKey = [];
        foreach ($roles as $role) {
            $rolesByKey[(int)$role[$key]][] = $role;
        }

        // Every assignment that leads to a role gives all rows of that role, for each of its assignees
        $rows = [];
        foreach ($roleIds as $roleId) {
            foreach ($rolesByKey[$roleId] ?? [null] as $role) {
                foreach ($assignees[$role['id'] ?? 0] ?? [null] as $contentId) {
                    foreach ($this->getRoleRows($role, $policies) as $row) {
                        $rows[] = ['ibexa_user_role_contentobject_id' => $contentId] + $row;
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * One row for each value of a limitation, and one for a policy without any. Called within
     * Storage::readAtOnce(), because a policy and its limitations belong together.
     *
     * @param array<int, array<string, mixed>> $roles
     *
     * @return array<int, array<int, array<string, mixed>>> rows by role
     */
    private function loadPolicies(array $roles): array
    {
        $policies = $this->storage->find(
            self::POLICY_TABLE,
            ['role_id' => ['in' => array_column($roles, 'id')]],
            ['id' => 1]
        );
        $limitations = $this->storage->find(
            self::POLICY_LIMITATION_TABLE,
            ['policy_id' => ['in' => array_column($policies, 'id')]],
            ['identifier' => 1, 'id' => 1]
        );
        $values = [];
        foreach ($this->storage->find(
            self::POLICY_LIMITATION_VALUE_TABLE,
            ['limitation_id' => ['in' => array_column($limitations, 'id')]],
            ['value' => 1, 'id' => 1]
        ) as $value) {
            $values[$value['limitation_id']][] = $value['value'];
        }

        $limitationRows = [];
        foreach ($limitations as $limitation) {
            foreach ($values[$limitation['id']] ?? [null] as $value) {
                $limitationRows[$limitation['policy_id']][] = [
                    'ibexa_policy_limitation_identifier' => $limitation['identifier'],
                    'ibexa_policy_limitation_value_value' => $value,
                ];
            }
        }

        $rows = [];
        foreach ($policies as $policy) {
            foreach ($limitationRows[$policy['id']] ?? [[]] as $limitationRow) {
                $rows[$policy['role_id']][] = $limitationRow + [
                    'ibexa_policy_id' => $policy['id'],
                    'ibexa_policy_function_name' => $policy['function_name'],
                    'ibexa_policy_module_name' => $policy['module_name'],
                    'ibexa_policy_original_id' => $policy['original_id'],
                    'ibexa_policy_limitation_identifier' => null,
                    'ibexa_policy_limitation_value_value' => null,
                ];
            }
        }

        return $rows;
    }

    /**
     * @param array<string, mixed>|null $role null for an assignment to a role that is gone
     * @param array<int, array<int, array<string, mixed>>> $policies
     *
     * @return array<int, array<string, mixed>>
     */
    private function getRoleRows(
        ?array $role,
        array $policies
    ): array {
        $columns = [
            'ibexa_role_id' => $role['id'] ?? null,
            'ibexa_role_name' => $role['name'] ?? null,
            'ibexa_role_version' => $role['version'] ?? null,
        ];
        $withoutPolicy = [
            'ibexa_policy_id' => null,
            'ibexa_policy_function_name' => null,
            'ibexa_policy_module_name' => null,
            'ibexa_policy_original_id' => null,
            'ibexa_policy_limitation_identifier' => null,
            'ibexa_policy_limitation_value_value' => null,
        ];

        return array_map(
            static fn (array $policy): array => $columns + $policy,
            $policies[$role['id'] ?? 0] ?? [$withoutPolicy]
        );
    }
}
