<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Search\Legacy\Content\Location\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Finder;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Target;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Search\Legacy\Content\Location\Gateway;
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
        ?array $sortClauses = null,
        array $languageFilter = [],
        $doCount = true
    ): array {
        if (!$doCount && $limit === 0) {
            throw new RuntimeException('Invalid query. Cannot disable count and request 0 items at the same time.');
        }
        $content = ['status' => ContentInfo::STATUS_PUBLISHED];
        if (!empty($languageFilter['languages'])) {
            $content['language_mask'] = [
                'bits' => $this->languageMaskGenerator->generateLanguageMaskOfExistingLanguages(
                    $languageFilter['languages'],
                    $languageFilter['useAlwaysAvailable'] ?? true
                ),
            ];
        }
        $always = new Condition($content, ['depth' => ['not' => 0]]);
        if ($limit === 0) {
            $count = $this->finder->count(Target::location(), $criterion, $always, $languageFilter);

            return ['count' => $count, 'rows' => []];
        }

        $found = $this->finder->find(
            Target::location(),
            $criterion,
            $always,
            $sortClauses ?? [],
            $offset ?? 0,
            $limit ?? 0,
            $languageFilter,
            $doCount
        );
        $contents = array_column($this->storage->findColumns(
            ContentGateway::CONTENT_ITEM_TABLE,
            ['id', 'language_mask', 'initial_language_id'],
            ['id' => ['ids' => array_values(array_unique(array_column($found['rows'], 'contentobject_id')))]]
        ), null, 'id');
        $rows = [];
        foreach ($found['rows'] as $row) {
            $content = $contents[$row['contentobject_id']] ?? null;
            if ($content === null) {
                // Deleted after the location was read
                continue;
            }
            $row['language_mask'] = $content['language_mask'];
            $row['initial_language_id'] = $content['initial_language_id'];
            $rows[] = $row;
        }

        return ['count' => $found['count'], 'rows' => $rows];
    }
}
