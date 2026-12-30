<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Ibexa\Contracts\Core\Persistence\User;
use Ibexa\Contracts\Core\Persistence\User\UserTokenUpdateStruct;
use Ibexa\Core\Persistence\Legacy\User\Gateway;
use Ibexa\Core\Persistence\Legacy\User\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\User\Gateway\MongoDb;
use Ibexa\Core\Persistence\Legacy\User\Handler;
use Ibexa\Core\Persistence\Legacy\User\Mapper;
use Ibexa\Core\Persistence\Legacy\User\Role\Gateway as RoleGateway;
use Ibexa\Core\Persistence\Legacy\User\Role\LimitationConverter;
use LogicException;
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
     * SQL compares addresses as the database does; on MongoDB they are found in any case, as in Exponential.
     */
    public function testAddressIsFoundInAnyCase(): void
    {
        $gateway = new MongoDb($this->storage);
        $user = $gateway->load(14);

        self::assertSame($user, $gateway->loadByEmail(strtoupper($user[0]['email'])));
    }

    /**
     * Exponential on MongoDB, PostgreSQL and SQLite accepts both logins. Neither user may get in as the other one.
     */
    public function testLoginsThatDifferInCaseOnlyAreRefused(): void
    {
        $sql = $this->getDatabaseConnection();
        if ($sql->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('MySQL does not store two logins that differ in case only');
        }
        $row = ['login' => 'ADMIN', 'email' => 'other@example.com', 'password_hash' => 'other'];
        $sql->insert(Gateway::USER_TABLE, ['contentobject_id' => 4711] + $row);
        $this->storage->insert(Gateway::USER_TABLE, ['contentobject_id' => 4711] + $row);

        foreach ([new DoctrineDatabase($sql), new MongoDb($this->storage)] as $gateway) {
            $handler = new Handler(
                $gateway,
                self::createStub(RoleGateway::class),
                new Mapper(),
                new LimitationConverter()
            );
            foreach (['admin', 'ADMIN', 'Admin'] as $login) {
                try {
                    $user = $handler->loadByLogin($login);
                    self::fail(sprintf('"%s" gives user %d with %s', $login, $user->id, get_class($gateway)));
                } catch (LogicException $e) {
                    self::assertStringContainsString('more then one user', $e->getMessage());
                }
            }
        }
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
