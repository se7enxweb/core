<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository\Parallel;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Ibexa\Contracts\DoctrineSchema\Database\DatabasePlatformName;
use Ibexa\Contracts\DoctrineSchema\Database\DatabasePlatformResolver;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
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
        // The extension of MongoDB opens connections of its own in a new process
        $isSql = MongoDbDriver::getUrl($connection) === null;
        $process = new Process(self::endWithProcess(static function () use ($callback, $connection, $isSql): void {
            if ($isSql) {
                $connection->executeQuery('SELECT 1');
            }
            $callback();
            if ($isSql) {
                $connection->close();
            }
        }));

        $list->addProcess($process);
    }

    /**
     * @param (callable(Connection): void)|null $whileRunning called in this process while the others run
     */
    protected function runParallelProcesses(
        ParallelProcessList $list,
        ?callable $whileRunning = null
    ): void {
        $connection = $this->getRawDatabaseConnection();
        $isSql = MongoDbDriver::getUrl($connection) === null;
        if ($isSql) {
            // @see https://www.php.net/manual/en/function.pcntl-fork.php#70721
            $connection->close();
        }

        foreach ($list as $process) {
            $process->start();
        }

        try {
            if ($whileRunning !== null) {
                $whileRunning($connection);
            }
        } finally {
            foreach ($list as $process) {
                $process->wait();
            }
        }

        if ($isSql) {
            $connection->executeQuery('SELECT 1');
        }

        foreach ($list as $process) {
            self::assertFalse($process->ifSignal(), 'A parallel process was ended by a signal');
            self::assertSame(0, $process->errno(), 'A parallel process failed, its error was printed above');
        }
    }

    /**
     * @return array{resource, resource} what is written to the first one can be read from the second one
     */
    protected function createGate(): array
    {
        $gate = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($gate);

        return [$gate[0], $gate[1]];
    }

    /**
     * An error must not leave the process: PHPUnit would catch it there and run all the other tests a second time.
     */
    private static function endWithProcess(callable $callback): Closure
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

    /**
     * Waits until the given number of other connections is held up in an UPDATE of the given table.
     *
     * The caller holds a lock on the row they want to change, so none of them can get past that statement.
     */
    protected function waitForBlockedUpdates(
        Connection $connection,
        string $table,
        int $count
    ): bool {
        if (NamesMiddleware::isUsedBy($connection)) {
            // The server lists the statements as it gets them
            $table = (new ExponentialNames())->getStoredTable($table);
        }

        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            // Lists the connections of the own user, needs no further privilege
            $sql = 'SELECT COUNT(*) FROM information_schema.processlist'
                . " WHERE db = DATABASE() AND command <> 'Sleep' AND info LIKE :statement";
        } elseif ($platform instanceof PostgreSQLPlatform) {
            $sql = 'SELECT COUNT(*) FROM pg_stat_activity'
                . " WHERE datname = current_database() AND wait_event_type = 'Lock' AND query LIKE :statement";
        } else {
            // The list of connections needs special privileges on other databases
            sleep(5);

            return true;
        }

        $deadline = microtime(true) + 30;
        do {
            // PostgreSQL keeps one picture of the activity per transaction otherwise
            if ($platform instanceof PostgreSQLPlatform) {
                $connection->executeQuery('SELECT pg_stat_clear_snapshot()');
            }
            $blocked = (int)$connection->fetchOne($sql, ['statement' => 'UPDATE%' . $table . '%']);
            if ($blocked >= $count) {
                return true;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        return false;
    }
}
