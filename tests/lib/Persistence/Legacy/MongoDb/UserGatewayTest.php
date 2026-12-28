<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\User;
use Ibexa\Contracts\Core\Persistence\User\UserTokenUpdateStruct;
use Ibexa\Core\Persistence\Legacy\User\Gateway;
use Ibexa\Core\Persistence\Legacy\User\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\User\Gateway\MongoDb;
use Ibexa\Core\Persistence\Legacy\User\Role\Gateway as RoleGateway;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class UserGatewayTest extends BaseGatewayComparisonTestCase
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
            [Gateway::USER_TABLE, Gateway::USER_ACCOUNTKEY_TABLE, RoleGateway::USER_ROLE_TABLE]
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'load' => [static fn (Gateway $g): array => [$g->load(14), $g->load(4711)]];
        yield 'load by login' => [static fn (Gateway $g): array => [
            $g->loadByLogin('admin'),
            $g->loadByLogin('ADMIN'),
            $g->loadByLogin('adm'),
            $g->loadByLogin('.*'),
        ]];
        yield 'load by email' => [static function (Gateway $g): array {
            return [$g->loadByEmail($g->load(14)[0]['email']), $g->loadByEmail('nobody@example.com')];
        }];
        yield 'password' => [static function (Gateway $g): void {
            $user = new User();
            $user->id = 14;
            $user->passwordHash = 'hash';
            $user->hashAlgorithm = 7;
            $user->passwordUpdatedAt = 1700000000;
            $g->updateUserPassword($user);
        }];
        yield 'token' => [static function (Gateway $g): array {
            $g->updateUserToken(self::getToken('first', 2000000000));
            $g->updateUserToken(self::getToken('second', 2000000000));

            return [$g->loadUserByToken('first'), $g->loadUserByToken('second')];
        }];
        yield 'token that is too old' => [static function (Gateway $g): array {
            $g->updateUserToken(self::getToken('first', 1000000000));

            return $g->loadUserByToken('first');
        }];
        yield 'token used up' => [static function (Gateway $g): array {
            $g->updateUserToken(self::getToken('first', 2000000000));
            $g->expireUserToken('first');

            return $g->loadUserByToken('first');
        }];
        yield 'roles' => [static function (Gateway $g): void {
            $g->assignRole(14, 3, ['Subtree' => ['/1/2/', '/1/5/'], 'Section' => [1]]);
            $g->assignRole(14, 1, ['' => ['']]);
            $g->removeRole(14, 1);
            $g->removeRoleAssignmentById(25);
        }];
    }

    private static function getToken(
        string $hash,
        int $time
    ): UserTokenUpdateStruct {
        $struct = new UserTokenUpdateStruct();
        $struct->userId = 14;
        $struct->hashKey = $hash;
        $struct->time = $time;

        return $struct;
    }
}
