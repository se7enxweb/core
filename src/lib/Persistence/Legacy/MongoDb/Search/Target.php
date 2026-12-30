<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Contracts\Core\Repository\Values\Trash\Query\Criterion as TrashCriterion;
use Ibexa\Contracts\Core\Repository\Values\Trash\Query\SortClause as TrashSortClause;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;

/**
 * What a search looks for.
 *
 * @internal
 */
final class Target
{
    /** @var string */
    private $table;

    /** @var string */
    private $key;

    /** @var string */
    private $contentKey;

    /** @var bool */
    private $isFiltering;

    private function __construct(
        string $table,
        string $key,
        string $contentKey,
        bool $isFiltering
    ) {
        $this->table = $table;
        $this->key = $key;
        $this->contentKey = $contentKey;
        $this->isFiltering = $isFiltering;
    }

    /**
     * @param bool $isFiltering the filters of the repository look at the main location of a content only
     */
    public static function content(bool $isFiltering = false): self
    {
        return new self(ContentGateway::CONTENT_ITEM_TABLE, 'id', 'id', $isFiltering);
    }

    public static function location(bool $isFiltering = false): self
    {
        return new self(LocationGateway::CONTENT_TREE_TABLE, 'node_id', 'contentobject_id', $isFiltering);
    }

    public static function trash(): self
    {
        return new self(LocationGateway::TRASH_TABLE, 'node_id', 'contentobject_id', false);
    }

    public function getTable(): string
    {
        return $this->table;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    /**
     * The column with the id of the content.
     */
    public function getContentKey(): string
    {
        return $this->contentKey;
    }

    public function isContent(): bool
    {
        return $this->key === 'id';
    }

    /**
     * The trash can be searched by a part of the criteria only, those marked for it. The same ones work in SQL.
     */
    public function accepts(CriterionInterface $criterion): bool
    {
        return $this->table !== LocationGateway::TRASH_TABLE || $criterion instanceof TrashCriterion;
    }

    public function acceptsOrder(SortClause $sortClause): bool
    {
        return $this->table !== LocationGateway::TRASH_TABLE || $sortClause instanceof TrashSortClause;
    }

    public function isFiltering(): bool
    {
        return $this->isFiltering;
    }
}
