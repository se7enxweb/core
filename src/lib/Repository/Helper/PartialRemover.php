<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Repository\Helper;

use Ibexa\Contracts\Core\Persistence\Handler;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Core\Persistence\PartialSubtreeRemoval;
use Throwable;

/**
 * Removes most of a large subtree before the rest goes with its root. Some databases limit the time of a transaction,
 * so the locations far down go first, some at a time. With other databases nothing is done here.
 *
 * Whoever calls it has checked that the user may remove the whole subtree.
 *
 * @internal
 */
final readonly class PartialRemover
{
    public function __construct(
        private Repository $repository,
        private Handler $persistenceHandler
    ) {}

    public function removeBelowLocation(int $locationId): void
    {
        $this->inParts(
            static fn (PartialSubtreeRemoval $handler): array => $handler->findLocationsToRemoveFirst($locationId),
            $this->removeLocation(...)
        );
    }

    public function removeBelowContent(int $contentId): void
    {
        $this->inParts(
            static fn (PartialSubtreeRemoval $handler): array => $handler->findLocationsOfContentToRemoveFirst(
                $contentId
            ),
            $this->removeLocation(...)
        );
    }

    /**
     * @return array<int, int> id of the location => id of the content, for what is in the trash now
     */
    public function trashBelowLocation(int $locationId): array
    {
        $trashed = [];
        $this->inParts(
            static fn (PartialSubtreeRemoval $handler): array => $handler->findLocationsToRemoveFirst($locationId),
            function (int $id) use (&$trashed): void {
                $this->persistenceHandler->locationHandler()->deleteChildrenDrafts($id);
                $item = $this->persistenceHandler->trashHandler()->trashSubtree($id);
                $trashed += $item->removedLocationContentIdMap ?? [];
            }
        );

        // As when it goes in one step, parents come before their children
        return array_reverse($trashed, true);
    }

    private function removeLocation(int $id): void
    {
        $this->persistenceHandler->locationHandler()->removeSubtree($id);
    }

    /**
     * @param callable(PartialSubtreeRemoval): int[] $findNext
     * @param callable(int): void $remove
     */
    private function inParts(
        callable $findNext,
        callable $remove
    ): void {
        $locationHandler = $this->persistenceHandler->locationHandler();
        if (!$locationHandler instanceof PartialSubtreeRemoval) {
            return;
        }

        while (($ids = $findNext($locationHandler)) !== []) {
            $this->repository->beginTransaction();
            try {
                foreach ($ids as $id) {
                    $remove($id);
                    $this->persistenceHandler->urlAliasHandler()->locationDeleted($id);
                }
                $this->repository->commit();
            } catch (Throwable $e) {
                $this->repository->rollback();
                throw $e;
            }
        }
    }
}
