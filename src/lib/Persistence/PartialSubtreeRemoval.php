<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence;

/**
 * A location handler whose database limits the time of a transaction, so a large subtree is removed in several.
 *
 * @internal
 */
interface PartialSubtreeRemoval
{
    /**
     * Gives the locations below the given one that are removed next, in a transaction of their own. After each such
     * part a complete, smaller subtree is left.
     *
     * @return int[] from the deepest up; none when what is left is removed in one step
     */
    public function findLocationsToRemoveFirst(int $locationId): array;

    /**
     * The same below all locations of a content.
     *
     * @return int[]
     */
    public function findLocationsOfContentToRemoveFirst(int $contentId): array;
}
