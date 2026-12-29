<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Performance;

use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\Tests\Integration\Core\Repository\BaseTestCase;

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
        $branchId = (int)$this->createFolder(['eng-GB' => 'Branch'], $rootId)->contentInfo->getMainLocationId();

        $start = microtime(true);
        for ($i = 0; $i < 50; ++$i) {
            $this->createFolder(['eng-GB' => "Folder $i"], $branchId);
        }
        $this->report('create and publish 50 folders', $start);

        $copy = static function (int $sourceId, int $targetId) use ($locationService): void {
            $locationService->copySubtree(
                $locationService->loadLocation($sourceId),
                $locationService->loadLocation($targetId)
            );
        };
        $this->logEveryCommand(true);
        $copy($branchId, $rootId);
        $this->logEveryCommand(false);

        foreach ([9, 10, 10, 9] as $times) {
            $start = microtime(true);
            for ($i = 0; $i < $times; ++$i) {
                $copy($branchId, $rootId);
            }
            $this->report("copy $times subtrees of 51", $start);
            if ($times === 9 && !isset($isCopied)) {
                $isCopied = true;
                $start = microtime(true);
                $copy($rootId, 2);
                $this->report('copy 562 locations in one transaction', $start);
            }
        }

        $start = microtime(true);
        $locationService->deleteLocation($locationService->loadLocation($rootId));
        $this->report('delete 2,041 locations', $start);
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

    private function report(
        string $what,
        float $start
    ): void {
        fwrite(STDOUT, sprintf("MEASURED %s: %.1f s\n", $what, microtime(true) - $start));
    }
}
