<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Search\Legacy\Content\IndexerGateway;

use DateTimeInterface;
use Generator;
use Ibexa\Contracts\Core\Persistence\Content\ContentInfo;
use Ibexa\Contracts\Core\Search\Content\IndexerGateway;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * @internal
 */
final class MongoDb implements IndexerGateway
{
    /** @var Storage */
    private $storage;

    public function __construct(Storage $storage)
    {
        $this->storage = $storage;
    }

    public function getContentSince(
        DateTimeInterface $since,
        int $iterationCount
    ): Generator {
        // Read at once: what is changed meanwhile moves to the end of this order
        $ids = array_column($this->storage->findColumns(
            ContentGateway::CONTENT_ITEM_TABLE,
            ['id'],
            $this->getFilterForContentSince($since),
            ['modified' => 1]
        ), 'id');

        yield from array_chunk($ids, max(1, $iterationCount));
    }

    public function countContentSince(DateTimeInterface $since): int
    {
        return $this->storage->count(ContentGateway::CONTENT_ITEM_TABLE, $this->getFilterForContentSince($since));
    }

    public function getContentInSubtree(
        string $locationPath,
        int $iterationCount
    ): Generator {
        // Not at one moment: the indexer needs long, and what changes meanwhile is indexed when it is saved
        foreach ($this->walk(
            LocationGateway::CONTENT_TREE_TABLE,
            'contentobject_id',
            ['path_string' => ['prefix' => $locationPath]],
            $iterationCount
        ) as $ids) {
            $published = $this->storage->findColumn(
                ContentGateway::CONTENT_ITEM_TABLE,
                'id',
                ['id' => ['ids' => $ids], 'status' => ContentInfo::STATUS_PUBLISHED]
            );
            if ($published !== []) {
                yield $published;
            }
        }
    }

    public function countContentInSubtree(string $locationPath): int
    {
        $count = 0;
        foreach ($this->getContentInSubtree($locationPath, 2000) as $ids) {
            $count += count($ids);
        }

        return $count;
    }

    public function getAllContent(int $iterationCount): Generator
    {
        return $this->walk(
            ContentGateway::CONTENT_ITEM_TABLE,
            'id',
            ['status' => ContentInfo::STATUS_PUBLISHED],
            $iterationCount
        );
    }

    public function countAllContent(): int
    {
        return $this->storage->count(
            ContentGateway::CONTENT_ITEM_TABLE,
            ['status' => ContentInfo::STATUS_PUBLISHED]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getFilterForContentSince(DateTimeInterface $since): array
    {
        return ['status' => ContentInfo::STATUS_PUBLISHED, 'modified' => ['gte' => $since->getTimestamp()]];
    }

    /**
     * The ids in portions. Each one starts after the last id of the one before, so nothing stays open on the server.
     *
     * @param array<string, mixed> $filter
     *
     * @return Generator<int, int[]>
     */
    private function walk(
        string $table,
        string $column,
        array $filter,
        int $portion
    ): Generator {
        $lastId = 0;
        do {
            $rows = $this->storage->findColumns(
                $table,
                [$column],
                $filter + [$column => ['gt' => $lastId]],
                [$column => 1],
                $portion
            );
            if ($rows === []) {
                return;
            }
            $ids = array_values(array_unique(array_column($rows, $column)));
            $lastId = end($ids);
            yield $ids;
        } while (count($rows) === $portion);
    }
}
