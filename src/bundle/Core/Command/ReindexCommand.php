<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Bundle\Core\Command;

use DateTime;
use Doctrine\DBAL\Connection;
use Ibexa\Bundle\Core\Command\Indexer\ContentIdListGeneratorStrategyInterface;
use Ibexa\Contracts\Core\Container\ApiLoader\RepositoryConfigurationProviderInterface;
use Ibexa\Contracts\Core\Persistence\Content\Location\Handler;
use Ibexa\Contracts\Core\Search\Content\IndexerGateway;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;
use Ibexa\Core\Search\Common\IncrementalIndexer;
use Ibexa\Core\Search\Common\Indexer;
use Ibexa\Core\Search\Legacy\Content\Indexer as LegacySearchIndexer;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

use function count;

use const DIRECTORY_SEPARATOR;

#[AsCommand(
    name: 'exponential:reindex',
    description: 'Recreates or refreshes the search engine index',
    aliases: ['ibexa:reindex']
)]
class ReindexCommand extends Command
{
    private const string IBEXA_CLOUD_CONFIG_FILE = '/run/config.json';
    private const string LINUX_CPUINFO_FILE = '/proc/cpuinfo';

    /** The exit status when the index is complete except for some content items. */
    public const int EXIT_CONTENT_NOT_INDEXED = 3;

    /** A process that indexes a portion tells the one that started it with this line. */
    private const string FAILED_CONTENT_LINE = 'Content items not indexed: ';

    /** After so many errors without a single success, the search engine is at fault and not the content. */
    private const int MAX_ERRORS_AT_START = 3;

    /** In debug mode, the list of queries is emptied after so many items. */
    private const int ITEMS_PER_LIST_OF_QUERIES = 10;

    /** So much of what a failed process wrote is shown, the log has all of it. */
    private const int MAX_LINES_OF_A_FAILED_PROCESS = 40;

    /** @var Indexer|IncrementalIndexer */
    private $searchIndexer;

    /** @var string */
    private $phpPath;

    /** @var LoggerInterface */
    private $logger;

    /** @var string */
    private $siteaccess;

    /** @var string */
    private $env;

    /** @var bool */
    private $isDebug;

    /** @var string */
    private $projectDir;

    /** @var IndexerGateway */
    private $gateway;

    /** @var Handler */
    private $locationHandler;

    private ContentIdListGeneratorStrategyInterface $contentIdListGeneratorStrategy;

    public function __construct(
        Indexer $searchIndexer,
        Handler $locationHandler,
        IndexerGateway $gateway,
        LoggerInterface $logger,
        string $siteaccess,
        string $env,
        bool $isDebug,
        string $projectDir,
        ContentIdListGeneratorStrategyInterface $contentIdListGeneratorStrategy,
        private readonly RepositoryConfigurationProviderInterface $repositoryConfigurationProvider,
        ?string $phpPath = null,
        private readonly ?Connection $connection = null,
        private ?DebugDataHolder $debugDataHolder = null
    ) {
        $this->gateway = $gateway;
        $this->searchIndexer = $searchIndexer;
        $this->locationHandler = $locationHandler;
        $this->phpPath = $phpPath;
        $this->logger = $logger;
        $this->siteaccess = $siteaccess;
        $this->env = $env;
        $this->isDebug = $isDebug;
        $this->projectDir = $projectDir;
        $this->contentIdListGeneratorStrategy = $contentIdListGeneratorStrategy;

        parent::__construct();
    }

