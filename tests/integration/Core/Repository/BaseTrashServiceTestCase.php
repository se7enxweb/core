<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Tests\Integration\Core\Repository;

use Ibexa\Contracts\Core\Repository\Values\Content\TrashItem;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway;

/**
 * Base class for trash specific tests.
 */
abstract class BaseTrashServiceTestCase extends BaseTestCase
{
    /**
     * Creates a trashed item from the <b>Community</b> page location and stores
     * this item in a location variable named <b>$trashItem</b>.
     *
     * @return TrashItem
     */
    protected function createTrashItem()
    {
        $repository = $this->getRepository();

        /* BEGIN: Inline */
        // remoteId of the "Media" page main location
        $mediaRemoteId = '75c715a51699d2d309a924eca6a95145';

        $trashService = $repository->getTrashService();
        $locationService = $repository->getLocationService();

        // Load "Media" page location
        $mediaLocation = $locationService->loadLocationByRemoteId(
            $mediaRemoteId
        );

        // Trash the "Community" page location
        $trashItem = $trashService->trash($mediaLocation);
        /* END: Inline */

        return $trashItem;
    }

    /**
     * @throws \ErrorException
     */
    protected function updateTrashedDate(
        int $locationId,
        int $newTimestamp
    ): void {
        $this->getStoredRows()->update(
            Gateway::TRASH_TABLE,
            ['node_id' => $locationId],
            ['trashed' => $newTimestamp]
        );
    }
}
