<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\URL\Gateway;

use Ibexa\Contracts\Core\Persistence\URL\URL;
use Ibexa\Contracts\Core\Repository\Exceptions\NotImplementedException;
use Ibexa\Contracts\Core\Repository\Values\URL\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\URL\Query\SortClause;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\Section\Gateway as SectionGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\URL\Gateway;
use RuntimeException;

final class MongoDb extends Gateway
{
    private const string TABLE = DoctrineDatabase::URL_TABLE;
    private const string LINK_TABLE = DoctrineDatabase::URL_LINK_TABLE;

    private const array SORT_DIRECTIONS = [SortClause::SORT_ASC => 1, SortClause::SORT_DESC => -1];

    public function __construct(private readonly Storage $storage) {}

    public function updateUrl(URL $url): void
    {
        $this->storage->update(self::TABLE, ['id' => $url->id], [
            'url' => $url->url,
            'original_url_md5' => $url->originalUrlMd5,
            'modified' => $url->modified,
            'is_valid' => (int)$url->isValid,
            'last_checked' => $url->lastChecked,
        ]);
    }

    /**
     * @return array{count: int|null, rows: array<int, array<string, mixed>>}
     */
    public function find(
        Criterion $criterion,
        $offset,
        $limit,
        array $sortClauses = [],
        $doCount = true
    ): array {
        if (!$doCount && $limit === 0) {
            throw new RuntimeException('Invalid query. Cannot disable count and request 0 items at the same time');
        }
        $filter = $this->getFilter($criterion);
        $count = $doCount ? $this->storage->count(self::TABLE, $filter) : null;
        if ($limit === 0 || ($count !== null && $count <= $offset)) {
            return ['count' => $count, 'rows' => []];
        }

        $order = [];
        foreach ($sortClauses as $sortClause) {
            $order[$sortClause->target] = self::SORT_DIRECTIONS[$sortClause->direction]
                ?? throw new InvalidArgumentException(
                    '$sortClause->direction',
                    sprintf(
                        'Unsupported "%s" sorting directions, use one of the SortClause::SORT_* constants instead',
                        $sortClause->direction
                    )
                );
        }

        return [
            'count' => $count,
            'rows' => $this->storage->find(self::TABLE, $filter, $order + ['id' => 1], $offset, max($limit, 0)),
        ];
    }

