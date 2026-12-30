<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Bookmark\Gateway;

use Ibexa\Contracts\Core\Persistence\Bookmark\Bookmark;
use Ibexa\Contracts\Core\Persistence\Content\Location;
use Ibexa\Core\Persistence\Legacy\Bookmark\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

final class MongoDb extends Gateway
{
    private const string TABLE = DoctrineDatabase::TABLE_BOOKMARKS;

    public function __construct(private readonly Storage $storage) {}

    public function insertBookmark(Bookmark $bookmark): int
    {
        return (int)$this->storage->insert(
            self::TABLE,
            ['user_id' => $bookmark->userId, 'node_id' => $bookmark->locationId]
        );
    }

    public function deleteBookmark(int $id): void
    {
        $this->storage->delete(self::TABLE, ['id' => $id]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadBookmarkDataById(int $id): array
    {
        return $this->storage->find(self::TABLE, ['id' => $id]);
    }

    /**
     * @param int[] $locationIds
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadBookmarkDataByUserIdAndLocationId(
        int $userId,
        array $locationIds
    ): array {
        return $this->storage->find(
            self::TABLE,
            ['user_id' => $userId, 'node_id' => ['in' => array_values($locationIds)]],
            ['id' => 1]
        );
    }

    public function loadUserIdsByLocation(Location $location): array
    {
        return $this->storage->findColumn(self::TABLE, 'user_id', ['node_id' => $location->id]);
    }

    public function locationSwapped(
        int $location1Id,
        int $location2Id
    ): void {
        // Read before the first change, else the second one would take everything back. The swap is one transaction
        $ids = [];
        foreach ([$location1Id, $location2Id] as $locationId) {
            $ids[$locationId] = $this->storage->findColumn(self::TABLE, 'id', ['node_id' => $locationId]);
        }
        $this->storage->updateEach(self::TABLE, [
            [['id' => ['in' => $ids[$location1Id]]], ['node_id' => $location2Id]],
            [['id' => ['in' => $ids[$location2Id]]], ['node_id' => $location1Id]],
        ]);
    }
}
