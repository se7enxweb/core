<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\MongoDb;

use Ibexa\Contracts\Core\Repository\Exceptions\BadStateException;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\Tests\Integration\Core\Repository\BaseTestCase;
use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;

use function MongoDB\Driver\Monitoring\addSubscriber;
use function MongoDB\Driver\Monitoring\removeSubscriber;

/**
 * A subtree is copied in one transaction. One that takes longer than the server allows is refused as a whole.
 */
final class RefusedCopyTest extends BaseTestCase
{
    use ShortTransactionsTrait;

    protected function setUp(): void
    {
        parent::setUp();

        if (MongoDbDriver::getUrl($this->getRawDatabaseConnection()) === null) {
            self::markTestSkipped('The database is an SQL one');
        }
    }

    public function testNothingIsLeftOfARefusedCopy(): void
    {
        $locationService = $this->getRepository()->getLocationService();
        $sourceId = (int)$this->createFolder(['eng-GB' => 'Source'], 2)->contentInfo->getMainLocationId();
        $targetId = (int)$this->createFolder(['eng-GB' => 'Target'], 2)->contentInfo->getMainLocationId();
        for ($i = 0; $i < 9; ++$i) {
            $this->createFolder(['eng-GB' => "Folder $i"], $sourceId);
        }
        $source = $locationService->loadLocation($sourceId);
        $target = $locationService->loadLocation($targetId);
        $before = $this->readDatabase();

        $error = null;
        $this->withShortTransactions(1, static function () use ($locationService, $source, $target, &$error): void {
            $slowServer = self::createSlowServer();
            addSubscriber($slowServer);
            try {
                $locationService->copySubtree($source, $target);
            } catch (BadStateException $e) {
                $error = $e;
            } finally {
                removeSubscriber($slowServer);
            }
        });

        self::assertInstanceOf(BadStateException::class, $error);
        self::assertStringContainsString('the subtree with 10 Locations was not copied', $error->getMessage());
        self::assertStringContainsString('transactionLifetimeLimitSeconds allows 1 seconds', $error->getMessage());
        self::assertSame($before, $this->readDatabase());

        $copy = $locationService->copySubtree($source, $target);
        self::assertSame(9, $locationService->getLocationChildCount($copy), 'The next copy works');
    }

    /**
     * Every collection, with those of the search. The counters stay raised, as sequences of an SQL database do: another
     * program can have taken the next id by then.
     *
     * @return array<string, string> collection => its documents
     */
    private function readDatabase(): array
    {
        $connection = new Connection(
            ConnectionSettings::fromUrl((string)MongoDbDriver::getUrl($this->getRawDatabaseConnection()))
        );
        $contents = [];
        foreach ($connection->listCollections() as $collection) {
            if ($collection !== 'ezsequence') {
                $documents = array_map('serialize', $connection->find($collection, []));
                sort($documents);
                $contents[$collection] = count($documents) . ' ' . md5(implode('', $documents));
            }
        }
        ksort($contents);

        return $contents;
    }

    private static function createSlowServer(): CommandSubscriber
    {
        return new class() implements CommandSubscriber {
            public function commandStarted(CommandStartedEvent $event): void
            {
                usleep(20000);
            }

            public function commandSucceeded(CommandSucceededEvent $event): void {}

            public function commandFailed(CommandFailedEvent $event): void {}
        };
    }
}