    /**
     * @return int[]
     */
    public function findUsages($id): array
    {
        $usages = $this->findUsagesOfLinks(['url_id' => $id]);
        $currentVersions = array_column($this->storage->findColumns(
            ContentGateway::CONTENT_ITEM_TABLE,
            ['id', 'current_version'],
            ['id' => ['in' => array_values(array_unique(array_column($usages, 'content')))]]
        ), 'current_version', 'id');

        $contentIds = [];
        foreach ($usages as $usage) {
            if (($currentVersions[$usage['content']] ?? null) === $usage['version']) {
                $contentIds[$usage['content']] = $usage['content'];
            }
        }

        return array_values($contentIds);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadUrlData($id): array
    {
        return $this->storage->find(self::TABLE, ['id' => $id]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadUrlDataByUrl($url): array
    {
        return $this->storage->find(self::TABLE, ['url' => $url], ['id' => 1]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getFilter(Criterion $criterion): array
    {
        return match (true) {
            $criterion instanceof Criterion\MatchAll => [],
            $criterion instanceof Criterion\MatchNone => ['or' => []],
            $criterion instanceof Criterion\LogicalAnd => $this->getFilterForAll($criterion->criteria),
            $criterion instanceof Criterion\LogicalOr => [
                'or' => array_map($this->getFilter(...), array_values($criterion->criteria)),
            ],
            $criterion instanceof Criterion\LogicalNot => ['nor' => [$this->getFilter($criterion->criteria[0])]],
            $criterion instanceof Criterion\Pattern => ['url' => ['containsText' => $criterion->pattern]],
            $criterion instanceof Criterion\Validity => ['is_valid' => (int)$criterion->isValid],
            $this->isAboutUsage($criterion) => $this->getUsageFilter([$criterion]),
            default => throw new NotImplementedException('No visitor available for: ' . get_class($criterion)),
        };
    }

    /**
     * What is asked about the use of an address has to be true for one and the same use.
     *
     * @param Criterion[] $criteria
     *
     * @return array<string, mixed>
     */
    private function getFilterForAll(array $criteria): array
    {
        $aboutUsage = array_filter($criteria, $this->isAboutUsage(...));
        $filters = array_map($this->getFilter(...), array_values(array_diff_key($criteria, $aboutUsage)));
        if ($aboutUsage !== []) {
            $filters[] = $this->getUsageFilter($aboutUsage);
        }

        return ['and' => $filters];
    }

    private function isAboutUsage(Criterion $criterion): bool
    {
        return $criterion instanceof Criterion\SectionId
            || $criterion instanceof Criterion\SectionIdentifier
            || $criterion instanceof Criterion\VisibleOnly;
    }

    /**
     * @param Criterion[] $criteria
     *
     * @return array<string, mixed>
     */
    private function getUsageFilter(array $criteria): array
    {
        $usages = $this->findUsagesOfLinks([]);
        foreach ($criteria as $criterion) {
            $contentIds = array_values(array_unique(array_column($usages, 'content')));
            if ($criterion instanceof Criterion\VisibleOnly) {
                $usages = $this->keepVisible($usages, $contentIds);
            } elseif ($criterion instanceof Criterion\SectionIdentifier) {
                $usages = $this->keepSections($usages, $contentIds, $this->storage->findColumn(
                    SectionGateway::CONTENT_SECTION_TABLE,
                    'id',
                    ['identifier' => ['in' => array_values($criterion->sectionIdentifiers)]]
                ));
            } elseif ($criterion instanceof Criterion\SectionId) {
                $usages = $this->keepSections($usages, $contentIds, array_values($criterion->sectionIds));
            }
        }

        return ['id' => ['in' => array_values(array_unique(array_column($usages, 'url')))]];
    }

    /**
     * @param array<int, array{url: int, content: int, version: int}> $usages
     * @param int[] $contentIds
     *
     * @return array<int, array{url: int, content: int, version: int}>
     */
    private function keepVisible(
        array $usages,
        array $contentIds
    ): array {
        $visible = [];
        foreach ($this->storage->findColumns(
            LocationGateway::CONTENT_TREE_TABLE,
            ['contentobject_id', 'contentobject_version'],
            ['contentobject_id' => ['in' => $contentIds], 'is_invisible' => 0]
        ) as $location) {
            $visible[$location['contentobject_id']][$location['contentobject_version']] = true;
        }

        return array_filter(
            $usages,
            static fn (array $usage): bool => isset($visible[$usage['content']][$usage['version']])
        );
    }

    /**
     * @param array<int, array{url: int, content: int, version: int}> $usages
     * @param int[] $contentIds
     * @param int[] $sectionIds
     *
     * @return array<int, array{url: int, content: int, version: int}>
     */
    private function keepSections(
        array $usages,
        array $contentIds,
        array $sectionIds
    ): array {
        $inSection = array_flip($this->storage->findColumn(
            ContentGateway::CONTENT_ITEM_TABLE,
            'id',
            ['id' => ['in' => $contentIds], 'section_id' => ['in' => $sectionIds]]
        ));

        return array_filter($usages, static fn (array $usage): bool => isset($inSection[$usage['content']]));
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array<int, array{url: int, content: int, version: int}>
     */
    private function findUsagesOfLinks(array $filter): array
    {
        $links = $this->storage->find(self::LINK_TABLE, $filter);
        $contentIds = [];
        foreach ($this->storage->findColumns(
            ContentGateway::CONTENT_FIELD_TABLE,
            ['id', 'version', 'contentobject_id'],
            ['id' => ['in' => array_values(array_unique(array_column($links, 'contentobject_attribute_id')))]]
        ) as $field) {
            $contentIds[$field['id']][$field['version']] = $field['contentobject_id'];
        }

        $usages = [];
        foreach ($links as $link) {
            $version = $link['contentobject_attribute_version'];
            $contentId = $contentIds[$link['contentobject_attribute_id']][$version] ?? null;
            if ($contentId !== null) {
                $usages[] = ['url' => $link['url_id'], 'content' => $contentId, 'version' => $version];
            }
        }

        return $usages;
    }
}
