<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\UrlWildcard;
use Ibexa\Contracts\Core\Persistence\Content\UrlWildcard\Handler;
use Ibexa\Contracts\Core\Repository\Exceptions\NotImplementedException;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard\Query\SortClause;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use RuntimeException;

/**
 * @internal Gateway implementation is considered internal. Use Persistence UrlWildcard Handler instead.
 *
 * @see Handler
 */
final class MongoDb extends Gateway
{
    private const int FORWARD = 1;
    private const int DIRECT = 2;

    private const array SORT_DIRECTIONS = [SortClause::SORT_ASC => 1, SortClause::SORT_DESC => -1];

    public function __construct(private readonly Storage $storage) {}

    public function insertUrlWildcard(UrlWildcard $urlWildcard): int
    {
        return (int)$this->storage->insert(
            self::URL_WILDCARD_TABLE,
            $this->getValues($urlWildcard->sourceUrl, $urlWildcard->destinationUrl, $urlWildcard->forward)
        );
    }

    public function updateUrlWildcard(
        int $id,
        string $sourceUrl,
        string $destinationUrl,
        bool $forward
    ): void {
        $this->storage->update(
            self::URL_WILDCARD_TABLE,
            ['id' => $id],
            $this->getValues($sourceUrl, $destinationUrl, $forward)
        );
    }

    public function deleteUrlWildcard(int $id): void
    {
        $this->storage->delete(self::URL_WILDCARD_TABLE, ['id' => $id]);
    }

    /**
     * @return array<string, mixed>
     */
    public function loadUrlWildcardData(int $id): array
    {
        return $this->storage->findOne(self::URL_WILDCARD_TABLE, ['id' => $id]) ?? [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadUrlWildcardsData(
        int $offset = 0,
        int $limit = -1
    ): array {
        return $this->storage->find(self::URL_WILDCARD_TABLE, [], ['id' => 1], $offset, max($limit, 0));
    }

    /**
     * @param SortClause[] $sortClauses
     */
    public function find(
        Criterion $criterion,
        int $offset,
        int $limit,
        array $sortClauses = [],
        bool $doCount = true
    ): array {
        $filter = $this->getFilter($criterion);
        $count = $doCount ? $this->storage->count(self::URL_WILDCARD_TABLE, $filter) : null;
        if (!$doCount && $limit === 0) {
            throw new RuntimeException('Invalid query. Cannot disable count and request 0 items at the same time');
        }
        if ($limit === 0 || ($count !== null && $count <= $offset)) {
            return ['count' => $count, 'rows' => []];
        }
        if ($limit < 0) {
            throw new InvalidArgumentException('$limit', 'The limit need be higher than 0');
        }

        $order = [];
        foreach ($sortClauses as $sortClause) {
            $order[$sortClause->target] = self::SORT_DIRECTIONS[$sortClause->direction]
                ?? throw new InvalidArgumentException(
                    '$sortClause->direction',
                    sprintf(
                        'Unsupported "%s" sorting direction, use one of the SortClause::SORT_* constants instead',
                        $sortClause->direction
                    )
                );
        }

        return [
            'count' => $count,
            'rows' => $this->storage->find(
                self::URL_WILDCARD_TABLE,
                $filter,
                $order + ['id' => 1],
                $offset,
                $limit
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function loadUrlWildcardBySourceUrl(string $sourceUrl): array
    {
        return $this->storage->findOne(self::URL_WILDCARD_TABLE, ['source_url' => $sourceUrl]) ?? [];
    }

    public function countAll(): int
    {
        return $this->storage->count(self::URL_WILDCARD_TABLE);
    }

    /**
     * @return array<string, mixed>
     */
    private function getFilter(Criterion $criterion): array
    {
        return match (true) {
            $criterion instanceof Criterion\MatchAll => [],
            $criterion instanceof Criterion\MatchNone => ['or' => []],
            $criterion instanceof Criterion\LogicalAnd => ['and' => array_map($this->getFilter(...), $criterion->criteria)],
            $criterion instanceof Criterion\LogicalOr => ['or' => array_map($this->getFilter(...), $criterion->criteria)],
            $criterion instanceof Criterion\LogicalNot => ['nor' => [$this->getFilter($criterion->criteria[0])]],
            $criterion instanceof Criterion\SourceUrl => ['source_url' => ['containsText' => $criterion->sourceUrl]],
            $criterion instanceof Criterion\DestinationUrl => [
                'destination_url' => ['containsText' => $criterion->destinationUrl],
            ],
            $criterion instanceof Criterion\Type => ['type' => $criterion->forward ? self::FORWARD : self::DIRECT],
            default => throw new NotImplementedException('No visitor available for: ' . get_class($criterion)),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function getValues(
        string $sourceUrl,
        string $destinationUrl,
        bool $forward
    ): array {
        return [
            'source_url' => trim($sourceUrl, '/'),
            'destination_url' => trim($destinationUrl, '/'),
            'type' => $forward ? self::FORWARD : self::DIRECT,
        ];
    }
}
