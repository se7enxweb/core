<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Token\Gateway\TokenType;

use Ibexa\Core\Base\Exceptions\NotFoundException as NotFound;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\Token\Gateway\Token\Doctrine\DoctrineGateway as TokenGateway;
use Ibexa\Core\Persistence\Legacy\Token\Gateway\TokenType\Doctrine\DoctrineGateway;

/**
 * @internal
 */
final class MongoDb implements Gateway
{
    private const string TABLE = DoctrineGateway::TABLE_NAME;

    public function __construct(private readonly Storage $storage) {}

    public function insert(string $identifier): int
    {
        return (int)$this->storage->insert(self::TABLE, ['identifier' => $identifier]);
    }

    public function deleteById(int $typeId): void
    {
        // In SQL, a foreign key does this
        $this->storage->delete(TokenGateway::TABLE_NAME, ['type_id' => $typeId]);
        $this->storage->delete(self::TABLE, ['id' => $typeId]);
    }

    public function deleteByIdentifier(string $identifier): void
    {
        foreach ($this->storage->findColumn(self::TABLE, 'id', ['identifier' => $identifier]) as $typeId) {
            $this->deleteById($typeId);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getTypeById(int $typeId): array
    {
        return $this->storage->findOne(self::TABLE, ['id' => $typeId])
            ?? throw new NotFound('token_type', "id: $typeId");
    }

    /**
     * @return array<string, mixed>
     */
    public function getTypeByIdentifier(string $identifier): array
    {
        return $this->storage->findOne(self::TABLE, ['identifier' => $identifier])
            ?? throw new NotFound('token_type', "identifier: $identifier");
    }
}
