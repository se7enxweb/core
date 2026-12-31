<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Repository\Helper;

use Ibexa\Contracts\Core\Persistence\Handler;
use Ibexa\Core\Persistence\Cache\LocationHandler;
use Ibexa\Core\Persistence\Cache\TrashHandler;
use Ibexa\Core\Repository\Helper\PartialRemover;
use Ibexa\Core\Repository\Repository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PartialRemover::class)]
final class PartialRemoverTest extends TestCase
{
    public function testNothingIsDividedWithinATransactionOfTheCaller(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->method('internalIsInTransaction')->willReturn(true);
        $repository->expects($this->never())->method('beginTransaction');
        $locationHandler = $this->createMock(LocationHandler::class);
        $locationHandler->expects($this->never())->method(self::anything());
        $trashHandler = $this->createMock(TrashHandler::class);
        $trashHandler->expects($this->never())->method(self::anything());

        $this->callAll($repository, $locationHandler, $trashHandler);
    }

    /**
     * As on SQL, whose gateway answers without a query.
     */
    public function testNoTransactionIsStartedWhenNothingGoesFirst(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->method('internalIsInTransaction')->willReturn(false);
        $repository->expects($this->never())->method('beginTransaction');
        $locationHandler = $this->createMock(LocationHandler::class);
        $locationHandler->expects($this->exactly(2))->method('findLocationsToRemoveFirst')->willReturn([]);
        $locationHandler->expects($this->once())->method('findLocationsOfContentToRemoveFirst')->willReturn([]);
        $locationHandler->expects($this->never())->method('removeSubtree');
        $trashHandler = $this->createMock(TrashHandler::class);
        $trashHandler->expects($this->once())->method('findTrashItemsToDeleteFirst')->willReturn([]);
        $trashHandler->expects($this->never())->method('deleteTrashItem');

        $this->callAll($repository, $locationHandler, $trashHandler);
    }

    private function callAll(
        Repository $repository,
        LocationHandler $locationHandler,
        TrashHandler $trashHandler
    ): void {
        $handler = self::createStub(Handler::class);
        $handler->method('locationHandler')->willReturn($locationHandler);
        $handler->method('trashHandler')->willReturn($trashHandler);
        $remover = new PartialRemover($repository, $handler);

        $remover->removeBelowLocation(2);
        $remover->removeBelowContent(1);
        self::assertSame([], $remover->trashBelowLocation(2));
        self::assertSame([], $remover->deleteFromTrash());
    }
}
