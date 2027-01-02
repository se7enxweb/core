<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Databases;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DoctrineException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Ibexa\Contracts\Core\Persistence\Content\Type\Handler as ContentTypeHandler;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\TransformationProcessor;
use Ibexa\Core\Search\Legacy\Content\FullTextData;
use Ibexa\Core\Search\Legacy\Content\FullTextValue;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Gateway\DoctrineDatabase;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Repository\SearchIndex;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Two processes write to the search index at the same time, and the database makes one of them give up.
 */
#[CoversClass(DoctrineDatabase::class)]
final class SearchIndexDeadlockTest extends TestCase
{
    private const string PURPOSE = 'deadlock';

    /** The database chooses who gives up. The test needs the process that fills the index. */
    private const int MAX_ATTEMPTS = 5;

    private const int STATUS_OTHER_PROCESS_GAVE_UP = 2;

    /** One for each time the item is indexed: its old words are read first */
    private int $readings = 0;

    /** Called after the old words were read for the first time */
    private ?Closure $onFirstReading = null;

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEnginesWithRowLocks(): iterable
    {
        $engines = [];
        foreach (self::provideEngines() as $name => $arguments) {
            // SQLite has one writer at a time
            if (!TestDatabase::get($arguments[0], self::PURPOSE)->isSqlite()) {
                $engines[$name] = $arguments;
            }
        }

        // PHPUnit takes a provider without data for an error: the tests say that they are skipped, see createIndex()
        return $engines ?: ['no database with row locks' => ['']];
    }

    #[DataProvider('provideEnginesWithRowLocks')]
    public function testItemIsIndexedInSpiteOfDeadlock(string $engine): void
    {
        $connection = $this->createIndex($engine);
        $gateway = $this->createGateway($connection);
        $setting = self::getSnapshotIsolation($connection);

        $error = $this->runIntoDeadlock($engine, $connection, function () use ($gateway): void {
            $this->readings = 0;
            $gateway->index(self::createItem(1, 'aaa zzz'));
        });

        if ($error !== null) {
            self::fail('The item is not in the index: ' . $error->getMessage());
        }
        self::assertSame(2, $this->readings, 'Without a deadlock the test shows nothing.');
        self::assertSame($setting, self::getSnapshotIsolation($connection));
        self::assertSame(0, $connection->getTransactionNestingLevel());
        $this->assertIndex($connection, [1 => ['aaa', 'zzz']]);

        $gateway->index(self::createItem(2, 'aaa new'));
        self::assertSame(0, $connection->getTransactionNestingLevel());
        $this->assertIndex($connection, [1 => ['aaa', 'zzz'], 2 => ['aaa', 'new']]);
    }

    /**
     * What the caller changed before is gone, so only the caller can start again.
     */
    #[DataProvider('provideEnginesWithRowLocks')]
    public function testItemInTransactionOfCallerIsNotRepeated(string $engine): void
    {
        $connection = $this->createIndex($engine);
        $gateway = $this->createGateway($connection);

        $error = $this->runIntoDeadlock($engine, $connection, function () use ($connection, $gateway): void {
            $this->readings = 0;
            $connection->beginTransaction();
            $connection->insert('ibexa_search_word', ['word' => 'caller', 'object_count' => 1]);
            $gateway->index(self::createItem(1, 'aaa zzz'));
        }, function (Throwable $error) use ($engine, $connection): void {
            $this->endTransactionOfCaller($engine, $connection, $error);
        });
        self::assertNotNull($error);

        $gateway->index(self::createItem(2, 'aaa new'));
        $reader = $this->reconnect($engine);
        $this->assertIndex($reader, [2 => ['aaa', 'new']]);
        self::assertSame(0, (int)$reader->fetchOne("SELECT COUNT(*) FROM ibexa_search_word WHERE word = 'caller'"));
    }

    /**
     * Another connection changes a word and saves it, after this transaction has begun to read. By default MariaDB refuses
     * to change the word then, since 11.6.2. The index has to change it at the first try, as on every other database.
     */
    #[DataProvider('provideEnginesWithRowLocks')]
    public function testItemIsIndexedWhenAWordHasChanged(string $engine): void
    {
        $connection = $this->createIndex($engine);
        $gateway = $this->createGateway($connection);
        $this->resetWords($this->reconnect($engine));
        $this->changeWordsAfterFirstReading($engine);
        $setting = self::getSnapshotIsolation($connection);

        $gateway->index(self::createItem(1, 'aaa zzz'));

        self::assertSame(1, $this->readings);
        self::assertSame($setting, self::getSnapshotIsolation($connection));
        self::assertSame(0, $connection->getTransactionNestingLevel());
        $gateway->index(self::createItem(2, 'aaa new'));
        $this->assertIndex($this->reconnect($engine), [1 => ['aaa', 'zzz'], 2 => ['aaa', 'new']]);
    }