    /**
     * Initialize objects required by {@see execute()}.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    public function initialize(
        InputInterface $input,
        OutputInterface $output
    ): void {
        parent::initialize($input, $output);
        if ($input->hasOption('profile') && $input->getOption('profile')) {
            // Somebody wants to see the queries of this command
            $this->debugDataHolder = null;
        }
        if (!$this->searchIndexer instanceof Indexer) {
            throw new RuntimeException(
                sprintf(
                    'Found "%s" instead of Search Engine Indexer',
                    get_parent_class($this->searchIndexer)
                )
            );
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function configure(): void
    {
        $this
            ->addOption(
                'iteration-count',
                'c',
                InputOption::VALUE_OPTIONAL,
                'Number of objects to be indexed in a single iteration set to avoid using too much memory',
                50
            )->addOption(
                'no-commit',
                null,
                InputOption::VALUE_NONE,
                'Do not commit after each iteration'
            )->addOption(
                'no-purge',
                null,
                InputOption::VALUE_NONE,
                'Do not purge before indexing'
            )->addOption(
                'since',
                null,
                InputOption::VALUE_OPTIONAL,
                'Refresh changes since a time provided in any format understood by DateTime. Implies "no-purge", cannot be combined with "content-ids", "subtree", or "content-type"'
            )->addOption(
                'content-ids',
                null,
                InputOption::VALUE_OPTIONAL,
                'Comma-separated list of content ID\'s to refresh (deleted/updated/added). Implies "no-purge", cannot be combined with "since", "subtree", or "content-type"'
            )->addOption(
                'subtree',
                null,
                InputOption::VALUE_OPTIONAL,
                'Location ID whose subtree will be indexed (including the Location itself). Implies "no-purge", cannot be combined with "since", "content-ids", or "content-type"'
            )->addOption(
                'processes',
                null,
                InputOption::VALUE_OPTIONAL,
                'Number of child processes to run in parallel for iterations, if set to "auto" it will set to number of CPU cores -1, set to "1" or "0" to disable',
                'auto'
            )->addOption(
                'content-type',
                null,
                InputOption::VALUE_REQUIRED,
                'Content type identifier to refresh (deleted/updated/added). Implies "no-purge", cannot be combined with "since", "subtree", or "content-ids"'
            )->setHelp(
                <<<EOT
                    The command <info>%command.name%</info> indexes the current configured database in the configured search engine index.
                    
                    
                    Example usage:
                    - Refresh (add/update) index changes since yesterday:
                      <comment>exponential:reindex --since=yesterday</comment>
                      See: http://php.net/manual/en/datetime.formats.php
                    
                    - Refresh (add/update/remove) index on a set of content ID's:
                      <comment>exponential:reindex --content-ids=2,34,68</comment>
                    
                    - Refresh (add/update) index of a subtree for a single Location ID:
                      <comment>exponential:reindex --subtree=45</comment>
                    
                    - Refresh (add/update) index, disabling the use of child proccesses and initial purging,
                      and let search engine handle commits using auto commit:
                      <comment>exponential:reindex --no-purge --no-commit --processes=0</comment>
                
                EOT
            );
    }

    /**
     * @throws \Exception
     */
    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $commit = !$input->getOption('no-commit');
        $iterationCount = $input->getOption('iteration-count');
        $this->siteaccess = $input->getOption('siteaccess');
        if (!is_numeric($iterationCount) || (int) $iterationCount < 1) {
            throw new InvalidArgumentException('--iteration-count', "The value must be > 0, you provided '{$iterationCount}'");
        }

        if (\in_array($input->getOption('processes'), ['0', '1'])) {
            $io = new SymfonyStyle($input, $output);
            $xdebugState = \extension_loaded('xdebug') ? 'enabled' : 'disabled';
            $memoryLimit = ini_get('memory_limit');

            $io->warning(<<<EOT
                It's not recommended to run this command in a single process mode with a large dataset!

                For optimal performance, before running this command, make sure that:
                - the xdebug extension is disabled (you have it $xdebugState),
                - you're running the command in "prod" environment (default: dev), 
                - memory limit for big databases is set to "-1" or an adequately high value (your value: $memoryLimit),
                - --iteration-count is low enough (default: 50),
                - number of processes for parallel batch operations is high enough (default: 'auto' is a good choice).
            EOT);

            if (!$io->confirm('Continue?')) {
                return self::SUCCESS;
            }
        }

        $output->writeln(
            sprintf(
                'Re-indexing started for search engine: %s',
                $this->getSearchEngineAlias()
            )
        );
        $output->writeln('');

