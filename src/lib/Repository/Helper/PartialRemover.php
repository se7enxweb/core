<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Repository\Helper;

use Ibexa\Contracts\Core\Persistence\Handler;
use Ibexa\Contracts\Core\Repository\Repository as RepositoryInterface;
use Ibexa\Contracts\Core\Repository\Values\Content\Trash\TrashItemDeleteResult;
use Ibexa\Core\Persistence\PartialSubtreeRemoval;
use Ibexa\Core\Persistence\PartialTrashRemoval;
use Ibexa\Core\Repository\Repository;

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
        private RepositoryInterface $repository,
        private Handler $persistenceHandler
    ) {}

    public function removeBelowLocation(int $locationId): void
    {
        $handler = $this->persistenceHandler->locationHandler();
        if ($handler instanceof PartialSubtreeRemoval) {
            $this->inParts(
                static fn (): array => $handler->findLocationsToRemoveFirst($locationId),
                $this->removeLocations(...)
            );
        }
    }

    public function removeBelowContent(int $contentId): void
    {
        $handler = $this->persistenceHandler->locationHandler();
        if ($handler instanceof PartialSubtreeRemoval) {
            $this->inParts(
                static fn (): array => $handler->findLocationsOfContentToRemoveFirst($contentId),
                $this->removeLocations(...)
            );
        }
    }

    /**
     * @return array<int, int> id of the location => id of the content, for what is in the trash now
     */
    public function trashBelowLocation(int $locationId): array
    {
        $handler = $this->persistenceHandler->locationHandler();
        if (!$handler instanceof PartialSubtreeRemoval) {
            return [];
        }

        $trashed = [];
        foreach (
            $this->inParts(
                static fn (): array => $handler->findLocationsToRemoveFirst($locationId),
                $this->trashLocations(...)
            ) as $part
        ) {
            $trashed += $part;
        }

        // As when it goes in one step, parents come before their children
        return array_reverse($trashed, true);
    }

    /**
     * @return TrashItemDeleteResult[]
     */
    public function deleteFromTrash(): array
    {
        $handler = $this->persistenceHandler->trashHandler();
        if (!$handler instanceof PartialTrashRemoval) {
            return [];
        }

        return array_merge(
            ...$this->inParts(
                static fn (): array => $handler->findTrashItemsToDeleteFirst(),
                static fn (array $ids): array => array_map($handler->deleteTrashItem(...), $ids)
            )
        );
    }

    /**
     * @param int[] $ids
     *
     * @return array{}
     */
    private function removeLocations(array $ids): array
    {
        foreach ($ids as $id) {
            $this->persistenceHandler->locationHandler()->removeSubtree($id);
            $this->persistenceHandler->urlAliasHandler()->locationDeleted($id);
        }

        return [];
    }

    /**
     * @param int[] $ids
     *
     * @return array<int, int>
     */
    private function trashLocations(array $ids): array
    {
        $trashed = [];
        foreach ($ids as $id) {
            $this->persistenceHandler->locationHandler()->deleteChildrenDrafts($id);
            $item = $this->persistenceHandler->trashHandler()->trashSubtree($id);
            $trashed += $item->removedLocationContentIdMap ?? [];
            $this->persistenceHandler->urlAliasHandler()->locationDeleted($id);
        }

        return $trashed;
    }

    /**
     * @template T of array<mixed>
     *
     * @param callable(): int[] $findNext
     * @param callable(int[]): T $remove
     *
     * @return list<T> what each part answered
     */
    private function inParts(
        callable $findNext,
        callable $remove
    ): array {
        // Whoever started a transaction wants everything or nothing
        if (!$this->repository instanceof Repository || $this->repository->internalIsInTransaction()) {
            return [];
        }

        $results = [];
        // This only tells whether a transaction is needed. What is removed is read in the transaction itself, so a
        // location that was moved elsewhere in the meantime stays
        while ($findNext() !== []) {
            $results[] = (new TransactionRepeater($this->repository))->run(
                static fn (): array => $remove($findNext())
            );
        }

        return $results;
    }
}
