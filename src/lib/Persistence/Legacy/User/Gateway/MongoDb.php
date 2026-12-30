<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\User\Gateway;

use Ibexa\Contracts\Core\Persistence\User;
use Ibexa\Contracts\Core\Persistence\User\Handler;
use Ibexa\Contracts\Core\Persistence\User\UserTokenUpdateStruct;
use Ibexa\Core\FieldType\User\UserStorage\Gateway\DoctrineStorage;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\User\Gateway;
use Ibexa\Core\Persistence\Legacy\User\Role\Gateway as RoleGateway;

/**
 * @internal Gateway implementation is considered internal. Use Persistence User Handler instead.
 *
 * @see Handler
 */
final class MongoDb extends Gateway
{
    private const array COLUMNS = [
        'contentobject_id', 'login', 'email', 'password_hash', 'password_hash_type', 'password_updated_at',
    ];

    public function __construct(private readonly Storage $storage) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function load(int $userId): array
    {
        return $this->findUsers(['contentobject_id' => $userId]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadByLogin(string $login): array
    {
        return $this->findUsers(['login' => ['sameText' => $login]]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadByEmail(string $email): array
    {
        return $this->findUsers(['email' => ['sameText' => $email]]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadUserByToken(string $hash): array
    {
        return $this->storage->readAtOnce(fn (): array => $this->findUsers([
            'contentobject_id' => ['in' => $this->storage->findColumn(
                self::USER_ACCOUNTKEY_TABLE,
                'user_id',
                ['hash_key' => $hash, 'time' => ['gte' => time()]]
            )],
        ]));
    }

    public function updateUserPassword(User $user): void
    {
        $this->storage->update(self::USER_TABLE, ['contentobject_id' => $user->id], [
            'password_hash' => $user->passwordHash,
            'password_hash_type' => $user->hashAlgorithm,
            'password_updated_at' => $user->passwordUpdatedAt,
        ]);
    }

    public function updateUserToken(UserTokenUpdateStruct $userTokenUpdateStruct): void
    {
        $key = ['user_id' => $userTokenUpdateStruct->userId];
        $values = ['hash_key' => $userTokenUpdateStruct->hashKey, 'time' => $userTokenUpdateStruct->time];
        if ($this->storage->count(self::USER_ACCOUNTKEY_TABLE, $key) === 0) {
            $this->storage->insert(self::USER_ACCOUNTKEY_TABLE, $key + $values);
        } else {
            $this->storage->update(self::USER_ACCOUNTKEY_TABLE, $key, $values);
        }
    }

    public function expireUserToken(string $hash): void
    {
        $this->storage->update(self::USER_ACCOUNTKEY_TABLE, ['hash_key' => $hash], ['time' => 0]);
    }

    /**
     * @param array<string, string[]> $limitation
     */
    public function assignRole(
        int $contentId,
        int $roleId,
        array $limitation
    ): void {
        foreach ($limitation as $identifier => $values) {
            foreach ($values as $value) {
                $this->storage->insert(RoleGateway::USER_ROLE_TABLE, [
                    'contentobject_id' => $contentId,
                    'role_id' => $roleId,
                    'limit_identifier' => $identifier,
                    'limit_value' => $value,
                ]);
            }
        }
    }

    public function removeRole(
        int $contentId,
        int $roleId
    ): void {
        $this->storage->delete(
            RoleGateway::USER_ROLE_TABLE,
            ['contentobject_id' => $contentId, 'role_id' => $roleId]
        );
    }

    public function removeRoleAssignmentById(int $roleAssignmentId): void
    {
        $this->storage->delete(RoleGateway::USER_ROLE_TABLE, ['id' => $roleAssignmentId]);
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array<int, array<string, mixed>>
     */
    private function findUsers(array $filter): array
    {
        // An old password must not come with the new word on whether the account is enabled
        [$users, $settings] = $this->storage->readAtOnce(function () use ($filter): array {
            $users = $this->storage->find(self::USER_TABLE, $filter, ['contentobject_id' => 1]);

            return [$users, array_column($this->storage->find(
                DoctrineStorage::USER_SETTING_TABLE,
                ['user_id' => ['in' => array_column($users, 'contentobject_id')]]
            ), null, 'user_id')];
        });

        $columns = array_flip(self::COLUMNS);

        return array_map(static function (array $user) use ($settings, $columns): array {
            $setting = $settings[$user['contentobject_id']] ?? null;

            return array_intersect_key($user, $columns) + [
                'is_enabled' => $setting['is_enabled'] ?? null,
                'max_login' => $setting['max_login'] ?? null,
            ];
        }, $users);
    }
}