    #[DataProvider('provideEnginesWithRowLocks')]
    public function testSettingOfConnectionIsTheSameAfterError(string $engine): void
    {
        $connection = $this->createIndex($engine);
        $settings = self::getSnapshotIsolation($connection) === null ? [null] : ['ON', 'OFF'];

        foreach ($settings as $setting) {
            if ($setting !== null) {
                $connection->executeStatement("SET SESSION innodb_snapshot_isolation = $setting");
            }
            $during = null;
            $this->onFirstReading = static function () use ($connection, &$during): void {
                $during = self::getSnapshotIsolation($connection);
                throw new LogicException('Not an error of the database');
            };
            try {
                $this->createGateway($connection)->index(self::createItem(1, 'aaa zzz'));
                self::fail('The error must reach the caller.');
            } catch (LogicException) {
            }
            self::assertSame($setting === null ? null : 'OFF', $during);
            self::assertSame($setting, self::getSnapshotIsolation($connection));
            self::assertSame(0, $connection->getTransactionNestingLevel());
        }
    }

    /**
     * MariaDB has ended the whole transaction, not only the statement: nothing of the caller may be saved, and only the
     * caller can start again.
     */
    #[DataProvider('provideEnginesWithRowLocks')]
    public function testItemInTransactionOfCallerIsNotRepeatedWhenAWordHasChanged(string $engine): void
    {
        $connection = $this->createIndex($engine);
        $gateway = $this->createGateway($connection);
        $this->resetWords($this->reconnect($engine));
        $this->changeWordsAfterFirstReading($engine);
        $setting = self::getSnapshotIsolation($connection);

        $connection->beginTransaction();
        $connection->insert('ibexa_search_word', ['word' => 'caller', 'object_count' => 1]);
        $error = null;
        try {
            $gateway->index(self::createItem(1, 'aaa zzz'));
        } catch (DriverException $error) {
        }

        self::assertSame(1, $this->readings);
        self::assertSame(1, $connection->getTransactionNestingLevel(), 'Only the transaction of the caller is left.');
        if ($setting !== 'ON') {
            self::assertNull($error);
            $connection->commit();
            $this->assertIndex($this->reconnect($engine), [1 => ['aaa', 'zzz']]);

            return;
        }

        self::assertNotNull($error);
        self::assertSame(1020, $error->getCode(), $error->getMessage());
        self::assertSame($setting, self::getSnapshotIsolation($connection));
        self::assertSame(0, (int)$connection->fetchOne('SELECT @@in_transaction'), 'The server has ended the transaction.');
        try {
            $connection->commit();
            self::fail('The caller must not be able to save a part of its changes.');
        } catch (DoctrineException) {
        }
        try {
            $connection->rollBack();
        } catch (DoctrineException) {
            // The database has ended it already
        }
        self::assertSame(0, $connection->getTransactionNestingLevel());

        $gateway->index(self::createItem(2, 'aaa new'));
        $reader = $this->reconnect($engine);
        $this->assertIndex($reader, [2 => ['aaa', 'new']]);
        self::assertSame(0, (int)$reader->fetchOne("SELECT COUNT(*) FROM ibexa_search_word WHERE word = 'caller'"));
    }

    private function changeWordsAfterFirstReading(string $engine): void
    {
        $this->readings = 0;
        $other = $this->reconnect($engine);
        $ids = $other->fetchFirstColumn("SELECT id FROM ibexa_search_word WHERE word IN ('aaa', 'zzz')");
        self::assertCount(2, $ids);
        $this->onFirstReading = static function () use ($other, $ids): void {
            // By their IDs: a search for the words could wait for the row that the caller has added
            foreach ($ids as $id) {
                $other->executeStatement('UPDATE ibexa_search_word SET object_count = object_count + 100 WHERE id = ?', [$id]);
            }
            $other->close();
        };
    }

    /**
     * @return string|null "ON" when MariaDB refuses to change a row that another transaction has changed meanwhile, null on
     *         a server without the variable
     */
    private static function getSnapshotIsolation(Connection $connection): ?string
    {
        if (!$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return null;
        }
        $variable = $connection->fetchNumeric("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'");

        return $variable === false ? null : $variable[1];
    }

    private function endTransactionOfCaller(
        string $engine,
        Connection $connection,
        Throwable $error
    ): void {
        self::assertSame(DeadlockException::class, $error::class, 'Another error hides the one of the database: ' . $error->getMessage());
        self::assertSame(1, $this->readings);
        self::assertSame(1, $connection->getTransactionNestingLevel(), 'Only the transaction of the caller is left.');
        $database = TestDatabase::get($engine, self::PURPOSE);
        if ($database->isMySql() || $database->isSqlServer()) {
            // They end the whole transaction. PostgreSQL and Oracle keep what the caller changed before the item.
            try {
                $connection->commit();
                self::fail('The caller must not be able to save a part of its changes.');
            } catch (DoctrineException) {
            }
        }
        if ($connection->isTransactionActive()) {
            try {
                $connection->rollBack();
            } catch (DoctrineException) {
                // The database has ended it already
            }
        }
        self::assertSame(0, $connection->getTransactionNestingLevel());
    }

