<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\Content\Location;
use Ibexa\Contracts\Core\Persistence\Content\Location\CreateStruct;
use Ibexa\Contracts\Core\Persistence\Content\Location\UpdateStruct;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway\MongoDb;
use Ibexa\Core\Persistence\Legacy\Filter\Query\LimitedCountQueryBuilder;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Finder;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriteriaConverter;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\SortClauseConverter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class LocationGatewayTest extends BaseGatewayComparisonTestCase
{
    protected function insertFixtures(): void
    {
        parent::insertFixtures();
        $this->insertDatabaseFixture(__DIR__ . '/../Content/Location/Gateway/_fixtures/full_example_tree.php');
    }

    /**
     * @param callable(Gateway): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testSameAsSql(callable $call): void
    {
        $sql = new DoctrineDatabase(
            $this->getDatabaseConnection(),
            $this->getLanguageMaskGenerator(),
            new CriteriaConverter([]),
            new SortClauseConverter([]),
            new LimitedCountQueryBuilder($this->getDatabaseConnection())
        );
        $mongoDb = new MongoDb(
            $this->storage,
            $this->getLanguageMaskGenerator(),
            new Finder($this->storage, new Search\CriteriaConverter([]), new Search\SortClauseConverter([]))
        );

        $this->assertSameBehavior(
            static fn (): mixed => $call($sql),
            static fn (): mixed => $call($mongoDb),
            [
                Gateway::CONTENT_TREE_TABLE,
                Gateway::TRASH_TABLE,
                DoctrineDatabase::NODE_ASSIGNMENT_TABLE,
                ContentGateway::CONTENT_ITEM_TABLE,
            ]
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'load' => [static fn (Gateway $g): array => $g->getBasicNodeData(77)];
        yield 'load, not there' => [static fn (Gateway $g): array => $g->getBasicNodeData(1337)];
        yield 'load the root in a language' => [static fn (Gateway $g): array => $g->getBasicNodeData(1, ['eng-US'])];
        yield 'load in a language' => [static fn (Gateway $g): array => $g->getBasicNodeData(77, ['eng-US'])];
        yield 'load in an unknown language' => [static fn (Gateway $g): array => $g->getBasicNodeData(77, ['xxx-XX'])];
        yield 'load by remote id' => [
            static fn (Gateway $g): array => $g->getBasicNodeDataByRemoteId('dbc2f3c8716c12f32c379dbf0b1cb133'),
        ];
        yield 'load by remote id, not there' => [
            static fn (Gateway $g): array => $g->getBasicNodeDataByRemoteId('nothing'),
        ];
        yield 'load list' => [static fn (Gateway $g): iterable => $g->getNodeDataList([77, 78, 1337])];
        yield 'locations of content' => [static fn (Gateway $g): array => $g->loadLocationDataByContent(75)];
        yield 'locations of content in a subtree' => [
            static fn (Gateway $g): array => [
                $g->loadLocationDataByContent(75, 3),
                $g->loadLocationDataByContent(75, 2),
                $g->loadLocationDataByContent(75, 77),
            ],
        ];
        yield 'subtree' => [static fn (Gateway $g): string => self::toText($g->getSubtreeContent(107))];
        yield 'subtree, not there' => [static fn (Gateway $g): array => $g->getSubtreeContent(1337)];
        yield 'content of a subtree' => [
            static fn (Gateway $g): string => json_encode($g->getSubtreeNodeIdToContentIdMap(190), JSON_THROW_ON_ERROR),
        ];
        yield 'size of a subtree' => [
            static fn (Gateway $g): string => $g->getSubtreeSize('/1/2/') . ' ' . $g->getSubtreeSize('/1/2/77/')
                . ' ' . $g->getSubtreeSize('/1/2/', 10) . ' ' . $g->getSubtreeSize('/1/2/1337/'),
        ];
        yield 'size of a subtree with a limit of nothing' => [
            static fn (Gateway $g): int => $g->getSubtreeSize('/1/2/', 0),
        ];
        yield 'children' => [static fn (Gateway $g): array => $g->getChildren(213)];
        yield 'count' => [
            static fn (Gateway $g): string => $g->countAllLocations() . ' ' . $g->countLocationsByContentId(75),
        ];
        yield 'all locations' => [
            static fn (Gateway $g): string => self::toText($g->loadAllLocationsData(0, 100))
                . self::toText($g->loadAllLocationsData(100, 100)),
        ];
        yield 'drafts' => [static function (Gateway $g): array {
            $g->createNodeAssignment(self::getCreateStruct(), 77, Gateway::NODE_ASSIGNMENT_OP_CODE_CREATE);
            $g->createNodeAssignment(self::getCreateStruct(), 78);

            return [
                $g->loadParentLocationsDataForDraftContent(68),
                $g->loadParentLocationsDataForDraftContent(4),
                $g->getSubtreeChildrenDraftContentIds(77),
                $g->getSubtreeChildrenDraftContentIds(2),
            ];
        }];
        yield 'move' => [static function (Gateway $g): void {
            self::move($g, 69, 77);
        }];
        yield 'move to the root' => [static function (Gateway $g): void {
            self::move($g, 78, 1);
        }];
        yield 'move below something hidden' => [static function (Gateway $g): void {
            $g->hideSubtree('/1/2/77/');
            self::move($g, 69, 77);
        }];
        yield 'move something hidden' => [static function (Gateway $g): void {
            $g->hideSubtree('/1/2/69/');
            self::move($g, 69, 77);
        }];
        yield 'move out of something hidden' => [static function (Gateway $g): void {
            $g->hideSubtree('/1/2/69/');
            self::move($g, 70, 77);
        }];
        yield 'hide' => [static function (Gateway $g): void {
            $g->hideSubtree('/1/2/69/');
        }];
        yield 'hide and show' => [static function (Gateway $g): void {
            $g->hideSubtree('/1/2/69/');
            $g->unHideSubtree('/1/2/69/');
        }];
        yield 'show below something hidden' => [static function (Gateway $g): void {
            $g->hideSubtree('/1/2/69/');
            $g->hideSubtree('/1/2/69/70/');
            $g->unHideSubtree('/1/2/69/70/');
        }];
        yield 'show with hidden parts' => [static function (Gateway $g): void {
            $g->hideSubtree('/1/2/69/');
            $g->hideSubtree('/1/2/69/70/');
            $g->unHideSubtree('/1/2/69/');
        }];
        yield 'swap' => [static fn (Gateway $g): bool => $g->swap(70, 78)];
        yield 'swap, not there' => [static fn (Gateway $g): bool => $g->swap(70, 1337)];
        yield 'create' => [static function (Gateway $g): string {
            $first = $g->create(self::getCreateStruct(), $g->getBasicNodeData(77));
            $struct = self::getCreateStruct();
            $struct->mainLocationId = $first->id;
            $struct->remoteId = 'another';
            $struct->hidden = true;
            $struct->invisible = true;

            return var_export([$first, $g->create($struct, $g->getBasicNodeData(78))], true);
        }];
        yield 'assignments' => [static function (Gateway $g): void {
            $g->createNodeAssignment(self::getCreateStruct(), 77);
            $g->updateNodeAssignment(68, 77, 78, Gateway::NODE_ASSIGNMENT_OP_CODE_MOVE);
            $g->deleteNodeAssignment(10, 2);
            $g->deleteNodeAssignment(4);
        }];
        yield 'locations from assignments' => [static function (Gateway $g): void {
            $g->hideSubtree('/1/2/77/78/');
            $g->createNodeAssignment(self::getCreateStruct(), 69, Gateway::NODE_ASSIGNMENT_OP_CODE_CREATE);
            $struct = self::getCreateStruct();
            $struct->mainLocationId = 42;
            $struct->remoteId = 'another';
            $g->createNodeAssignment($struct, 78, Gateway::NODE_ASSIGNMENT_OP_CODE_CREATE);
            $g->createLocationsFromNodeAssignments(68, 3);
            $g->createLocationsFromNodeAssignments(4711, 1);
        }];
        yield 'version of the locations' => [static function (Gateway $g): void {
            $g->updateLocationsContentVersionNo(75, 9);
        }];
        yield 'update' => [static function (Gateway $g): void {
            $struct = new UpdateStruct();
            $struct->priority = 23;
            $struct->remoteId = 'someNewHash';
            $struct->sortField = Location::SORT_FIELD_CLASS_NAME;
            $struct->sortOrder = Location::SORT_ORDER_DESC;
            $g->update($struct, 13);
        }];
        yield 'text of the path' => [static function (Gateway $g): void {
            $g->updatePathIdentificationString(77, 2, 'new_solution');
            $g->updatePathIdentificationString(78, 77, 'software');
        }];
        yield 'remove' => [static function (Gateway $g): void {
            $g->removeLocation(13);
        }];
        yield 'another main location' => [static function (Gateway $g): array {
            $second = $g->create(self::getCreateStruct(), $g->getBasicNodeData(77));
            $third = $g->create(self::getCreateStruct(), $g->getBasicNodeData(78));
            $g->createNodeAssignment(self::getCreateStruct(), 77);
            $g->createNodeAssignment(self::getCreateStruct(), 78);
            $g->changeMainLocation(68, $third->id, 3, 78);

            return [$g->getFallbackMainNodeData(68, $second->id), $g->getFallbackMainNodeData(4711, 1)];
        }];
        yield 'trash' => [static function (Gateway $g): string {
            $g->trashLocation(71);
            $g->trashLocation(70);

            return self::toText($g->listTrashed(0, null)) . self::toText([$g->loadTrashByLocation(71)])
                . $g->countTrashed() . self::toText($g->loadLocationDataByTrashContent(68, 70));
        }];
        yield 'trash, not there' => [static fn (Gateway $g): array => $g->loadTrashByLocation(71)];
        yield 'back from the trash' => [static function (Gateway $g): string {
            $g->trashLocation(71);
            $g->trashLocation(73);

            return var_export([$g->untrashLocation(71), $g->untrashLocation(73, 77)], true);
        }];
        yield 'empty the trash' => [static function (Gateway $g): void {
            $g->trashLocation(71);
            $g->trashLocation(73);
            $g->cleanupTrash();
        }];
        yield 'section' => [
            static fn (Gateway $g): string => var_export([
                $g->setSectionForSubtree('/1/2/69/', 3),
                $g->setSectionForSubtree('/1/2/1337/', 3),
            ], true),
        ];
    }

    private static function move(
        Gateway $gateway,
        int $locationId,
        int $parentId
    ): void {
        $gateway->moveSubtreeNodes($gateway->getBasicNodeData($locationId), $gateway->getBasicNodeData($parentId));
    }

    public function testLargeSubtreesAreRemovedInParts(): void
    {
        $gateway = new MongoDb(
            $this->storage,
            $this->getLanguageMaskGenerator(),
            new Finder($this->storage, new Search\CriteriaConverter([]), new Search\SortClauseConverter([])),
            2
        );
        $size = $gateway->getSubtreeSize('/1/2/');
        self::assertGreaterThan(4, $size);

        $depth = PHP_INT_MAX;
        $removed = 0;
        while (($ids = $gateway->findLocationsToRemoveFirst(2)) !== []) {
            self::assertLessThanOrEqual(2, count($ids));
            foreach ($ids as $id) {
                $location = $gateway->getBasicNodeData($id);
                self::assertLessThanOrEqual($depth, $location['depth']);
                self::assertSame([], $gateway->getChildren($id), 'What is left has to be a complete subtree');
                $depth = $location['depth'];
                $gateway->removeLocation($id);
                ++$removed;
            }
        }

        self::assertGreaterThan(0, $removed);
        self::assertSame($size - $removed, $gateway->getSubtreeSize('/1/2/'));
        self::assertLessThanOrEqual(2, $size - $removed);
        self::assertSame(2, (int)$gateway->getBasicNodeData(2)['node_id']);
    }

    public function testASurroundingTransactionIsNotDivided(): void
    {
        $gateway = new MongoDb(
            $this->storage,
            $this->getLanguageMaskGenerator(),
            new Finder($this->storage, new Search\CriteriaConverter([]), new Search\SortClauseConverter([])),
            2
        );
        $connection = $this->storage->getConnection();

        $connection->beginTransaction();
        self::assertSame([], $gateway->findLocationsToRemoveFirst(2));
        $connection->rollBack();
        self::assertCount(2, $gateway->findLocationsToRemoveFirst(2));
    }

    /**
     * Keeps the order, which the comparison of lists does not look at.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private static function toText(array $rows): string
    {
        return json_encode(array_map(static function (array $row): array {
            // The last two are written by Exponential only, the Platform has no such columns
            unset($row['modified_subnode'], $row['trashed'], $row['trashed_by'], $row['trashed_via']);
            ksort($row);

            return $row;
        }, $rows), JSON_THROW_ON_ERROR);
    }

    private static function getCreateStruct(): CreateStruct
    {
        return new CreateStruct([
            'contentId' => 68,
            'contentVersion' => 3,
            'mainLocationId' => true,
            'priority' => 5,
            'remoteId' => 'some_id',
            'sortField' => 1,
            'sortOrder' => 1,
            'hidden' => false,
            'invisible' => false,
        ]);
    }
}
