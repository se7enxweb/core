<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Performance;

use Ibexa\Contracts\Core\Repository\Exceptions\BadStateException;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Tests\Integration\Core\Repository\BaseTestCase;

use function MongoDB\Driver\Monitoring\addSubscriber;
use function MongoDB\Driver\Monitoring\removeSubscriber;

require_once __DIR__ . '/CommandTimes.php';

/**
 * Copies 1,000 locations while each question to MongoDB takes longer to arrive.
 *
 * NETWORK_DEVICE names the network device in front of the server. Needs the right to call "sudo tc".
 */
final class SlowNetworkTest extends BaseTestCase
{
    private const int LOCATIONS = 1000;
    private const int PER_BRANCH = 50;
    private const int TRIPS = 200;

    protected function tearDown(): void
    {
        $this->setDelay(0);
        parent::tearDown();
    }

    public function testCopyWithDelay(): void
    {
        $this->expectNotToPerformAssertions();
        $locationService = $this->getRepository()->getLocationService();
        $rootId = (int)$this->createFolder(['eng-GB' => 'Root'], 2)->contentInfo->getMainLocationId();
        $branch = $this->createFolder(['eng-GB' => 'Branch'], $rootId);
        $branchId = (int)$branch->contentInfo->getMainLocationId();
        for ($i = 2; $i < self::PER_BRANCH; ++$i) {
            $this->createFolder(['eng-GB' => "Folder $i"], $branchId);
        }
        // The first branch has one location less, as the root counts too
        for ($i = self::PER_BRANCH; $i < self::LOCATIONS; $i += self::PER_BRANCH - 1) {
            $locationService->copySubtree(
                $locationService->loadLocation($branchId),
                $locationService->loadLocation($rootId)
            );
        }
        $root = $locationService->loadLocation($rootId);
        $size = $locationService->getSubtreeSize($root);

        foreach ([0, 500, 1000] as $microseconds) {
            $this->setDelay($microseconds);
            $trip = $this->measureTrip();
            $commands = new CommandTimes();
            addSubscriber($commands);
            $result = '';
            $start = microtime(true);
            try {
                $locationService->copySubtree($root, $locationService->loadLocation(2));
            } catch (BadStateException $e) {
                $result = ' REFUSED: ' . $e->getMessage();
            }
            $time = microtime(true) - $start;
            removeSubscriber($commands);
            fwrite(STDOUT, sprintf(
                "MEASURED copy %d locations, delay %.1f ms, one trip %.2f ms: %.2f s%s\n%s",
                $size,
                $microseconds / 1000,
                $trip,
                $time,
                $result,
                $commands->getSummary($size)
            ));
        }
    }

    private function measureTrip(): float
    {
        $storage = $this->getSetupFactory()->getServiceContainer()->get(Storage::class);
        self::assertInstanceOf(Storage::class, $storage);
        $start = microtime(true);
        for ($i = 0; $i < self::TRIPS; ++$i) {
            $storage->findOne('ibexa_content', ['id' => 1]);
        }

        return (microtime(true) - $start) * 1000 / self::TRIPS;
    }

    /**
     * Only what goes to the server is delayed, so the delay counts once for each question.
     */
    private function setDelay(int $microseconds): void
    {
        $device = escapeshellarg((string)getenv('NETWORK_DEVICE'));
        exec("sudo tc qdisc replace dev $device root netem delay {$microseconds}us 2>&1", $output, $status);
        if ($status !== 0) {
            self::fail('The delay was not set: ' . implode(' ', $output));
        }
    }
}
