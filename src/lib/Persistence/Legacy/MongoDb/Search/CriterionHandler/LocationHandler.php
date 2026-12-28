<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriterionHandler;

use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;
use Ibexa\Core\Persistence\Legacy\Bookmark\Gateway\DoctrineDatabase as BookmarkGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Context;

/**
 * Criteria about the locations.
 *
 * @internal
 */
final class LocationHandler extends BaseHandler
{
    private const COLUMNS = [
        Criterion\LocationId::class => 'node_id',
        Criterion\LocationRemoteId::class => 'remote_id',
        Criterion\ParentLocationId::class => 'parent_node_id',
    ];

    /** @var \Ibexa\Contracts\Core\Repository\PermissionResolver */
    private $permissionResolver;

    public function __construct(PermissionResolver $permissionResolver)
    {
        $this->permissionResolver = $permissionResolver;
    }

    public function getCondition(
        CriterionInterface $criterion,
        Context $context
    ): ?Condition {
        $filter = $criterion instanceof Criterion ? $this->getFilter($criterion, $context) : null;

        return $filter === null ? null : $context->getLocationCondition($filter);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getFilter(
        Criterion $criterion,
        Context $context
    ): ?array {
        foreach (self::COLUMNS as $class => $column) {
            if ($criterion instanceof $class) {
                return [$column => ['in' => $this->getValues($criterion)]];
            }
        }
        if ($criterion instanceof Criterion\Subtree) {
            $paths = [];
            foreach ($this->getValues($criterion) as $path) {
                $paths[] = ['path_string' => ['prefix' => $path]];
            }

            return ['or' => $paths];
        }
        if ($criterion instanceof Criterion\Ancestor) {
            $ids = [];
            foreach ($this->getValues($criterion) as $path) {
                array_push($ids, ...array_map('intval', explode('/', trim($path, '/'))));
            }

            return ['node_id' => ['in' => array_values(array_unique($ids))]];
        }
        if ($criterion instanceof Criterion\Visibility) {
            return $this->getVisibilityFilter($criterion, $context);
        }
        if ($criterion instanceof Criterion\Location\Depth) {
            return ['depth' => $this->compare($criterion->operator, $criterion->value)];
        }
        if ($criterion instanceof Criterion\Location\Priority) {
            return ['priority' => $this->compare($criterion->operator, $criterion->value)];
        }
        if ($criterion instanceof Criterion\Location\IsMainLocation) {
            $isMain = $this->getValues($criterion)[0] === Criterion\Location\IsMainLocation::MAIN;

            return ['node_id' => [$isMain ? 'sameAs' : 'differsFrom' => 'main_node_id']];
        }
        if ($criterion instanceof Criterion\Location\IsBookmarked) {
            $bookmarked = ['node_id' => ['in' => $context->getStorage()->findColumn(
                BookmarkGateway::TABLE_BOOKMARKS,
                'node_id',
                ['user_id' => $this->permissionResolver->getCurrentUserReference()->getUserId()]
            )]];

            return $this->getValues($criterion)[0] ? $bookmarked : ['nor' => [$bookmarked]];
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function getVisibilityFilter(
        Criterion\Visibility $criterion,
        Context $context
    ): array {
        $isVisible = $this->getValues($criterion)[0] === Criterion\Visibility::VISIBLE;
        if (!$context->getTarget()->isContent() && !$context->getTarget()->isFiltering()) {
            return ['is_invisible' => $isVisible ? 0 : 1];
        }

        return $isVisible
            ? ['is_hidden' => 0, 'is_invisible' => 0]
            : ['or' => [['is_hidden' => 1], ['is_invisible' => 1]]];
    }
}
