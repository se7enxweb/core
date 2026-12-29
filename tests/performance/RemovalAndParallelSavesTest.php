<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Performance;

use Ibexa\Tests\Core\Repository\Parallel\ParallelProcessList;
use Ibexa\Tests\Integration\Core\Repository\Parallel\BaseParallelTestCase;

/**
 * Not part of a suite: vendor/bin/phpunit -c phpunit-integration-legacy.xml tests/performance/RemovalAndParallelSavesTest.php.
 */
final class RemovalAndParallelSavesTest extends BaseParallelTestCase
{
    public function testLargeSubtree(): void
    {
        $locationService = $this->getRepository()->getLocationService();
        $root = $this->createFolder(['eng-GB' => 'Root'], 2);
        $rootId = (int)$root->contentInfo->getMainLocationId();
        $branch = $this->createFolder(['eng-GB' => 'Branch'], $rootId);
        $branchId = (int)$branch->contentInfo->getMainLocationId();
        for ($i = 0; $i < 50; ++$i) {
            $this->createFolder(['eng-GB' => "Folder $i"], $branchId);
        }

        $start = microtime(true);
        for ($i = 0; $i < 39; ++$i) {
            $locationService->copySubtree(
                $locationService->loadLocation($branchId),
                $locationService->loadLocation($rootId)
            );
        }
        $this->report('copy 39 subtrees of 51', $start);

        $start = microtime(true);
        $locationService->copySubtree($locationService->loadLocation($rootId), $locationService->loadLocation(2));
        $this->report('copy 2,041 locations in one transaction', $start);

        $start = microtime(true);
        $locationService->deleteLocation($locationService->loadLocation($rootId));
        $this->report('delete 2,041 locations', $start);

        $this->expectNotToPerformAssertions();
    }

    public function testParallelSaves(): void
    {
        $parentId = (int)$this->createFolder(['eng-GB' => 'Parent'], 2)->contentInfo->getMainLocationId();
        $processList = new ParallelProcessList();
        for ($process = 0; $process < 8; ++$process) {
            $this->addParallelProcess($processList, function () use ($process, $parentId): void {
                for ($i = 0; $i < 40; ++$i) {
                    $this->createFolder(['eng-GB' => "Folder $process $i"], $parentId);
                }
            });
        }

        $start = microtime(true);
        $this->runParallelProcesses($processList);
        $this->report('320 saves by 8 programs', $start);

        $location = $this->getRepository()->getLocationService()->loadLocation($parentId);
        self::assertSame(320, $this->getRepository()->getLocationService()->getLocationChildCount($location));
    }

    private function report(
        string $what,
        float $start
    ): void {
        fwrite(STDOUT, sprintf("MEASURED %s: %.1f s\n", $what, microtime(true) - $start));
    }
}
