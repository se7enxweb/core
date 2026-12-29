<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\Bookmark\Bookmark;
use Ibexa\Contracts\Core\Persistence\Content\Location;
use Ibexa\Core\Persistence\Legacy\Bookmark\Gateway;
use Ibexa\Core\Persistence\Legacy\Bookmark\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\Bookmark\Gateway\MongoDb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class BookmarkGatewayTest extends BaseGatewayComparisonTestCase
{
    /**
     * @param callable(DoctrineDatabase|MongoDb): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testSameAsSql(callable $call): void
    {
        $sql = new DoctrineDatabase($this->getDatabaseConnection());
        $mongoDb = new MongoDb($this->storage);

        $this->assertSameBehavior(
            static fn (): mixed => $call($sql),
            static fn (): mixed => $call($mongoDb),
            [DoctrineDatabase::TABLE_BOOKMARKS]
        );
    }

    /**
     * @return iterable<string, array{callable(DoctrineDatabase|MongoDb): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'read' => [static function (DoctrineDatabase | MongoDb $g): array {
            $ids = self::insertBookmarks($g);

            // Exponential keeps folders and an order of its own in the same rows
            $withoutFolders = static fn (array $rows): array => array_map(
                static fn (array $row): array => array_diff_key($row, ['folder_id' => 0, 'priority' => 0]),
                $rows
            );

            return [
                $withoutFolders($g->loadBookmarkDataById($ids[0])),
                $withoutFolders($g->loadBookmarkDataById(4711)),
                $withoutFolders($g->loadBookmarkDataByUserIdAndLocationId(14, [2, 5, 43])),
                $g->loadUserIdsByLocation(new Location(['id' => 5])),
            ];
        }];
        yield 'delete' => [static function (Gateway $g): void {
            $g->deleteBookmark(self::insertBookmarks($g)[1]);
        }];
        yield 'swap' => [static function (Gateway $g): void {
            self::insertBookmarks($g);
            $g->locationSwapped(2, 5);
        }];
    }

    /**
     * @return int[]
     */
    private static function insertBookmarks(Gateway $gateway): array
    {
        $ids = [];
        foreach ([[14, 2], [14, 5], [10, 5]] as [$userId, $locationId]) {
            $bookmark = new Bookmark();
            $bookmark->userId = $userId;
            $bookmark->locationId = $locationId;
            $ids[] = $gateway->insertBookmark($bookmark);
        }

        return $ids;
    }
}
