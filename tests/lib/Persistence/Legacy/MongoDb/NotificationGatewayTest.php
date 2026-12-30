<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use DateTimeImmutable;
use Ibexa\Contracts\Core\Persistence\Notification\CreateStruct;
use Ibexa\Contracts\Core\Persistence\Notification\Notification;
use Ibexa\Contracts\Core\Persistence\Notification\UpdateStruct;
use Ibexa\Contracts\Core\Repository\Values\Notification\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Notification\Query\NotificationQuery;
use Ibexa\Core\Persistence\Legacy\Notification\Gateway;
use Ibexa\Core\Persistence\Legacy\Notification\Gateway\CriterionHandler;
use Ibexa\Core\Persistence\Legacy\Notification\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\Notification\Gateway\MongoDb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class NotificationGatewayTest extends BaseGatewayComparisonTestCase
{
    /**
     * @param callable(Gateway): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testSameAsSql(callable $call): void
    {
        $sql = new DoctrineDatabase($this->getDatabaseConnection(), [
            new CriterionHandler\TypeCriterionHandler(),
            new CriterionHandler\StatusCriterionHandler(),
            new CriterionHandler\DateCreatedCriterionHandler(),
        ]);
        $mongoDb = new MongoDb($this->storage);

        $this->assertSameBehavior(
            static fn (): mixed => $call($sql),
            static fn (): mixed => $call($mongoDb),
            [DoctrineDatabase::TABLE_NOTIFICATION]
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'write' => [static function (Gateway $g): void {
            [$first, $second, $third] = self::insertNotifications($g);
            $notification = new Notification();
            $notification->id = $first;
            $notification->isPending = false;
            $g->updateNotification($notification);
            $g->delete($second);
            $update = new UpdateStruct();
            $update->isPending = false;
            $g->bulkUpdateUserNotifications(14, $update, true, [$third]);
        }];
        yield 'without an id' => [static function (Gateway $g): void {
            $g->updateNotification(new Notification());
        }];
        yield 'change all' => [static function (Gateway $g): array {
            self::insertNotifications($g);
            $update = new UpdateStruct();
            $update->isPending = true;

            return [
                $g->bulkUpdateUserNotifications(14, $update),
                $g->bulkUpdateUserNotifications(4711, $update),
            ];
        }];
        yield 'read' => [static function (Gateway $g): string {
            $ids = self::insertNotifications($g);

            return json_encode([
                array_column($g->getNotificationById($ids[0]), 'type'),
                array_column($g->loadUserNotifications(14), 'id'),
                array_column($g->loadUserNotifications(14, 1, 1), 'id'),
                [$g->countUserNotifications(14), $g->countUserPendingNotifications(14)],
            ], JSON_THROW_ON_ERROR);
        }];

        $criteria = [
            'nothing' => [],
            'type' => [new Criterion\Type('Review')],
            'pending' => [new Criterion\Status(['1'])],
            'read' => [new Criterion\Status(['0'])],
            'from' => [new Criterion\DateCreated(new DateTimeImmutable('@1700000100'))],
            'until' => [new Criterion\DateCreated(null, new DateTimeImmutable('@1700000100'))],
            'two' => [new Criterion\Type('Review'), new Criterion\Status(['0'])],
        ];
        foreach ($criteria as $name => $list) {
            yield 'find by ' . $name => [static function (Gateway $g) use ($list): string {
                self::insertNotifications($g);

                return json_encode([
                    array_column($g->findUserNotifications(14, new NotificationQuery($list)), 'id'),
                    array_column($g->findUserNotifications(14, new NotificationQuery($list, 1, 1)), 'id'),
                    $g->countUserNotifications(14, new NotificationQuery($list)),
                ], JSON_THROW_ON_ERROR);
            }];
        }
    }

    /**
     * @return int[]
     */
    private static function insertNotifications(Gateway $gateway): array
    {
        $ids = [];
        $notifications = [['Review', true], ['Approve', false], ['Review', true], ['Review', false]];
        foreach ($notifications as $i => [$type, $isPending]) {
            $struct = new CreateStruct();
            $struct->ownerId = 14;
            $struct->type = $type;
            $struct->isPending = $isPending;
            $struct->created = 1700000000 + $i * 100;
            $struct->data = ['number' => $i];
            $ids[] = $gateway->insert($struct);
        }

        return $ids;
    }
}
