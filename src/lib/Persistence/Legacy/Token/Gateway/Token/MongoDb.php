<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Token\Gateway\Token;

use Ibexa\Core\Base\Exceptions\NotFoundException as NotFound;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\Token\Gateway\Token\Doctrine\DoctrineGateway;
use Ibexa\Core\Persistence\Legacy\Token\Gateway\TokenType\Doctrine\DoctrineGateway as TokenTypeGateway;

/**
 * @internal
 */
final class MongoDb implements Gateway
{
    private const string TABLE = DoctrineGateway::TABLE_NAME;

    public function __construct(private readonly Storage $storage) {}

    public function insert(
        int $typeId,
        string $token,
        ?string $identifier,
        int $ttl
    ): int {
        $now = time();

        return (int)$this->storage->insert(self::TABLE, [
            'type_id' => $typeId,
            'token' => $token,
            'identifier' => $identifier,
            'created' => $now,
            'expires' => $now + $ttl,
            'revoked' => 0,
        ]);
    }

    public function revoke(int $tokenId): void
    {
        $this->storage->update(self::TABLE, ['id' => $tokenId], ['revoked' => 1]);
    }

    public function revokeByIdentifier(
        int $typeId,
        ?string $identifier
    ): void {
        $this->storage->update(self::TABLE, ['type_id' => $typeId, 'identifier' => $identifier], ['revoked' => 1]);
    }

    public function delete(int $tokenId): void
    {
        $this->storage->delete(self::TABLE, ['id' => $tokenId]);
    }

    public function deleteExpired(?int $typeId = null): void
    {
        $this->storage->delete(
            self::TABLE,
            ['expires' => ['lt' => time()]] + ($typeId === null ? [] : ['type_id' => $typeId])
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getToken(
        string $tokenType,
        string $token,
        ?string $identifier = null
    ): array {
        // The ID of a type never changes, and its tokens are deleted with it, so these reads need no readAtOnce()
        $typeIds = $this->storage->findColumn(TokenTypeGateway::TABLE_NAME, 'id', ['identifier' => $tokenType]);

        return $this->storage->findOne(
            self::TABLE,
            ['token' => $token, 'type_id' => ['in' => $typeIds]]
                + ($identifier === null ? [] : ['identifier' => $identifier])
        ) ?? throw new NotFound('token', "token: $token, type: $tokenType, identifier: $identifier");
    }

    /**
     * @return array<string, mixed>
     */
    public function getTokenById(int $tokenId): array
    {
        return $this->storage->findOne(self::TABLE, ['id' => $tokenId])
            ?? throw new NotFound('token', "id: $tokenId");
    }
}
