<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command;

use Doctrine\Bundle\DoctrineBundle\ConnectionFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\Core\Command\Indexer\ContentIdListGeneratorStrategyInterface;
use Ibexa\Bundle\Core\Command\ReindexCommand;
use Ibexa\Contracts\Core\Container\ApiLoader\RepositoryConfigurationProviderInterface;
use Ibexa\Contracts\Core\Persistence\Content\Location\Handler;
use Ibexa\Contracts\Core\Search\Content\IndexerGateway;
use Ibexa\Core\Search\Common\Indexer;
use Ibexa\Core\Search\Legacy\Content\Indexer as LegacySearchIndexer;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbConnectionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

/**
 * With --processes=auto, exponential:reindex runs in one process when the legacy search engine
 * writes its index into an SQLite database: parallel child processes all wait for the write lock
 * of the one database file, and the reindex of the media demo ran past the installer's 300 second
 * limit in the Exponential Platform Nexus project.
 */
#[CoversClass(ReindexCommand::class)]
#[RequiresPhpExtension('pdo_sqlite')]
final class ReindexCommandProcessCountTest extends TestCase
{
    public function testLegacySearchOnSqliteUsesOneProcess(): void
    {
        $command = $this->createCommand(
            $this->createMock(LegacySearchIndexer::class),
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])
        );

        self::assertSame(1, $this->getAutoProcessCount($command));
    }

    public function testLegacySearchOnMongoDbUsesOneProcess(): void
    {
        $command = $this->createCommand(
            $this->createMock(LegacySearchIndexer::class),
            $this->createMongoDbConnection()
        );

        self::assertSame(1, $this->getAutoProcessCount($command));
    }

    public function testOtherSearchEnginesOnMongoDbKeepTheParallelChildProcesses(): void
    {
        $command = $this->createCommand($this->createMock(Indexer::class), $this->createMongoDbConnection());

        self::assertSame($this->getCpuBasedCount($command), $this->getAutoProcessCount($command));
    }

    public function testOtherSearchEnginesOnSqliteKeepTheParallelChildProcesses(): void
    {
        $command = $this->createCommand(
            $this->createMock(Indexer::class),
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])
        );

        self::assertSame($this->getCpuBasedCount($command), $this->getAutoProcessCount($command));
    }

    public function testWithoutAConnectionTheCountComesFromTheCpuCores(): void
    {
        $command = $this->createCommand($this->createMock(LegacySearchIndexer::class), null);

        self::assertSame($this->getCpuBasedCount($command), $this->getAutoProcessCount($command));
    }

    /**
     * No server is asked.
     */
    private function createMongoDbConnection(): Connection
    {
        return (new MongoDbConnectionFactory(new ConnectionFactory()))
            ->createConnection(['url' => 'mongodb://127.0.0.1:1/site']);
    }

    private function createCommand(
        Indexer $indexer,
        ?Connection $connection
    ): ReindexCommand {
        return new ReindexCommand(
            $indexer,
            $this->createMock(Handler::class),
            $this->createMock(IndexerGateway::class),
            new NullLogger(),
            'site',
            'prod',
            false,
            sys_get_temp_dir(),
            $this->createMock(ContentIdListGeneratorStrategyInterface::class),
            $this->createMock(RepositoryConfigurationProviderInterface::class),
            null,
            $connection
        );
    }

    private function getAutoProcessCount(ReindexCommand $command): int
    {
        return (new ReflectionMethod($command, 'getAutoProcessCount'))->invoke($command);
    }

    private function getCpuBasedCount(ReindexCommand $command): int
    {
        return (new ReflectionMethod($command, 'getNumberOfCPUCores'))->invoke($command) - 1;
    }
}
