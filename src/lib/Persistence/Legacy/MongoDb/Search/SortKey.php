<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search;

/**
 * One thing a result is sorted by: a column, or values that have to be read for every item.
 *
 * @internal
 */
final class SortKey
{
    /** @var int[] */
    private $directions;

    /** @var string|null */
    private $contentColumn;

    /** @var string|null */
    private $locationColumn;

    /** @var callable|null */
    private $loader;

    /**
     * @param int[] $directions 1 or -1 for each part of the value
     */
    private function __construct(
        array $directions,
        ?string $contentColumn,
        ?string $locationColumn,
        ?callable $loader
    ) {
        $this->directions = $directions;
        $this->contentColumn = $contentColumn;
        $this->locationColumn = $locationColumn;
        $this->loader = $loader;
    }

    public static function content(
        string $column,
        int $direction
    ): self {
        return new self([$direction], $column, null, null);
    }

    public static function location(
        string $column,
        int $direction
    ): self {
        return new self([$direction], null, $column, null);
    }

    /**
     * @param int[] $directions
     * @param callable(int[] $contentIds, int[] $keys): array<int, array<int, mixed>|null> $loader gets the ids of the
     *        contents and the keys of the items, and gives the parts of the value for each of them
     */
    public static function values(
        array $directions,
        callable $loader
    ): self {
        return new self($directions, null, null, $loader);
    }

    /**
     * @return int[]
     */
    public function getDirections(): array
    {
        return $this->directions;
    }

    public function getContentColumn(): ?string
    {
        return $this->contentColumn;
    }

    public function getLocationColumn(): ?string
    {
        return $this->locationColumn;
    }

    /**
     * @param int[] $contentIds
     * @param int[] $keys
     *
     * @return array<int, array<int, mixed>|null>
     */
    public function loadValues(
        array $contentIds,
        array $keys
    ): array {
        return $this->loader === null ? [] : ($this->loader)($contentIds, $keys);
    }
}
