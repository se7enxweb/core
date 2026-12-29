<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Performance;

use Ibexa\Contracts\Core\Repository\Exceptions\BadStateException;
use Ibexa\Contracts\Core\Repository\Values\Content\Location;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionConflictException;
use Ibexa\Tests\Integration\Core\Repository\BaseTestCase;

use function MongoDB\Driver\Monitoring\addSubscriber;
use function MongoDB\Driver\Monitoring\removeSubscriber;

require_once __DIR__ . '/CommandTimes.php';

/**
 * Not part of a suite: vendor/bin/phpunit -c phpunit-integration-legacy.xml tests/performance/LargeSubtreeTest.php.
 */
final class LargeSubtreeTest extends BaseTestCase
{
    public function testLargeSubtree(): void
    {
        $this->expectNotToPerformAssertions();
        $locationService = $this->getRepository()->getLocationService();
        $rootId = (int)$this->createFolder(['eng-GB' => 'Root'], 2)->contentInfo->getMainLocationId();
        $targetId = (int)$this->createFolder(['eng-GB' => 'Target'], 2)->contentInfo->getMainLocationId();
        $branchId = (int)$this->createFolder(['eng-GB' => 'Branch'], $rootId)->contentInfo->getMainLocationId();

        $this->measure('create and publish 50 folders', function () use ($branchId): void {
            for ($i = 0; $i < 50; ++$i) {
                $this->createFolder(['eng-GB' => "Folder $i"], $branchId);
            }
        });
        $copy = static function (
            int $sourceId,
            int $parentId
        ) use ($locationService): Location {
            return $locationService->copySubtree(
                $locationService->loadLocation($sourceId),
                $locationService->loadLocation($parentId)
            );
        };

        $this->logEveryCommand(true);
        $this->measure('copy 51 locations', static fn (): Location => $copy($branchId, $rootId), 51);
        $this->logEveryCommand(false);
        // The tree is built in many transactions, so nothing below depends on one large copy
        $this->measure('copy 51 locations, 38 times', static function () use ($copy, $branchId, $rootId): void {
            for ($i = 0; $i < 38; ++$i) {
                $copy($branchId, $rootId);
            }
        });

        $load = static fn (int $id): Location => $locationService->loadLocation($id);
        $this->measure('hide 2,041 locations', static fn (): Location => $locationService->hideLocation($load($rootId)));
        $this->measure('show 2,041 locations', static fn (): Location => $locationService->unhideLocation($load($rootId)));
        $move = static function () use ($locationService, $load, $rootId, $targetId): void {
            $locationService->moveSubtree($load($rootId), $load($targetId));
        };
        $this->measure('move 2,041 locations', $move, 2041);
        $this->measure('copy 2,041 locations in one transaction', static fn (): Location => $copy($rootId, 2), 2041);
        $this->measure(
            'delete 2,041 locations',
            static function () use ($locationService, $load, $rootId): void {
                $locationService->deleteLocation($load($rootId));
            },
            2041
        );
    }

    /**
     * @param callable(): mixed $action
     * @param int $items lists the commands of MongoDB per item, when given
     */
    private function measure(
        string $what,
        callable $action,
        int $items = 0
    ): void {
        $commands = $items > 0 && MongoDbDriver::getUrl($this->getRawDatabaseConnection()) !== null
            ? new CommandTimes()
            : null;
        if ($commands !== null) {
            addSubscriber($commands);
        }
        $error = '';
        $start = microtime(true);
        try {
            $action();
        } catch (BadStateException | TransactionConflictException $e) {
            $error = ' REFUSED: ' . $e->getMessage();
        }
        fwrite(STDOUT, sprintf("MEASURED %s: %.2f s%s\n", $what, microtime(true) - $start, $error));
        if ($commands !== null) {
            removeSubscriber($commands);
            fwrite(STDOUT, $commands->getSummary($items));
        }
    }

    /**
     * The log of the server then has every command with its plan and time, between two marks.
     */
    private function logEveryCommand(bool $isOn): void
    {
        $url = MongoDbDriver::getUrl($this->getRawDatabaseConnection());
        if ($url === null) {
            return;
        }
        $admin = new Connection(ConnectionSettings::fromUrl(
            (string)preg_replace('#^(mongodb(?:\+srv)?://[^/]+)/[^?]*#', '$1/admin', $url)
        ));
        $admin->runOutsideTransaction(['profile' => 0, 'slowms' => $isOn ? 0 : 100]);
    }
}
