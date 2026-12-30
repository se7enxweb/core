<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion\MatchAll;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Filter\Gateway\Location\MongoDb as LocationFilter;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Context;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriteriaConverter;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Finder;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseConverter;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortKey;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Search\Legacy\Content\Location\Gateway\MongoDb as LocationSearch;
use Ibexa\Tests\Core\Persistence\Legacy\MongoDb\BaseGatewayComparisonTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Another program deletes a content item while a search sorts the locations it has found.
 */
#[CoversClass(LocationSearch::class)]
#[CoversClass(LocationFilter::class)]
final class ContentDeletedMeanwhileTest extends BaseGatewayComparisonTestCase
{
    public function testLocationSearchLeavesTheLocationOut(): void
    {
        [$deletedId, $others] = $this->chooseContent();
        $gateway = new LocationSearch(
            $this->storage,
            $this->createFinder($deletedId),
            $this->getLanguageMaskGenerator()
        );

        $rows = $gateway->find(new MatchAll(), 0, 1000, [new SortClause\ContentName()])['rows'];

        self::assertSame($others, $this->sort(array_column($rows, 'node_id')));
        self::assertNotContains(null, array_column($rows, 'language_mask'));
    }

    public function testLocationFilterLeavesTheLocationOut(): void
    {
        [$deletedId, $others] = $this->chooseContent();
        $gateway = new LocationFilter($this->storage, $this->createFinder($deletedId));

        $rows = iterator_to_array($gateway->find(new MatchAll(), [new SortClause\ContentName()], 1000, 0), false);

        self::assertSame($others, $this->sort(array_column($rows, 'location_node_id')));
        self::assertNotContains(null, array_column($rows, 'content_id'));
    }

    /**
     * @return array{int, int[]} the content to delete, and the locations found without it
     */
    private function chooseContent(): array
    {
        $gateway = new LocationSearch(
            $this->storage,
            $this->createFinder(null),
            $this->getLanguageMaskGenerator()
        );
        $rows = $gateway->find(new MatchAll(), 0, 1000, [new SortClause\ContentName()])['rows'];
        self::assertGreaterThan(2, count($rows));
        $deletedId = (int)$rows[1]['contentobject_id'];
        $others = array_filter($rows, static fn (array $row): bool => $row['contentobject_id'] !== $deletedId);

        return [$deletedId, $this->sort(array_column($others, 'node_id'))];
    }

    /**
     * @param int[] $ids
     *
     * @return int[]
     */
    private function sort(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    /**
     * The values to sort by are read after the locations are known and before their contents are.
     */
    private function createFinder(?int $deletedId): Finder
    {
        $handler = new class($this->storage, $deletedId) implements SortClauseHandler {
            public function __construct(
                private readonly Storage $storage,
                private readonly ?int $deletedId
            ) {}

            public function getSortKey(
                SortClause $sortClause,
                Context $context
            ): SortKey {
                return SortKey::values([1], function (array $contentIds): array {
                    if ($this->deletedId !== null) {
                        $this->storage->delete(ContentGateway::CONTENT_ITEM_TABLE, ['id' => $this->deletedId]);
                    }

                    return array_map(static fn (int $id): array => [$id], $contentIds);
                });
            }
        };

        return new Finder($this->storage, new CriteriaConverter([]), new SortClauseConverter([$handler]));
    }
}