        return $this->indexIncrementally($input, $output, $iterationCount, $commit);
    }

    /**
     * @throws \Exception
     */
    protected function indexIncrementally(
        InputInterface $input,
        OutputInterface $output,
        int $iterationCount,
        bool $commit
    ): int {
        if ($contentIds = $input->getOption('content-ids')) {
            $contentIds = explode(',', $contentIds);
            $output->writeln(sprintf(
                'Indexing list of content ID\'s (%s)' . ($commit ? ', with commit' : ''),
                count($contentIds)
            ));

            $contentIds = array_map('intval', $contentIds);

            return $this->finish($output, $this->indexPortion($contentIds, $commit), count($contentIds));
        }

        if ($since = $input->getOption('since')) {
            $count = $this->gateway->countContentSince(new DateTime($since));
            $batchList = $this->gateway->getContentSince(new DateTime($since), $iterationCount);
            $purge = false;
        } elseif ($locationId = (int) $input->getOption('subtree')) {
            $location = $this->locationHandler->load($locationId);
            $count = $this->gateway->countContentInSubtree($location->pathString);
            $batchList = $this->gateway->getContentInSubtree($location->pathString, $iterationCount);
            $purge = false;
        } elseif (!empty($input->getOption('content-type'))) {
            $batchList = $this->contentIdListGeneratorStrategy->getBatchList($input, $iterationCount);
            $count = $batchList->getCount();
            $purge = $this->contentIdListGeneratorStrategy->shouldPurgeIndex($input);
        } else {
            $count = $this->gateway->countAllContent();
            $batchList = $this->gateway->getAllContent($iterationCount);
            $purge = !$input->getOption('no-purge');
        }

        if (!$count) {
            $output->writeln('<error>Could not find any items to index, aborting.</error>');

            return self::FAILURE;
        }

        $iterations = ceil($count / $iterationCount);
        $processes = $input->getOption('processes');
        $processCount = $processes === 'auto' ? $this->getAutoProcessCount() : (int) $processes;
        $processCount = min($iterations, $processCount);
        $processMessage = $processCount > 1 ? "using $processCount parallel child processes" : 'using a single (current) process';

        if ($purge) {
            $output->writeln('Purging index...');
            $this->searchIndexer->purge();

            $output->writeln(
                "<info>Re-creating index for {$count} items across $iterations iteration(s), $processMessage:</info>"
            );
        } else {
            $output->writeln(
                "<info>Refreshing index for {$count} items across $iterations iteration(s), $processMessage:</info>"
            );
        }

        $progress = new ProgressBar($output);
        $progress->setFormat('very_verbose');
        $progress->start($iterations);

        $failedContentIds = [];
        if ($processCount > 1) {
            $failedContentIds = $this->runParallelProcess(
                $output,
                $progress,
                $batchList,
                (int)$processCount,
                $commit
            );
        } else {
            // if we only have one process, or less iterations to warrant running several, we index it all inline
            foreach ($batchList as $contentIds) {
                array_push($failedContentIds, ...$this->indexPortion($contentIds, $commit));
                $progress->advance(1);
            }
        }

        $progress->finish();
        $output->writeln('');
        $output->writeln('Finished re-indexing');
        $output->writeln('');
        // clear leftover progress bar parts
        $progress->clear();

        return $this->finish($output, $failedContentIds, $count);
    }

    /**
     * One faulty item must not keep the others of its portion out of the index.
     *
     * In debug mode, Doctrine keeps every query with its parameters and its backtrace for the
     * profiler. With a few hundred items this list takes a gigabyte, so it is emptied on the
     * way, unless the option --profile asks for it.
     *
     * @param int[] $contentIds
     *
     * @return int[] the items that could not be indexed
     *
     * @throws Throwable when the search engine takes nothing at all
     */
    private function indexPortion(
        array $contentIds,
        bool $commit
    ): array {
        /** @var IncrementalIndexer $indexer */
        $indexer = $this->searchIndexer;
        $contentIds = array_values($contentIds);
        try {
            if ($this->debugDataHolder === null) {
                $indexer->updateSearchIndex($contentIds, $commit);
            } else {
                foreach (array_chunk($contentIds, self::ITEMS_PER_LIST_OF_QUERIES) as $someContentIds) {
                    $indexer->updateSearchIndex($someContentIds, false);
                    $this->debugDataHolder->reset();
                }
                if ($commit) {
                    $indexer->updateSearchIndex([], true);
                }
            }

            return $indexer->takeFailedContentIds();
        } catch (Throwable $e) {
            $this->logger->warning(sprintf(
                'Indexing %d content items together failed, they are indexed one by one: %s',
                count($contentIds),
                $e->getMessage()
            ));
            $indexer->takeFailedContentIds();
        }

        $failedContentIds = [];
        $errors = 0;
        foreach ($contentIds as $position => $contentId) {
            try {
                $indexer->updateSearchIndex([$contentId], false);
                array_push($failedContentIds, ...$indexer->takeFailedContentIds());
            } catch (Throwable $e) {
                if (++$errors === self::MAX_ERRORS_AT_START && $position === $errors - 1) {
                    throw $e;
                }
                $this->logger->error('Unable to index the content', [
                    'contentId' => $contentId,
                    'error' => $e->getMessage(),
                    'exception' => $e,
                ]);
                $failedContentIds[] = $contentId;
            }
            $this->debugDataHolder?->reset();
        }
        if ($commit) {
            $indexer->updateSearchIndex([], true);
        }

        return $failedContentIds;
    }

    /**
     * @param int[] $failedContentIds
     */
    private function finish(
        OutputInterface $output,
        array $failedContentIds,
        int $count
    ): int {
        if ($failedContentIds === []) {
            return self::SUCCESS;
        }

        sort($failedContentIds);
        $output->writeln(sprintf(
            '<error>%d of %d content items could not be indexed, searches do not find them. The log has the errors.</error>',
            count($failedContentIds),
            $count
        ));
        $output->writeln(self::FAILED_CONTENT_LINE . implode(',', $failedContentIds));

        return count($failedContentIds) < $count ? self::EXIT_CONTENT_NOT_INDEXED : self::FAILURE;
    }

    /**
     * @param iterable<int, array<int>> $results
     *
     * @return \Generator<int, array<int>>
     */
    private function buildGenerator(iterable $results): \Generator
    {
        yield from $results;
    }

    /**
     * @param iterable<int, array<int>> $batchList
     *
     * @return int[] the content items that could not be indexed
     *
     * @throws \Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException
     */
    private function runParallelProcess(
        OutputInterface $output,
        ProgressBar $progress,
        iterable $batchList,
        int $processCount,
        bool $commit
    ): array {
        $failedContentIds = [];
        /** @var array<int, int[]> $portions */
        $portions = [];
        /** @var array<int, int|null> $processIds */
        $processIds = [];
        $generator = $this->buildGenerator($batchList);
        /** @var Process[]|null[] $processes */
        $processes = array_fill(0, $processCount, null);
        do {
            /** @var Process $process */
            foreach ($processes as $key => $process) {
                if ($process !== null && $process->isRunning()) {
                    continue;
                }

                if ($process !== null) {
                    // One of the processes just finished, so we increment progress bar
                    $progress->advance(1);

                    if (!$process->isSuccessful()) {
                        array_push($failedContentIds, ...$this->getFailedContentIds($process, $portions[$key]));
                        $progress->clear();
                        $this->reportFailedProcess($output, $process, $processIds[$key]);
                        $progress->display();
                    }
                }

                if (!$generator->valid()) {
                    unset($processes[$key]);
                    continue;
                }

                $portions[$key] = $generator->current();
                $processes[$key] = $this->getPhpProcess($portions[$key], $commit);
                $processes[$key]->start();
                $processIds[$key] = $processes[$key]->getPid();
                $generator->next();
            }

            if (!empty($processes)) {
                sleep(1);
            }
        } while (!empty($processes));

        return $failedContentIds;
    }

    /**
     * A process can end before it has a log, so what it wrote is shown here as well.
     */
    private function reportFailedProcess(
        OutputInterface $output,
        Process $process,
        ?int $processId
    ): void {
        $exitCode = (int)$process->getExitCode();
        $message = sprintf(
            'Process %s ended with exit code %d%s',
            $processId ?? '(number unknown)',
            $exitCode,
            isset(Process::$exitCodes[$exitCode]) ? ' (' . Process::$exitCodes[$exitCode] . ')' : ''
        );
        // PHP writes a fatal error to either of them, depending on its settings
        $text = trim(trim($process->getErrorOutput()) . "\n" . trim($process->getOutput()));
        $this->logger->error($message . ($text === '' ? '' : ': ' . $text));

        $output->writeln('');
        $output->writeln('<error>' . $message . ($text === '' ? ' and wrote nothing.' : ':') . '</error>');
        if ($text !== '') {
            $lines = array_slice(explode("\n", $text), -self::MAX_LINES_OF_A_FAILED_PROCESS);
            $output->writeln($lines, OutputInterface::OUTPUT_RAW);
        }
    }

    /**
     * @param int[] $portion
     *
     * @return int[] the whole portion when the process ended before it could tell
     */
    private function getFailedContentIds(
        Process $process,
        array $portion
    ): array {
        $line = '/^' . preg_quote(self::FAILED_CONTENT_LINE, '/') . '([\d,]+)\s*$/m';
        if (preg_match($line, $process->getOutput(), $match) !== 1) {
            return $portion;
        }

        return array_map('intval', explode(',', $match[1]));
    }

    /**
     * @param int[] $contentIds
     *
     * @throws \Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException
     */
    private function getPhpProcess(
        array $contentIds,
        bool $commit
    ): Process {
        if (empty($contentIds)) {
            throw new InvalidArgumentException('--content-ids', '$contentIds cannot be empty');
        }

        $consolePath = file_exists(sprintf('%s/bin/console', $this->projectDir)) ? sprintf('%s/bin/console', $this->projectDir) : sprintf('%s/app/console', $this->projectDir);
        $subProcessArgs = [
            $this->getPhpPath(),
            $consolePath,
            'exponential:reindex',
            '--content-ids=' . implode(',', $contentIds),
            '--env=' . $this->env,
        ];
        if ($this->siteaccess) {
            $subProcessArgs[] = '--siteaccess=' . $this->siteaccess;
        }
        if (!$this->isDebug) {
            $subProcessArgs[] = '--no-debug';
        }
        if (!$commit) {
            $subProcessArgs[] = '--no-commit';
        }

        $process = new Process($subProcessArgs);
        $process->setTimeout(null);

        return $process;
    }

    /**
     * @return string
     */
    private function getPhpPath()
    {
        if ($this->phpPath) {
            return $this->phpPath;
        }

        $phpFinder = new PhpExecutableFinder();
        $this->phpPath = $phpFinder->find();
        if (!$this->phpPath) {
            throw new RuntimeException(
                'The php executable could not be found. It is needed for executing parallel subprocesses, so add it to your PATH environment variable and try again'
            );
        }

        return $this->phpPath;
    }

    /**
     * @return int
     */
    private function getNumberOfCPUCores(): int
    {
        $cores = 1;
        if (isset($_SERVER['PLATFORM_BRANCH']) && is_readable(self::IBEXA_CLOUD_CONFIG_FILE) && is_file(self::IBEXA_CLOUD_CONFIG_FILE)) {
            // Ibexa Cloud: read #cpus from config
            $configJsonEncoded = file_get_contents(self::IBEXA_CLOUD_CONFIG_FILE);
            if ($configJsonEncoded === false) {
                return 1;
            }
            $configJson = json_decode($configJsonEncoded);
            $cores = isset($configJson->info->limits->cpu) ? max(1, (int) ($configJson->info->limits->cpu)) : 1;
        } elseif (is_readable(self::LINUX_CPUINFO_FILE) && is_file(self::LINUX_CPUINFO_FILE)) {
            // Linux (and potentially Windows with linux sub systems)
            $cpuinfo = file_get_contents(self::LINUX_CPUINFO_FILE);
            preg_match_all('/^processor/m', $cpuinfo, $matches);
            $cores = count($matches[0]);
        } elseif (DIRECTORY_SEPARATOR === '\\') {
            // Windows
            if (($process = @popen('wmic cpu get NumberOfCores', 'rb')) !== false) {
                fgets($process);
                $cores = (int) fgets($process);
                pclose($process);
            }
        } elseif (($process = @popen('sysctl -a', 'rb')) !== false) {
            // *nix (Linux, BSD and Mac)
            $output = stream_get_contents($process);
            if (preg_match('/hw.ncpu: (\d+)/', $output, $matches)) {
                $cores = (int) $matches[1][0];
            }
            pclose($process);
        }

        return $cores;
    }

    /**
     * @throws \Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException
     */
    /**
     * Number of child processes for --processes=auto: the number of CPU cores - 1.
     *
     * One process when the legacy search engine writes the index into a database that takes one
     * writer at a time (SQLite). Every
     * child process writes to the same database file, which takes one writer at a time, so the
     * children spend their time waiting for each other's write lock (the media demo's 290 items
     * took over two minutes with three children, and more than the installer's 300 second limit
     * in a larger project, against seconds in one process). An explicit --processes is kept.
     *
     * One process on MongoDB, too: there the children would wait for each other at the documents of the words.
     */
    private function getAutoProcessCount(): int
    {
        if ($this->connection !== null
            && $this->searchIndexer instanceof LegacySearchIndexer
            && (
                ConnectionProvider::isMongoDb($this->connection)
                || !DatabaseCapabilitiesResolver::resolve($this->connection->getDatabasePlatform())->supportsParallelWriters()
            )
        ) {
            return 1;
        }

        return $this->getNumberOfCPUCores() - 1;
    }

    private function getSearchEngineAlias(): string
    {
        if ($this->searchIndexer instanceof IncrementalIndexer) {
            return $this->searchIndexer->getName();
        }

        $repositoryConfig = $this->repositoryConfigurationProvider->getRepositoryConfig();
        $searchEngineAlias = $repositoryConfig['search']['engine'] ?? null;

        if (null === $searchEngineAlias) {
            throw new RuntimeException(
                sprintf(
                    '"%s" repository has no search engine configured',
                    $this->repositoryConfigurationProvider->getCurrentRepositoryAlias()
                )
            );
        }

        return $searchEngineAlias;
    }
}
