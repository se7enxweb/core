<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Core\Persistence\Legacy\Token\Gateway\Token\Doctrine\DoctrineGateway as SqlTokenGateway;
use Ibexa\Core\Persistence\Legacy\Token\Gateway\Token\Gateway as TokenGateway;
use Ibexa\Core\Persistence\Legacy\Token\Gateway\Token\MongoDb;
use Ibexa\Core\Persistence\Legacy\Token\Gateway\TokenType\Doctrine\DoctrineGateway as SqlTokenTypeGateway;
use Ibexa\Core\Persistence\Legacy\Token\Gateway\TokenType\Gateway as TokenTypeGateway;
use Ibexa\Core\Persistence\Legacy\Token\Gateway\TokenType\MongoDb as TokenTypeMongoDb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class TokenGatewayTest extends BaseGatewayComparisonTestCase
{
    /** Below a minute: the comparison counts such times as the current one, as a second can pass between two calls */
    private const int TTL = 30;

    /**
     * @param callable(TokenTypeGateway, TokenGateway): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testSameAsSql(callable $call): void
    {
        $connection = $this->getDatabaseConnection();
        $types = new SqlTokenTypeGateway($connection);
        $tokens = new SqlTokenGateway($connection);
        $mongoDbTypes = new TokenTypeMongoDb($this->storage);
        $mongoDbTokens = new MongoDb($this->storage);

        $this->assertSameBehavior(
            static fn (): mixed => $call($types, $tokens),
            static fn (): mixed => $call($mongoDbTypes, $mongoDbTokens),
            [SqlTokenTypeGateway::TABLE_NAME, SqlTokenGateway::TABLE_NAME]
        );
    }

    /**
     * SQL has a foreign key for it, which SQLite does not check in the tests.
     */
    public function testTokensGoWithTheirType(): void
    {
        $types = new TokenTypeMongoDb($this->storage);
        $tokens = new MongoDb($this->storage);
        $type = $types->insert('first');
        $tokens->insert($type, 'abc', null, 1000);
        $types->deleteById($type);

        self::assertSame([], $this->storage->find(SqlTokenGateway::TABLE_NAME));
    }

    public function testTimeOfExpiry(): void
    {
        $type = (new TokenTypeMongoDb($this->storage))->insert('first');
        $id = (new MongoDb($this->storage))->insert($type, 'a', null, 1000);
        $token = $this->storage->findOne(SqlTokenGateway::TABLE_NAME, ['id' => $id]);

        self::assertNotNull($token);
        self::assertSame(1000, $token['expires'] - $token['created']);
    }

    /**
     * @return iterable<string, array{callable(TokenTypeGateway, TokenGateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'types' => [static function (
            TokenTypeGateway $types,
            TokenGateway $tokens
        ): array {
            $id = $types->insert('first');
            $types->insert('second');
            $types->deleteByIdentifier('second');

            return [$types->getTypeById($id), $types->getTypeByIdentifier('first')];
        }];
        yield 'type that is gone' => [static function (
            TokenTypeGateway $types,
            TokenGateway $tokens
        ): array {
            $id = $types->insert('first');
            $types->deleteById($id);

            return $types->getTypeById($id);
        }];
        yield 'type that is not there' => [
            static fn (TokenTypeGateway $types, TokenGateway $tokens): array => $types->getTypeByIdentifier('none'),
        ];
        yield 'read' => [static function (
            TokenTypeGateway $types,
            TokenGateway $tokens
        ): array {
            $type = $types->insert('first');
            $id = $tokens->insert($type, 'abc', 'own', self::TTL);
            $tokens->insert($type, 'def', null, self::TTL);

            return [
                $tokens->getToken('first', 'abc'),
                $tokens->getToken('first', 'abc', 'own'),
                $tokens->getToken('first', 'def'),
                $tokens->getTokenById($id),
            ];
        }];
        yield 'of another type' => [static function (
            TokenTypeGateway $types,
            TokenGateway $tokens
        ): array {
            $tokens->insert($types->insert('first'), 'abc', null, self::TTL);
            $types->insert('second');

            return $tokens->getToken('second', 'abc');
        }];
        yield 'not there' => [
            static fn (TokenTypeGateway $types, TokenGateway $tokens): array => $tokens->getTokenById(4711),
        ];
        yield 'revoke and delete' => [static function (
            TokenTypeGateway $types,
            TokenGateway $tokens
        ): void {
            $type = $types->insert('first');
            $other = $types->insert('second');
            $tokens->revoke($tokens->insert($type, 'a', 'one', self::TTL));
            $tokens->insert($type, 'b', 'two', self::TTL);
            $tokens->insert($other, 'b', 'two', self::TTL);
            $tokens->revokeByIdentifier($type, 'two');
            $tokens->delete($tokens->insert($type, 'c', null, self::TTL));
            $tokens->insert($type, 'd', null, -100000);
            $tokens->insert($other, 'd', null, -100000);
            $tokens->deleteExpired($type);
        }];
        yield 'delete what is too old' => [static function (
            TokenTypeGateway $types,
            TokenGateway $tokens
        ): void {
            $type = $types->insert('first');
            $tokens->insert($type, 'a', null, -100000);
            $tokens->insert($type, 'b', null, self::TTL);
            $tokens->deleteExpired();
        }];
    }
}
