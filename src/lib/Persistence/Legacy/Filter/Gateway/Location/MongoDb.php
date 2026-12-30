<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Filter\Gateway\Location;

use Ibexa\Contracts\Core\Persistence\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Contracts\Core\Repository\Values\Filter\FilteringCriterion;
use Ibexa\Contracts\Core\Repository\Values\Filter\FilteringSortClause;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Filter\Gateway\Content\Doctrine\DoctrineGateway;
use Ibexa\Core\Persistence\Legacy\Filter\Gateway\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Finder;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Target;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * @internal
 */
final class MongoDb implements Gateway
{
    private const array LOCATION_COLUMNS = [
        'node_id',
        'priority',
        'is_hidden',
        'is_invisible',
        'remote_id',
        'contentobject_id',
        'parent_node_id',
        'path_identification_string',
        'path_string',
        'depth',
        'sort_field',
        'sort_order',
    ];

    public function __construct(
        private readonly Storage $storage,
        private readonly Finder $finder
    ) {}

    public function count(
        FilteringCriterion $criterion,
        ?int $limit = null
    ): int {
        if ($limit !== null && $limit <= 0) {
            throw new InvalidArgumentException('$limit', 'Limit must be greater than 0');
        }
        $count = $this->finder->count(Target::location(true), $criterion, $this->getCondition());

        return $limit === null ? $count : min($count, $limit);
    }

    /**
     * @return iterable<array<string, mixed>>
     */
    public function find(
        FilteringCriterion $criterion,
        array $sortClauses,
        int $limit,
        int $offset
    ): iterable {
        /** @var array<SortClause&FilteringSortClause> $sortClauses */
        [$locations, $contents] = $this->storage->readAtOnce(function () use (
            $criterion,
            $sortClauses,
            $limit,
            $offset
        ): array {
            $locations = $this->finder->find(
                Target::location(true),
                $criterion,
                $this->getCondition(),
                $sortClauses,
                $offset,
                max($limit, 0),
                [],
                false
            )['rows'];
            $contents = array_column($this->storage->find(
                ContentGateway::CONTENT_ITEM_TABLE,
                ['id' => ['ids' => array_values(array_unique(array_column($locations, 'contentobject_id')))]]
            ), null, 'id');

            return [$locations, $contents];
        });

        foreach ($locations as $location) {
            $content = $contents[$location['contentobject_id']] ?? null;
            if ($content === null) {
                // Deleted after the location was read
                continue;
            }
            $row = [];
            foreach (self::LOCATION_COLUMNS as $column) {
                $row['location_' . $column] = $location[$column];
            }
            foreach (DoctrineGateway::COLUMN_MAP as $alias => $source) {
                [$table, $column] = explode('.', $source);
                if ($table === 'content') {
                    $row[$alias] = $content[$column];
                }
            }
            $row['content_main_location_id'] = $location['main_node_id'];

            yield $row;
        }
    }

    private function getCondition(): Condition
    {
        return new Condition(['status' => ContentInfo::STATUS_PUBLISHED]);
    }
}
