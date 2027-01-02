<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Search\Legacy\Content\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Finder;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Target;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Search\Legacy\Content\Gateway;
use RuntimeException;

/**
 * @internal
 */
final class MongoDb extends Gateway
{
    public function __construct(
        private readonly Storage $storage,
        private readonly Finder $finder,
        private readonly MaskGenerator $languageMaskGenerator
    ) {}

    /**
     * @param array{languages?: string[], useAlwaysAvailable?: bool} $languageFilter
     */
    public function find(
        CriterionInterface $criterion,
        $offset,
        $limit,
        ?array $sort = null,
        array $languageFilter = [],
        $doCount = true
    ): array {
        if (!$doCount && $limit === 0) {
            throw new RuntimeException('Invalid query. Cannot disable count and request 0 items at the same time.');
        }
        $always = ['status' => ContentInfo::STATUS_PUBLISHED];
        if (!empty($languageFilter['languages'])) {
            $always['language_mask'] = [
                'bits' => $this->languageMaskGenerator->generateLanguageMaskOfExistingLanguages(
                    $languageFilter['languages'],
                    $languageFilter['useAlwaysAvailable'] ?? true
                ),
            ];
        }
        if ($limit === 0) {
            $count = $this->finder->count(Target::content(), $criterion, new Condition($always), $languageFilter);

            return ['count' => $count, 'rows' => []];
        }

        $found = $this->finder->find(
            Target::content(),
            $criterion,
            new Condition($always),
            $sort ?? [],
            $offset ?? 0,
            $limit ?? 0,
            $languageFilter,
            $doCount
        );
        $mainLocationIds = array_column($this->storage->findColumns(
            LocationGateway::CONTENT_TREE_TABLE,
            ['contentobject_id', 'node_id'],
            [
                'contentobject_id' => ['ids' => array_column($found['rows'], 'id')],
                'node_id' => ['sameAs' => 'main_node_id'],
            ]
        ), 'node_id', 'contentobject_id');
        foreach ($found['rows'] as &$row) {
            $row['main_tree_main_node_id'] = $mainLocationIds[$row['id']] ?? null;
        }

        return $found;
    }
}
