<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search;

/**
 * What a criterion asks of the content, and what it asks of the location. Both have to be true.
 *
 * A condition that is not exact lets everything through that belongs to the result, and possibly more.
 *
 * @internal
 */
final class Condition
{
    /** @var array<string, mixed> */
    private $content;

    /** @var array<string, mixed> */
    private $location;

    /** @var bool */
    private $isExact;

    /**
     * @param array<string, mixed> $content filter of the content, see Storage
     * @param array<string, mixed> $location filter of the location
     */
    public function __construct(
        array $content = [],
        array $location = [],
        bool $isExact = true
    ) {
        $this->content = $content;
        $this->location = $location;
        $this->isExact = $isExact;
    }

    public static function none(): self
    {
        return new self(['or' => []]);
    }

    /**
     * Too much would have to be read to know the answer.
     */
    public static function unknown(): self
    {
        return new self([], [], false);
    }

    /**
     * @param int[]|null $ids null when there are too many
     */
    public static function contentIn(?array $ids): self
    {
        return $ids === null ? self::unknown() : new self(['id' => ['ids' => $ids]]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getContent(): array
    {
        return $this->content;
    }

    /**
     * @return array<string, mixed>
     */
    public function getLocation(): array
    {
        return $this->location;
    }

    public function isExact(): bool
    {
        return $this->isExact;
    }
}
