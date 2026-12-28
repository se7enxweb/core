<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository\Parallel;

use Ibexa\Contracts\DoctrineSchema\Database\DatabasePlatformName;
use Ibexa\Contracts\DoctrineSchema\Database\DatabasePlatformResolver;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\Tests\Core\Repository\Parallel\ParallelProcessList;
use Ibexa\Tests\Integration\Core\Repository\BaseTestCase;
use Jenner\SimpleFork\Process;
use Throwable;

abstract class BaseParallelTestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->getRawDatabaseConnection();
        if (MongoDbDriver::getUrl($connection) !== null) {
            return;
        }
        $dbms = DatabasePlatformResolver::resolveName($connection->getDatabasePlatform());

        if ($dbms === DatabasePlatformName::SQLite) {
            self::markTestSkipped('Can not run parallel test on sqlite');
        }
    }

    protected function addParallelProcess(
        ParallelProcessList $list,
        callable $callback
    ): void {
        $connection = $this->getRawDatabaseConnection();
        if (MongoDbDriver::getUrl($connection) !== null) {
            // The extension opens connections of its own in a new process
            $list->addProcess(new Process(self::endWithProcess($callback)));

            return;
        }

        $process = new Process(self::endWithProcess(static function () use ($callback, $connection): void {
            $connection->executeQuery('SELECT 1');
            $callback();
            $connection->close();
        }));

        $list->addProcess($process);
    }

    protected function runParallelProcesses(ParallelProcessList $list): void
    {
        $connection = $this->getRawDatabaseConnection();
        $isSql = MongoDbDriver::getUrl($connection) === null;
        if ($isSql) {
            // @see https://www.php.net/manual/en/function.pcntl-fork.php#70721
            $connection->close();
        }

        foreach ($list as $process) {
            $process->start();
        }

        foreach ($list as $process) {
            $process->wait();
        }

        if ($isSql) {
            $connection->executeQuery('SELECT 1');
        }

        foreach ($list as $process) {
            self::assertSame(0, $process->errno(), 'A parallel process failed, its error was printed above');
        }
    }

    /**
     * An error must not leave the process: PHPUnit would catch it there and run all the other tests a second time.
     */
    private static function endWithProcess(callable $callback): callable
    {
        return static function () use ($callback): void {
            try {
                $callback();
            } catch (Throwable $e) {
                fwrite(STDERR, $e . PHP_EOL);
                exit(1);
            }
        };
    }
}
