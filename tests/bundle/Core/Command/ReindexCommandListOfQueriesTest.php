<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command;

use Doctrine\DBAL\Connection;
use Ibexa\Bundle\Core\Command\Indexer\ContentIdListGeneratorStrategyInterface;
use Ibexa\Bundle\Core\Command\ReindexCommand;
use Ibexa\Contracts\Core\Container\ApiLoader\RepositoryConfigurationProviderInterface;
use Ibexa\Contracts\Core\Persistence\Content\Location\Handler as LocationHandler;
use Ibexa\Contracts\Core\Persistence\Handler as PersistenceHandler;
use Ibexa\Contracts\Core\Search\Content\IndexerGateway;
use Ibexa\Contracts\Core\Search\Handler as SearchHandler;
use Ibexa\Core\Search\Common\IncrementalIndexer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bridge\Doctrine\Middleware\Debug\Query;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * In debug mode, the list of queries must not grow with the number of content items.
 */
#[CoversClass(ReindexCommand::class)]
final class ReindexCommandListOfQueriesTest extends TestCase
{
    private const int ITEMS = 120;

    /**
     * @return iterable<string, array{int|null}>
     */
    public static function provideBrokenItems(): iterable
    {
        yield 'all items can be indexed' => [null];
        yield 'one item ends its portion, which is then indexed one by one' => [17];
    }

    #[DataProvider('provideBrokenItems')]
    public function testListOfQueriesStaysShort(?int $brokenItem): void
    {
        $queries = new DebugDataHolder();
        $indexer = $this->createIndexer($queries, $brokenItem);
        $this->reindex($indexer, $queries);

        self::assertLessThanOrEqual(10, $indexer->longestList);
        self::assertSame([], $queries->getData());
    }

    #[DataProvider('provideBrokenItems')]
    public function testIndexIsTheSameWithAndWithoutTheList(?int $brokenItem): void
    {
        $queries = new DebugDataHolder();
        $withList = $this->createIndexer($queries, $brokenItem);
        $withListTester = $this->reindex($withList, $queries);

        $withoutList = $this->createIndexer(new DebugDataHolder(), $brokenItem);
        $withoutListTester = $this->reindex($withoutList, null);

        self::assertSame($withoutList->index, $withList->index);
        self::assertCount($brokenItem === null ? self::ITEMS : self::ITEMS - 1, $withList->index);
        self::assertSame($withoutList->commits, $withList->commits);
        self::assertSame($withoutListTester->getStatusCode(), $withListTester->getStatusCode());
    }

    public function testProfilerGetsAllQueries(): void
    {
        $queries = new DebugDataHolder();
        $indexer = $this->createIndexer($queries, null);
        $this->reindex($indexer, $queries, ['--profile' => true]);

        self::assertCount(self::ITEMS, $queries->getData()['default']);
    }

    /**
     * @return IncrementalIndexer&object{index: array<int, true>, commits: int, longestList: int}
     */
    private function createIndexer(
        DebugDataHolder $queries,
        ?int $brokenItem
    ): IncrementalIndexer {
        return new class(new NullLogger(), self::createStub(PersistenceHandler::class), self::createStub(Connection::class), self::createStub(SearchHandler::class), $queries, $brokenItem) extends IncrementalIndexer {
            /** @var array<int, true> */
            public array $index = [];

            public int $commits = 0;

            public int $longestList = 0;

            public function __construct(
                NullLogger $logger,
                PersistenceHandler $persistenceHandler,
                Connection $connection,
                SearchHandler $searchHandler,
                private readonly DebugDataHolder $queries,
                private readonly ?int $brokenItem
            ) {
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
                    $this->queries->addQuery('default', new Query('SELECT ' . $contentId));
                    $this->longestList = max($this->longestList, count($this->queries->getData()['default']));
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

    /**
     * @param array<string, bool> $options
     */
    private function reindex(
        IncrementalIndexer $indexer,
        ?DebugDataHolder $queries,
        array $options = []
    ): ApplicationTester {
        $gateway = self::createStub(IndexerGateway::class);
        $gateway->method('countAllContent')->willReturn(self::ITEMS);
        $gateway->method('getAllContent')->willReturnCallback(
            static function (int $portion): \Generator {
                yield from array_chunk(range(1, self::ITEMS), max(1, $portion));
            }
        );
        $configuration = self::createStub(RepositoryConfigurationProviderInterface::class);
        $configuration->method('getRepositoryConfig')->willReturn(['search' => ['engine' => 'test']]);

        $application = new Application();
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $application->getDefinition()->addOption(new InputOption('siteaccess', null, InputOption::VALUE_OPTIONAL));
        $application->getDefinition()->addOption(new InputOption('profile', null, InputOption::VALUE_NONE));
        $application->addCommand(new ReindexCommand(
            $indexer,
            self::createStub(LocationHandler::class),
            $gateway,
            new NullLogger(),
            'site',
            'dev',
            true,
            sys_get_temp_dir(),
            self::createStub(ContentIdListGeneratorStrategyInterface::class),
            $configuration,
            debugDataHolder: $queries
        ));
        $tester = new ApplicationTester($application);
        $tester->run(
            ['command' => 'exponential:reindex', '--processes' => '1', '--iteration-count' => '50'] + $options,
            ['interactive' => false]
        );

        return $tester;
    }
}
