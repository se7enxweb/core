<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\UserPreference\Gateway;

use Ibexa\Contracts\Core\Persistence\UserPreference\UserPreferenceSetStruct;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\UserPreference\Gateway;

final class MongoDb extends Gateway
{
    private const string TABLE = DoctrineDatabase::TABLE_USER_PREFERENCES;

    public function __construct(private readonly Storage $storage) {}

    public function setUserPreference(UserPreferenceSetStruct $userPreference): int
    {
        $key = ['user_id' => $userPreference->userId, 'name' => $userPreference->name];
        $current = $this->storage->findOne(self::TABLE, $key, ['id' => 1]);
        if ($current === null) {
            return (int)$this->storage->insert(self::TABLE, $key + ['value' => $userPreference->value]);
        }
        $this->storage->update(self::TABLE, ['id' => $current['id']], ['value' => $userPreference->value]);

        return $current['id'];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getUserPreferenceByUserIdAndName(
        int $userId,
        string $name
    ): array {
        return $this->storage->find(self::TABLE, ['user_id' => $userId, 'name' => $name], ['id' => 1]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadUserPreferences(
        int $userId,
        int $offset = 0,
        int $limit = -1
    ): array {
        return $this->storage->find(self::TABLE, ['user_id' => $userId], ['id' => 1], $offset, max($limit, 0));
    }

    public function countUserPreferences(int $userId): int
    {
        return $this->storage->count(self::TABLE, ['user_id' => $userId]);
    }
}
