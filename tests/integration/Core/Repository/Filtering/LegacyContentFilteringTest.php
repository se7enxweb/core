<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository\Filtering;

use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\ContentType\ContentType;
use Ibexa\Contracts\Core\Repository\Values\Filter\Filter;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\MissingHandlerException;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\Tests\Integration\Core\Repository\Filtering\Fixtures\LegacyLocationSortClause;
use Ibexa\Tests\Integration\Core\Repository\Filtering\Fixtures\LegacyLocationSortQueryBuilder;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;
use PHPUnit\Framework\Attributes\Group;

use function array_map;
use function iterator_to_array;

/**
 * Integration BC check for legacy location sort clauses wired through the container.
 */
#[Group('repository')]
final class LegacyContentFilteringTest extends RepositoryTestCase
{
    /**
     * The two folders are at different depths, and the deeper one is created first, so the
     * expected order comes from the sort clause alone and not from the order of creation.
     * Rows with equal sort values have no defined order (MariaDB and MySQL differ there).
     */
    public function testLegacyLocationSortClause(): void
    {
        if (MongoDbDriver::getUrl($this->getRawDatabaseConnection()) !== null) {
            self::markTestSkipped('The sort clause is written with Doctrine');
        }

        $parentFolder = $this->createFolderWithRemoteId('legacy-parent', 'Legacy Parent');
        $deepFolder = $this->createFolderWithRemoteId(
            'legacy-folder-deep',
            'Legacy Folder Deep',
            (int)$parentFolder->getContentInfo()->getMainLocationId()
        );
        $shallowFolder = $this->createFolderWithRemoteId('legacy-folder-shallow', 'Legacy Folder Shallow');

        $locationIds = [
            (int)$deepFolder->getContentInfo()->getMainLocationId(),
            (int)$shallowFolder->getContentInfo()->getMainLocationId(),
        ];

        self::assertSame(
            ['legacy-folder-shallow', 'legacy-folder-deep'],
            $this->findRemoteIdsSortedByDepth($locationIds, Query::SORT_ASC)
        );
        self::assertSame(
            ['legacy-folder-deep', 'legacy-folder-shallow'],
            $this->findRemoteIdsSortedByDepth($locationIds, Query::SORT_DESC)
        );
    }

    /**
     * MongoDB cannot use a clause written with Doctrine. It has to say so instead of leaving out the order.
     */
    public function testDoctrineSortClauseIsRefusedOnMongoDb(): void
    {
        if (MongoDbDriver::getUrl($this->getRawDatabaseConnection()) === null) {
            self::markTestSkipped('The database is an SQL one');
        }

        $locationIds = [];
        foreach (['legacy-folder-first', 'legacy-folder-second'] as $remoteId) {
            $folder = $this->createFolderWithRemoteId($remoteId, $remoteId);
            $locationIds[] = (int)$folder->getContentInfo()->getMainLocationId();
        }

        try {
            $this->findRemoteIdsSortedByDepth($locationIds, Query::SORT_ASC);
            self::fail('The search answered');
        } catch (MissingHandlerException $e) {
            self::assertStringContainsString(LegacyLocationSortClause::class, $e->getMessage());
            self::assertStringContainsString(LegacyLocationSortQueryBuilder::class, $e->getMessage());
            self::assertStringContainsString(SortClauseHandler::class, $e->getMessage());
        }
    }

    protected static function getKernelClass(): string
    {
        return LegacyTestKernel::class;
    }

    private function createFolderWithRemoteId(
        string $remoteId,
        string $name,
        int $parentLocationId = self::CONTENT_TREE_ROOT_ID
    ): Content {
        $contentService = $this->getIbexaTestCore()->getContentService();
        $contentTypeService = $this->getIbexaTestCore()->getContentTypeService();
        $locationService = $this->getIbexaTestCore()->getLocationService();

        /** @var ContentType $folderType */
        $folderType = $contentTypeService->loadContentTypeByIdentifier('folder');
        $createStruct = $contentService->newContentCreateStruct($folderType, 'eng-US');
        $createStruct->setField('name', $name, 'eng-US');
        $createStruct->remoteId = $remoteId;

        $locationCreateStruct = $locationService->newLocationCreateStruct($parentLocationId);

        $draft = $contentService->createContent(
            $createStruct,
            [$locationCreateStruct]
        );

        return $contentService->publishVersion($draft->versionInfo);
    }

    /**
     * @param int[] $locationIds
     *
     * @return string[]
     */
    private function findRemoteIdsSortedByDepth(
        array $locationIds,
        string $direction
    ): array {
        $filter = (new Filter())
            ->withCriterion(new Criterion\LocationId($locationIds))
            ->andWithCriterion(new Criterion\ContentTypeIdentifier('folder'))
            ->withSortClause(new LegacyLocationSortClause($direction));

        $list = $this->getIbexaTestCore()->getContentService()->find($filter, []);
        self::assertCount(2, $list);

        return array_map(
            static fn ($content): string => $content->getContentInfo()->remoteId,
            iterator_to_array($list)
        );
    }
}
