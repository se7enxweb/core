<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Notification\Gateway;

use Ibexa\Contracts\Core\Persistence\Notification\CreateStruct;
use Ibexa\Contracts\Core\Persistence\Notification\Notification;
use Ibexa\Contracts\Core\Persistence\Notification\UpdateStruct;
use Ibexa\Contracts\Core\Repository\Values\Notification\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Notification\Query\CriterionInterface;
use Ibexa\Contracts\Core\Repository\Values\Notification\Query\NotificationQuery;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\Notification\Gateway;

final class MongoDb extends Gateway
{
    private const string TABLE = DoctrineDatabase::TABLE_NOTIFICATION;

    private const array NEWEST_FIRST = ['id' => -1];

    public function __construct(private readonly Storage $storage) {}

    public function insert(CreateStruct $createStruct): int
    {
        return (int)$this->storage->insert(self::TABLE, [
            'is_pending' => $createStruct->isPending,
            'owner_id' => $createStruct->ownerId,
            'created' => $createStruct->created,
            'type' => $createStruct->type,
            'data' => json_encode($createStruct->data),
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getNotificationById(int $notificationId): array
    {
        return $this->storage->find(self::TABLE, ['id' => $notificationId]);
    }

    public function bulkUpdateUserNotifications(
        int $ownerId,
        UpdateStruct $updateStruct,
        bool $pendingOnly = false,
        array $notificationIds = []
    ): array {
        $ids = $this->storage->findColumn(
            self::TABLE,
            'id',
            ['owner_id' => $ownerId]
                + ($pendingOnly ? ['is_pending' => 1] : [])
                + ($notificationIds === [] ? [] : ['id' => ['in' => array_values($notificationIds)]])
        );
        if ($ids !== [] && $updateStruct->isPending !== null) {
            $this->storage->update(self::TABLE, ['id' => ['in' => $ids]], ['is_pending' => $updateStruct->isPending]);
        }

        return $ids;
    }

    public function updateNotification(Notification $notification): void
    {
        if ((int)$notification->id <= 0) {
            throw new InvalidArgumentException('id', 'Cannot update the notification');
        }
        $this->storage->update(
            self::TABLE,
            ['id' => $notification->id],
            ['is_pending' => $notification->isPending]
        );
    }

    public function countUserNotifications(
        int $userId,
        ?NotificationQuery $query = null
    ): int {
        return max(0, $this->storage->count(self::TABLE, $this->getFilter($userId, $query)));
    }

    public function countUserPendingNotifications(int $userId): int
    {
        return $this->storage->count(self::TABLE, ['owner_id' => $userId, 'is_pending' => 1]);
    }

    public function loadUserNotifications(
        int $userId,
        int $offset = 0,
        int $limit = -1
    ): array {
        return $this->storage->find(
            self::TABLE,
            ['owner_id' => $userId],
            self::NEWEST_FIRST,
            $offset,
            max($limit, 0)
        );
    }

    public function findUserNotifications(
        int $userId,
        ?NotificationQuery $query = null
    ): array {
        return $this->storage->find(
            self::TABLE,
            $this->getFilter($userId, $query),
            self::NEWEST_FIRST,
            max($query?->getOffset() ?? 0, 0),
            max($query?->getLimit() ?? 0, 0)
        );
    }

    public function delete(int $notificationId): void
    {
        $this->storage->delete(self::TABLE, ['id' => $notificationId]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getFilter(
        int $userId,
        ?NotificationQuery $query
    ): array {
        return [
            'owner_id' => $userId,
            'and' => array_map($this->getCriterionFilter(...), $query === null ? [] : $query->getCriteria()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getCriterionFilter(CriterionInterface $criterion): array
    {
        if ($criterion instanceof Criterion\Type) {
            return ['type' => $criterion->getValue()];
        }
        if ($criterion instanceof Criterion\Status) {
            return ['is_pending' => ['in' => array_map(intval(...), array_values($criterion->getStatuses()))]];
        }
        if ($criterion instanceof Criterion\DateCreated) {
            $range = array_filter([
                'gte' => $criterion->getFrom()?->getTimestamp(),
                'lte' => $criterion->getTo()?->getTimestamp(),
            ], static fn (?int $time): bool => $time !== null);

            return $range === [] ? [] : ['created' => $range];
        }

        throw new InvalidArgumentException(get_class($criterion), 'This criterion is not known to the MongoDB storage');
    }
}
