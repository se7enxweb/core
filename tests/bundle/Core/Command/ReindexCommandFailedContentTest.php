<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command;

use Doctrine\DBAL\Connection;
use Error;
use Ibexa\Bundle\Core\Command\Indexer\ContentIdListGeneratorStrategyInterface;
use Ibexa\Bundle\Core\Command\ReindexCommand;
use Ibexa\Contracts\Core\Container\ApiLoader\RepositoryConfigurationProviderInterface;
use Ibexa\Contracts\Core\Persistence\Content\Location\Handler as LocationHandler;
use Ibexa\Contracts\Core\Persistence\Handler as PersistenceHandler;
use Ibexa\Contracts\Core\Search\Content\IndexerGateway;
use Ibexa\Contracts\Core\Search\Handler as SearchHandler;
use Ibexa\Core\Search\Common\FailedContentLogger;
use Ibexa\Core\Search\Common\IncrementalIndexer;
use Ibexa\Core\Search\Common\Indexer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Stringable;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Content that cannot be indexed: all other content is, and the command tells about it.
 */
#[CoversClass(ReindexCommand::class)]
#[CoversClass(FailedContentLogger::class)]
#[CoversClass(Indexer::class)]
final class ReindexCommandFailedContentTest extends TestCase
{
    private const array CONTENT_IDS = [1, 2, 3, 4, 5, 6, 7, 8, 9];

    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/reindex-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->projectDir . '/bin');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testAllContentIsIndexed(): void
    {
        $indexer = $this->createIndexer();
        $tester = $this->reindex($indexer);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(self::CONTENT_IDS, $indexer->indexed);
        self::assertStringNotContainsString('could not be indexed', $tester->getDisplay());
    }

    public function testLoggedItemIsNamed(): void
    {
        $indexer = $this->createIndexer(logged: [5]);
        $tester = $this->reindex($indexer);

        self::assertSame(ReindexCommand::EXIT_CONTENT_NOT_INDEXED, $tester->getStatusCode());
        self::assertSame([1, 2, 3, 4, 6, 7, 8, 9], $indexer->indexed);
        self::assertStringContainsString('1 of 9 content items could not be indexed', $tester->getDisplay());
        self::assertStringContainsString("Content items not indexed: 5\n", $tester->getDisplay(true));
    }

    public function testErrorOfOneItemLeavesTheRestOfItsPortion(): void
    {
        $indexer = $this->createIndexer(broken: [5]);
        $tester = $this->reindex($indexer);

        self::assertSame(ReindexCommand::EXIT_CONTENT_NOT_INDEXED, $tester->getStatusCode());
        self::assertSame([1, 2, 3, 4, 6, 7, 8, 9], $indexer->indexed);
        self::assertStringContainsString("Content items not indexed: 5\n", $tester->getDisplay(true));
        self::assertSame(3, $indexer->commits);
    }

    public function testListedContent(): void
    {
        $indexer = $this->createIndexer(logged: [2], broken: [3]);
        $tester = $this->reindex($indexer, ['--content-ids' => '1,2,3,4']);

        self::assertSame(ReindexCommand::EXIT_CONTENT_NOT_INDEXED, $tester->getStatusCode());
        self::assertSame([1, 4], $indexer->indexed);
        self::assertStringContainsString("Content items not indexed: 2,3\n", $tester->getDisplay(true));
    }

    public function testNothingIndexedIsAFailure(): void
    {
        $tester = $this->reindex($this->createIndexer(logged: self::CONTENT_IDS));

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('9 of 9 content items could not be indexed', $tester->getDisplay());
    }

    public function testASearchEngineThatTakesNothingEndsTheCommand(): void
    {
        $indexer = $this->createIndexer(broken: self::CONTENT_IDS);
        try {
            $this->reindex($indexer, ['--iteration-count' => '9']);
            self::fail('The error of the search engine is expected');
        } catch (Error $e) {
            self::assertSame('Broken', $e->getMessage());
        }
        // Together, and then three on their own
        self::assertSame(4, $indexer->calls);
    }

    public function testSeveralProcessesTellWhatTheyCouldNotIndex(): void
    {
        // The first portion names an item, the second one ends without a word, the third one is fine
        file_put_contents($this->projectDir . '/bin/console', <<<'PHP'
            <?php
            $ids = implode(' ', $argv);
            if (str_contains($ids, '--content-ids=1,2,3')) {
                echo "Content items not indexed: 2\n";
                exit(3);
            }
            exit(str_contains($ids, '--content-ids=4,5,6') ? 255 : 0);
            PHP);

        $tester = $this->reindex($this->createIndexer(), ['--processes' => '2']);

        self::assertSame(ReindexCommand::EXIT_CONTENT_NOT_INDEXED, $tester->getStatusCode());
        self::assertStringContainsString('4 of 9 content items could not be indexed', $tester->getDisplay());
        self::assertStringContainsString("Content items not indexed: 2,4,5,6\n", $tester->getDisplay(true));
    }

    public function testAFailedProcessIsReportedWithItsError(): void
    {
        // The first one writes an error, the second one ends without a word, the third one is fine
        file_put_contents($this->projectDir . '/bin/console', <<<'PHP'
            <?php
            $ids = implode(' ', $argv);
            if (str_contains($ids, '--content-ids=1,2,3')) {
                file_put_contents(__DIR__ . '/number', (string)getmypid());
                echo str_repeat("a line before\n", 100);
                fwrite(STDERR, "The <info>container</info> is broken\n");
                echo "PHP Fatal error: the last line\n";
                exit(255);
            }
            exit(str_contains($ids, '--content-ids=4,5,6') ? 139 : 0);
            PHP);
        $logger = new class() extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            /**
             * @param array<string, mixed> $context
             */
            public function log(
                mixed $level,
                string | Stringable $message,
                array $context = []
            ): void {
                $this->messages[] = $level . ' ' . $message;
            }
        };

        $tester = $this->reindex($this->createIndexer(), ['--processes' => '2'], $logger);
        $display = $tester->getDisplay(true);
        $number = (string)file_get_contents($this->projectDir . '/bin/number');

        self::assertSame(ReindexCommand::EXIT_CONTENT_NOT_INDEXED, $tester->getStatusCode());
        self::assertStringContainsString("Process $number ended with exit code 255:\n", $display);
        self::assertStringContainsString("PHP Fatal error: the last line\n", $display);
        self::assertSame(39, substr_count($display, 'a line before'));
        self::assertMatchesRegularExpression('/^Process \d+ ended with exit code 139 \(.+\) and wrote nothing\.$/m', $display);
        self::assertStringContainsString("Content items not indexed: 1,2,3,4,5,6\n", $display);

        // All of it is in the log
        self::assertCount(2, $logger->messages);
        $message = implode("\n", preg_grep("/^error Process $number /", $logger->messages) ?: []);
        self::assertStringContainsString('The <info>container</info> is broken', $message);
        self::assertSame(100, substr_count($message, 'a line before'));
    }

    /**
     * @param int[] $logged items that the indexer only logs, as the ones of the platform do with an exception
     * @param int[] $broken items that end the indexer with an error of PHP
     */
    private function createIndexer(
        array $logged = [],
        array $broken = []
    ): FaultyIndexer {
        return new FaultyIndexer(
            new NullLogger(),
            self::createStub(PersistenceHandler::class),
            self::createStub(Connection::class),
            self::createStub(SearchHandler::class),
            $logged,
            $broken
        );
    }

    /**
     * @param array<string, string> $options
     */
    private function reindex(
        IncrementalIndexer $indexer,
        array $options = [],
        LoggerInterface $logger = new NullLogger()
    ): ApplicationTester {
        $gateway = self::createStub(IndexerGateway::class);
        $gateway->method('countAllContent')->willReturn(count(self::CONTENT_IDS));
        $gateway->method('getAllContent')->willReturnCallback(
            static function (int $portion): \Generator {
                yield from array_chunk(self::CONTENT_IDS, max(1, $portion));
            }
        );
        $configuration = self::createStub(RepositoryConfigurationProviderInterface::class);
        $configuration->method('getRepositoryConfig')->willReturn(['search' => ['engine' => 'test']]);

        $application = new Application();
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $application->setCatchErrors(false);
        $application->getDefinition()->addOption(new InputOption('siteaccess', null, InputOption::VALUE_OPTIONAL));
        $application->addCommand(new ReindexCommand(
            $indexer,
            self::createStub(LocationHandler::class),
            $gateway,
            $logger,
            'site',
            'prod',
            false,
            $this->projectDir,
            self::createStub(ContentIdListGeneratorStrategyInterface::class),
            $configuration
        ));
        $tester = new ApplicationTester($application);
        $tester->run(
            ['command' => 'exponential:reindex'] + $options + ['--processes' => '1', '--iteration-count' => '3'],
            ['interactive' => false]
        );

        return $tester;
    }
}