    private function createIndex(string $engine): Connection
    {
        if ($engine === '') {
            self::markTestSkipped('This needs a database with more than one writer at a time, and only SQLite is tested.');
        }
        $database = $this->createDatabase($engine, self::PURPOSE);
        $this->useDatabase($database->url);
        $this->install();
        $connection = $database->connect();
        if ($database->isPostgreSql()) {
            $connection->executeStatement("SET deadlock_timeout = '4s'");
        } elseif ($database->isSqlServer()) {
            $connection->executeStatement('SET DEADLOCK_PRIORITY LOW');
        }

        return $connection;
    }

    private function reconnect(string $engine): Connection
    {
        return TestDatabase::get($engine, self::PURPOSE)->connect();
    }

    /**
     * @param callable(): void $change
     * @param (callable(Throwable): void)|null $afterError called before the other process is awaited: on Oracle it goes
     *        on only when the whole transaction of this one has ended, a rollback to a savepoint is not enough
     *
     * @return Throwable|null what the change ended with, when this process was the one to give up
     */
    private function runIntoDeadlock(
        string $engine,
        Connection $connection,
        callable $change,
        ?callable $afterError = null
    ): ?Throwable {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; ++$attempt) {
            $this->resetWords($this->reconnect($engine));
            $other = new Process([PHP_BINARY, __DIR__ . '/hold-search-word.php', $engine, self::PURPOSE]);
            $other->setTimeout(120);
            $other->start();
            $other->waitUntil(static fn (string $type, string $text): bool => str_contains($text, 'holds zzz'));
            self::assertTrue($other->isRunning(), $other->getErrorOutput() . $other->getOutput());

            $error = null;
            try {
                $change();
            } catch (Throwable $e) {
                $error = $e;
            }
            if ($error !== null && $afterError !== null) {
                $afterError($error);
            }
            $status = $other->wait();
            if ($status === 0) {
                return $error;
            }
            self::assertSame(self::STATUS_OTHER_PROCESS_GAVE_UP, $status, $other->getErrorOutput() . $other->getOutput());
            while ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }

        self::fail('The database never chose this process to give up.');
    }

    private function resetWords(Connection $connection): void
    {
        $connection->executeStatement('DELETE FROM ibexa_search_object_word_link');
        $connection->executeStatement('DELETE FROM ibexa_search_word');
        // In this order: the indexer changes "aaa" before it waits for "zzz"
        foreach (['aaa', 'zzz'] as $word) {
            $connection->insert('ibexa_search_word', ['word' => $word, 'object_count' => 1]);
        }
        $connection->close();
    }

    /**
     * @param array<int, list<string>> $expected words by content item
     */
    private function assertIndex(
        Connection $connection,
        array $expected
    ): void {
        $words = [];
        $rows = $connection->fetchAllNumeric(
            'SELECT l.contentobject_id, w.word FROM ibexa_search_object_word_link l '
            . 'INNER JOIN ibexa_search_word w ON w.id = l.word_id ORDER BY l.contentobject_id, l.placement'
        );
        foreach ($rows as [$contentId, $word]) {
            $words[(int)$contentId][] = $word;
        }
        self::assertSame($expected, $words);

        // 1 from the beginning, 100 from the other process, and 1 for each item
        $counts = $connection->fetchAllKeyValue("SELECT word, object_count FROM ibexa_search_word WHERE word IN ('aaa', 'zzz')");
        foreach (['aaa', 'zzz'] as $word) {
            $items = count(array_filter($expected, static fn (array $words): bool => in_array($word, $words, true)));
            self::assertSame(101 + $items, (int)$counts[$word], "Number of items with $word");
        }
    }

    private function createGateway(Connection $connection): DoctrineDatabase
    {
        $searchIndex = new class($connection, function (): void {
            ++$this->readings;
            $onFirstReading = $this->onFirstReading;
            $this->onFirstReading = null;
            if ($onFirstReading !== null) {
                $onFirstReading();
            }
        }) extends SearchIndex {
            public function __construct(
                Connection $connection,
                private readonly Closure $onReading
            ) {
                parent::__construct($connection);
            }

            /**
             * @return mixed[]
             */
            public function getContentObjectWords(int $contentId): array
            {
                $words = parent::getContentObjectWords($contentId);
                ($this->onReading)();

                return $words;
            }
        };
        $transformationProcessor = self::createStub(TransformationProcessor::class);
        $transformationProcessor->method('transform')->willReturnArgument(0);
        $transformationProcessor->method('transformByGroup')->willReturnArgument(0);

        return new DoctrineDatabase(
            $connection,
            self::createStub(ContentTypeHandler::class),
            $transformationProcessor,
            $searchIndex,
            self::createStub(MaskGenerator::class),
            ['commands' => []]
        );
    }

    private static function createItem(
        int $id,
        string $text
    ): FullTextData {
        return new FullTextData([
            'id' => $id,
            'contentTypeId' => 1,
            'sectionId' => 1,
            'published' => 1,
            'values' => [
                new FullTextValue([
                    'fieldDefinitionId' => 1,
                    'fieldDefinitionIdentifier' => 'name',
                    'languageCode' => 'eng-GB',
                    'value' => $text,
                    'isMainAndAlwaysAvailable' => true,
                    'transformationRules' => [],
                    'splitFlag' => true,
                ]),
            ],
        ]);
    }
}
