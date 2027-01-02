<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Logging\DebugStack;
use Doctrine\Persistence\ManagerRegistry;
use Ibexa\Bundle\Core\Command\Indexer\ContentIdListGeneratorStrategyInterface;
use Ibexa\Bundle\Core\Command\ReindexCommand;
use Ibexa\Contracts\Core\Persistence\Content\Location\Handler as LocationHandler;
use Ibexa\Contracts\Core\Persistence\Handler as PersistenceHandler;
use Ibexa\Contracts\Core\Search\Content\IndexerGateway;
use Ibexa\Contracts\Core\Search\Handler as SearchHandler;
use Ibexa\Core\Search\Common\IncrementalIndexer;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * In debug mode, the list of queries must not grow with the number of content items.
 *
 * @covers \Ibexa\Bundle\Core\Command\ReindexCommand
 */
final class ReindexCommandListOfQueriesTest extends TestCase
{
    private const ITEMS = 120;

    /**
     * @return iterable<string, array{int|null}>
     */
    public static function provideBrokenItems(): iterable
    {
        yield 'all items can be indexed' => [null];
        yield 'one item ends its portion, which is then indexed one by one' => [17];
    }

    /**
     * @dataProvider provideBrokenItems
     */
    public function testListOfQueriesStaysShort(?int $brokenItem): void
    {
        $queries = new DebugStack();
        $indexer = $this->createIndexer($queries, $brokenItem);
        $this->reindex($indexer, $queries);

        self::assertLessThanOrEqual(10, $indexer->longestList);
        self::assertSame([], $queries->queries);
    }

    /**
     * @dataProvider provideBrokenItems
     */
    public function testIndexIsTheSameWithAndWithoutTheList(?int $brokenItem): void
    {
        $queries = new DebugStack();
        $withList = $this->createIndexer($queries, $brokenItem);
        $withListTester = $this->reindex($withList, $queries);

        $withoutList = $this->createIndexer(new DebugStack(), $brokenItem);
        $withoutListTester = $this->reindex($withoutList, null);

        self::assertSame($withoutList->index, $withList->index);
        self::assertCount($brokenItem === null ? self::ITEMS : self::ITEMS - 1, $withList->index);
        self::assertSame($withoutList->commits, $withList->commits);
        self::assertSame($withoutListTester->getStatusCode(), $withListTester->getStatusCode());
    }

    public function testListIsKeptOutsideDebugMode(): void
    {
        $queries = new DebugStack();
        $indexer = $this->createIndexer($queries, null);
        $this->reindex($indexer, $queries, false);

        self::assertCount(self::ITEMS, $queries->queries);
    }

    /**
     * @return IncrementalIndexer&object{index: array<int, true>, commits: int, longestList: int}
     */
    private function createIndexer(
        DebugStack $queries,
        ?int $brokenItem
    ): IncrementalIndexer {
        return new class(new NullLogger(), $this->createStub(PersistenceHandler::class), $this->createStub(Connection::class), $this->createStub(SearchHandler::class), $queries, $brokenItem) extends IncrementalIndexer {
            /** @var array<int, true> */
            public array $index = [];

            public int $commits = 0;

            public int $longestList = 0;

            private DebugStack $queries;

            private ?int $brokenItem;

            public function __construct(
                NullLogger $logger,
                PersistenceHandler $persistenceHandler,
                Connection $connection,
                SearchHandler $searchHandler,
                DebugStack $queries,
                ?int $brokenItem
            ) {
                $this->queries = $queries;
                $this->brokenItem = $brokenItem;
                parent::__construct($logger, $persistenceHandler, $connection, $searchHandler);
            }

            /**
             * @param int[] $contentIds
             * @param bool $commit
             */
            public function updateSearchIndex(
                array $contentIds,
                $commit
            ): void {
                foreach ($contentIds as $contentId) {
                    $this->queries->startQuery('SELECT ' . $contentId);
                    $this->queries->stopQuery();
                    $this->longestList = max($this->longestList, count($this->queries->queries));
                    if ($contentId === $this->brokenItem) {
                        throw new \RuntimeException('Broken');
                    }
                    $this->index[$contentId] = true;
                }
                $this->commits += $commit ? 1 : 0;
            }

            public function purge(): void
            {
                $this->index = [];
            }

            public function getName(): string
            {
                return 'Counting';
            }
        };
    }

    private function reindex(
        IncrementalIndexer $indexer,
        ?DebugStack $queries,
        bool $isDebug = true
    ): ApplicationTester {
        $gateway = $this->createStub(IndexerGateway::class);
        $gateway->method('countAllContent')->willReturn(self::ITEMS);
        $gateway->method('getAllContent')->willReturnCallback(
            static function (int $portion): \Generator {
                yield from array_chunk(range(1, self::ITEMS), max(1, $portion));
            }
        );
        $collector = null;
        if ($queries !== null) {
            $collector = new DoctrineDataCollector($this->createStub(ManagerRegistry::class));
            $collector->addLogger('default', $queries);
        }

        $application = new Application();
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $application->getDefinition()->addOption(new InputOption('siteaccess', null, InputOption::VALUE_OPTIONAL));
        $application->add(new ReindexCommand(
            $indexer,
            $this->createStub(LocationHandler::class),
            $gateway,
            new NullLogger(),
            'site',
            'dev',
            $isDebug,
            sys_get_temp_dir(),
            $this->createStub(ContentIdListGeneratorStrategyInterface::class),
            null,
            $collector
        ));
        $tester = new ApplicationTester($application);
        $tester->run(
            ['command' => 'exponential:reindex', '--processes' => '1', '--iteration-count' => '50'],
            ['interactive' => false]
        );

        return $tester;
    }
}
