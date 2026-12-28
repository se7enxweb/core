<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence;

/**
 * A trash handler whose database limits the time of a transaction, so a large trash is emptied in several.
 *
 * @internal
 */
interface PartialTrashRemoval
{
    /**
     * Gives the items that are deleted next, in a transaction of their own.
     *
     * @return int[] none when what is left is deleted in one step
     */
    public function findTrashItemsToDeleteFirst(): array;
}
