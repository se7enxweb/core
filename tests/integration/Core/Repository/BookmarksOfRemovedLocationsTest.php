<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository;

use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\Location;
use Ibexa\Core\Persistence\Legacy\Bookmark\Gateway\DoctrineDatabase as BookmarkGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway\DoctrineDatabase as LocationGateway;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Bookmarks go with their location, also where the database has no foreign key for that.
 */
#[CoversClass(LocationGateway::class)]
#[Group('integration')]
final class BookmarksOfRemovedLocationsTest extends BaseTestCase
{
    /**
     * @param callable(Repository, Location): void $remove
     */
    #[DataProvider('provideRemovals')]
    public function testBookmarksAreRemoved(callable $remove): void
    {
        $repository = $this->getRepository();
        $locationService = $repository->getLocationService();
        $contentService = $repository->getContentService();
        $kept = $locationService->loadLocation(
            (int)$this->createFolder(['eng-GB' => 'Kept'], 2)->contentInfo->mainLocationId
        );
        // A second location, so that a removed location does not remove the content
        $parent = $locationService->createLocation(
            $contentService->loadContentInfo($this->createFolder(['eng-GB' => 'Parent'], 2)->id),
            $locationService->newLocationCreateStruct($kept->id)
        );
        $child = $locationService->loadLocation(
            (int)$this->createFolder(['eng-GB' => 'Child'], $parent->id)->contentInfo->mainLocationId
        );
        foreach ([$kept, $parent, $child] as $location) {
            $repository->getBookmarkService()->createBookmark($location);
            self::assertSame(1, $this->countBookmarks($location->id));
        }

        $remove($repository, $parent);

        self::assertSame(0, $this->countBookmarks($parent->id));
        self::assertSame(0, $this->countBookmarks($child->id));
        self::assertSame(1, $this->countBookmarks($kept->id));
    }

    /**
     * @return iterable<string, array{callable(Repository, Location): void}>
     */
    public static function provideRemovals(): iterable
    {
        yield 'location with its subtree' => [
            static function (
                Repository $repository,
                Location $location
            ): void {
                $repository->getLocationService()->deleteLocation($location);
            },
        ];
        yield 'content' => [
            static function (
                Repository $repository,
                Location $location
            ): void {
                $repository->getContentService()->deleteContent($location->getContentInfo());
            },
        ];
        yield 'trash' => [
            static function (
                Repository $repository,
                Location $location
            ): void {
                $repository->getTrashService()->trash($location);
            },
        ];
        yield 'trash, last location of its content' => [
            static function (
                Repository $repository,
                Location $location
            ): void {
                $locationService = $repository->getLocationService();
                $locationService->deleteLocation(
                    $locationService->loadLocation((int)$location->getContentInfo()->mainLocationId)
                );
                $repository->getTrashService()->trash($locationService->loadLocation($location->id));
            },
        ];
    }

    public function testBookmarksOfARemovedUserAreRemoved(): void
    {
        $repository = $this->getRepository();
        $user = $this->createUserVersion1();
        $location = $repository->getLocationService()->loadLocation((int)$user->contentInfo->mainLocationId);
        $repository->getBookmarkService()->createBookmark($location);
        self::assertSame(1, $this->countBookmarks($location->id));

        $repository->getUserService()->deleteUser($user);

        self::assertSame(0, $this->countBookmarks($location->id));
    }

    private function countBookmarks(int $locationId): int
    {
        return (int)$this->getRawDatabaseConnection()->fetchOne(
            sprintf('SELECT COUNT(*) FROM %s WHERE node_id = ?', BookmarkGateway::TABLE_BOOKMARKS),
            [$locationId]
        );
    }
}
