<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\Cache;

use Ibexa\Contracts\Core\Repository\TrashService;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Location;
use Ibexa\Core\Persistence\Cache\Identifier\CacheIdentifierGeneratorInterface;
use Ibexa\Core\Persistence\Cache\Identifier\CacheIdentifierSanitizer;
use Ibexa\Core\Persistence\Cache\LocationPathConverter;
use Ibexa\Core\Persistence\Cache\PersistenceLogger;
use Ibexa\Core\Persistence\Cache\TrashHandler;
use Ibexa\Core\Persistence\Legacy\Handler as LegacyHandler;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;

/**
 * Emptying the trash clears the cache of everything that was in it and of what pointed to it.
 */
#[CoversClass(TrashHandler::class)]
final class EmptyTrashTest extends RepositoryTestCase
{
    public function testCacheOfAllItemsAndOfContentThatPointedToThemIsCleared(): void
    {
        $parent = $this->createFolder(['eng-GB' => 'Parent']);
        $child = $this->createFolder(['eng-GB' => 'Child'], $this->getLocation($parent)->id);
        $alone = $this->createFolder(['eng-GB' => 'Alone']);
        $twoPlaces = $this->createFolder(['eng-GB' => 'In two places']);
        $locationService = $this->getIbexaTestCore()->getLocationService();
        $secondLocation = $locationService->createLocation(
            $twoPlaces->contentInfo,
            $locationService->newLocationCreateStruct($this->getLocation($this->createFolder(['eng-GB' => 'Other']))->id)
        );
        $pointsToChild = $this->createFolderThatPointsTo($child);
        $pointsToAlone = $this->createFolderThatPointsTo($alone);
        $pointsToTwoPlaces = $this->createFolderThatPointsTo($twoPlaces);

        $trashService = $this->getIbexaTestCore()->getServiceByClassName(TrashService::class);
        $locations = [$this->getLocation($parent), $this->getLocation($child), $this->getLocation($alone), $secondLocation];
        // the child goes with its parent
        $trashService->trash($locations[0]);
        $trashService->trash($locations[2]);
        $trashService->trash($locations[3]);

        $expectedTags = $this->findTagsBeforeTheTrashIsEmptied();
        foreach ($locations as $location) {
            self::assertContains('lp-' . $location->id, $expectedTags);
        }
        foreach ([$parent, $child, $alone, $twoPlaces, $pointsToChild, $pointsToAlone, $pointsToTwoPlaces] as $content) {
            self::assertContains('c-' . $content->id, $expectedTags);
        }

        self::assertSame($expectedTags, $this->emptyTrash());
        self::assertSame([], $this->findTagsBeforeTheTrashIsEmptied());
    }

    /**
     * Reads what is in the trash and what points to it while all of it is still there.
     *
     * @return string[]
     */
    private function findTagsBeforeTheTrashIsEmptied(): array
    {
        $handler = $this->getLegacyHandler();
        $tags = [];
        foreach ($handler->trashHandler()->findTrashItems() as $item) {
            $tags[] = 'lp-' . $item->id;
            $tags[] = 'c-' . $item->contentId;
            foreach ($handler->contentHandler()->loadReverseRelations($item->contentId) as $relation) {
                $tags[] = 'c-' . $relation->sourceContentId;
            }
        }

        return $this->sort($tags);
    }

    /**
     * @return string[] the tags of the cache entries that were cleared
     */
    private function emptyTrash(): array
    {
        $tags = [];
        $cache = $this->createMock(TagAwareAdapterInterface::class);
        $cache->method('invalidateTags')->willReturnCallback(static function (array $cleared) use (&$tags): bool {
            $tags = array_merge($tags, $cleared);

            return true;
        });
        $identifierGenerator = self::getContainer()->get(CacheIdentifierGeneratorInterface::class);
        self::assertInstanceOf(CacheIdentifierGeneratorInterface::class, $identifierGenerator);

        (new TrashHandler(
            $cache,
            $this->getLegacyHandler(),
            $this->createMock(PersistenceLogger::class),
            $identifierGenerator,
            new CacheIdentifierSanitizer(),
            new LocationPathConverter()
        ))->emptyTrash();

        return $this->sort($tags);
    }

    private function getLegacyHandler(): LegacyHandler
    {
        $handler = self::getContainer()->get(LegacyHandler::class);
        self::assertInstanceOf(LegacyHandler::class, $handler);

        return $handler;
    }

    private function createFolderThatPointsTo(Content $destination): Content
    {
        $contentService = $this->getIbexaTestCore()->getContentService();
        $draft = $this->createFolderDraft(['eng-GB' => 'Points to ' . $destination->id]);
        $contentService->addRelation($draft->getVersionInfo(), $destination->contentInfo);

        return $contentService->publishVersion($draft->getVersionInfo());
    }

    private function getLocation(Content $content): Location
    {
        $location = $content->contentInfo->getMainLocation();
        self::assertNotNull($location);

        return $location;
    }

    /**
     * @param string[] $tags
     *
     * @return string[]
     */
    private function sort(array $tags): array
    {
        $tags = array_values(array_unique($tags));
        sort($tags);

        return $tags;
    }
}
