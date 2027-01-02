<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Search\Legacy\Content\WordIndexer\Gateway;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDOConnection;
use Doctrine\DBAL\Driver\PDOSqlite\Driver as SQLiteDriver;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DoctrineException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\MySqlPlatform;
use Error;
use Ibexa\Contracts\Core\Persistence\Content\Type\Handler as ContentTypeHandler;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\TransformationProcessor;
use Ibexa\Core\Search\Legacy\Content\FullTextData;
use Ibexa\Core\Search\Legacy\Content\FullTextValue;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Gateway\DoctrineDatabase;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Repository\SearchIndex;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\Search\Legacy\Content\WordIndexer\Gateway\DoctrineDatabase
 * @covers \Ibexa\Core\Search\Legacy\Content\WordIndexer\Repository\SearchIndex
 */
final class DoctrineDatabaseTest extends TestCase
{
    private Connection $connection;

    /** @var string[] */
    private array $settingStatements = [];

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['url' => 'sqlite:///:memory:']);
    }

    /**
     * @return iterable<string, array{string, callable(DoctrineDatabase): void}>
     */
    public static function providerForTestFailureRollsBackTransaction(): iterable
    {
        yield 'remove: reading content words fails' => [
            'getContentObjectWords',
            static function (DoctrineDatabase $gateway): void {
                $gateway->remove(1);
            },
        ];

        yield 'index: removing the previous entry fails' => [
            'getContentObjectWords',
            static function (DoctrineDatabase $gateway): void {
                $gateway->index(self::createFullTextData());
            },
        ];

        yield 'index: building word ids fails' => [
            'getWords',
            static function (DoctrineDatabase $gateway): void {
                $gateway->index(self::createFullTextData());
            },
        ];

        yield 'index: linking words fails' => [
            'addObjectWordLink',
            static function (DoctrineDatabase $gateway): void {
                $gateway->index(self::createFullTextData());
            },
        ];
    }

    /**
     * @dataProvider providerForTestFailureRollsBackTransaction
     *
     * @param callable(DoctrineDatabase): void $call
     */
    public function testFailureRollsBackTransaction(
        string $failingMethod,
        callable $call
    ): void {
        $error = new Error('Search index failed');

        $searchIndex = $this->createStub(SearchIndex::class);
        // configured first, so it wins over the defaults below
        $searchIndex->method($failingMethod)->willThrowException($error);
        $searchIndex->method('getContentObjectWords')->willReturn([]);
        $searchIndex->method('getWords')->willReturn([['id' => 1, 'word' => 'foo']]);

        try {
            $call($this->createGateway($searchIndex));
            self::fail('Expected the search index failure to be rethrown');
        } catch (Error $e) {
            self::assertSame($error, $e);
        }

        self::assertFalse($this->connection->isTransactionActive());
    }

    public function testItemIsWrittenAgainAfterDeadlock(): void
    {
        $attempts = 0;
        $searchIndex = $this->createSearchIndexWithDeadlocks(2, $attempts);

        $this->createGateway($searchIndex)->index(self::createFullTextData());

        self::assertSame(3, $attempts);
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
    }

    /**
     * @return iterable<string, array{int, bool, int}>
     */
    public static function providerForTestItemIsWrittenAgainAfterRecordHasChanged(): iterable
    {
        yield 'another process has changed a word, on MariaDB' => [1020, true, 3];
        yield 'another error' => [1054, true, 1];
        yield 'the same number on another database' => [1020, false, 1];
    }

    /**
     * @dataProvider providerForTestItemIsWrittenAgainAfterRecordHasChanged
     */
    public function testItemIsWrittenAgainAfterRecordHasChanged(
        int $code,
        bool $isMariaDb,
        int $expectedAttempts
    ): void {
        if ($isMariaDb) {
            // Refuses the setting, so that the item can only be repeated
            $this->connection = $this->createServer('11.8.10-MariaDB', 'ON', true);
        }
        $error = $this->createStub(DriverException::class);
        $error->method('getErrorCode')->willReturn($code);
        $attempts = 0;
        $searchIndex = $this->createSearchIndexWithDeadlocks(2, $attempts, $error);

        $caught = null;
        try {
            $this->createGateway($searchIndex)->index(self::createFullTextData());
        } catch (DriverException $caught) {
        }

        self::assertSame($expectedAttempts, $attempts);
        self::assertSame($expectedAttempts === 1, $caught !== null);
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
    }

    /**
     * The platform is always the one of MySQL here, as with "serverVersion=8.0" in the settings of a project that uses
     * MariaDB. Only the server itself says what it is.
     *
     * @dataProvider providerForTestSnapshotIsolationIsSwitchedOffForOwnTransactions
     *
     * @param string[] $expectedForTwoItems
     */
    public function testSnapshotIsolationIsSwitchedOffForOwnTransactions(
        string $version,
        ?string $setting,
        bool $isRefused,
        array $expectedForTwoItems
    ): void {
        $this->connection = $this->createServer($version, $setting, $isRefused);
        $searchIndex = $this->createStub(SearchIndex::class);
        $searchIndex->method('getWords')->willReturn([['id' => 1, 'word' => 'foo']]);
        $gateway = $this->createGateway($searchIndex);

        $gateway->index(self::createFullTextData());
        $gateway->index(self::createFullTextData());
        self::assertSame($expectedForTwoItems, $this->settingStatements);

        $this->settingStatements = [];
        $this->connection->beginTransaction();
        $gateway->index(self::createFullTextData());
        $this->connection->commit();
        self::assertSame([], $this->settingStatements, 'The transaction of the caller stays as it is.');
    }

    /**
     * @return iterable<string, array{string, string|null, bool, string[]}>
     */
    public static function providerForTestSnapshotIsolationIsSwitchedOffForOwnTransactions(): iterable
    {
        $read = "SHOW VARIABLES LIKE 'innodb_snapshot_isolation'";
        $off = 'SET @search_index_isolation = @@innodb_snapshot_isolation, SESSION innodb_snapshot_isolation = OFF';
        $restore = 'SET SESSION innodb_snapshot_isolation = @search_index_isolation';

        yield 'MySQL' => ['8.4.0', null, false, []];
        yield 'MariaDB without the variable' => ['10.6.17-MariaDB', null, false, [$read]];
        yield 'MariaDB, switched off by the site' => ['11.8.10-MariaDB', 'OFF', false, [$read]];
        yield 'MariaDB' => ['11.8.10-MariaDB', 'ON', false, [$read, $off, $restore, $off, $restore]];
        yield 'MariaDB that refuses the setting' => ['11.8.10-MariaDB', 'ON', true, [$read, $off]];
    }

    public function testItemIsGivenUpAfterFiveDeadlocks(): void
    {
        $attempts = 0;
        $searchIndex = $this->createSearchIndexWithDeadlocks(100, $attempts);

        try {
            $this->createGateway($searchIndex)->index(self::createFullTextData());
            self::fail('Expected the deadlock to be told');
        } catch (DeadlockException $e) {
        }

        self::assertSame(5, $attempts);
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
    }

    /**
     * @return iterable<string, array{int, bool, bool}>
     */
    public static function providerForTestTransactionOfCallerCannotBeSavedAfterDeadlock(): iterable
    {
        foreach ([true, false] as $usesSavepoints) {
            $name = $usesSavepoints ? 'with savepoints' : 'without savepoints';
            yield "$name, one transaction" => [1, false, $usesSavepoints];
            yield "$name, a transaction in another one" => [2, false, $usesSavepoints];
            yield "$name, the caller has decided not to save it" => [1, true, $usesSavepoints];
            yield "$name, a transaction in another one, decided not to save it" => [2, true, $usesSavepoints];
        }
    }

    /**
     * @dataProvider providerForTestTransactionOfCallerCannotBeSavedAfterDeadlock
     */
    public function testTransactionOfCallerCannotBeSavedAfterDeadlock(
        int $level,
        bool $isRollbackOnly,
        bool $usesSavepoints
    ): void {
        $this->connection->setNestTransactionsWithSavepoints($usesSavepoints);
        $attempts = 0;
        $gateway = $this->createGateway($this->createSearchIndexWithDeadlocks(1, $attempts));
        for ($i = 0; $i < $level; ++$i) {
            $this->connection->beginTransaction();
        }
        if ($isRollbackOnly) {
            $this->connection->setRollbackOnly();
        }

        try {
            $gateway->index(self::createFullTextData());
            self::fail('Expected the deadlock to be told');
        } catch (DeadlockException $e) {
        }

        self::assertSame(1, $attempts);
        self::assertSame($level, $this->connection->getTransactionNestingLevel());
        $this->expectException(DoctrineException::class);
        $this->connection->commit();
    }

    /**
     * An error that leaves the transaction open undoes the item only.
     */
    public function testTransactionOfCallerCanBeSavedAfterAnotherError(): void
    {
        $this->connection->setNestTransactionsWithSavepoints(true);
        $this->connection->executeStatement('CREATE TABLE change (name TEXT)');
        $searchIndex = $this->createStub(SearchIndex::class);
        $searchIndex->method('getContentObjectWords')->willReturnCallback(function (): array {
            $this->connection->executeStatement("INSERT INTO change VALUES ('item')");

            throw new Error('Search index failed');
        });
        $gateway = $this->createGateway($searchIndex);

        $this->connection->beginTransaction();
        $this->connection->executeStatement("INSERT INTO change VALUES ('caller')");
        try {
            $gateway->index(self::createFullTextData());
            self::fail('Expected the search index failure to be rethrown');
        } catch (Error $e) {
        }
        $this->connection->commit();

        self::assertSame(['caller'], $this->connection->fetchFirstColumn('SELECT name FROM change'));
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
    }

    /**
     * Like MySQL, MariaDB and SQL Server it ends the whole transaction, and Doctrine does not know.
     */
    /**
     * SQLite that answers like a server of the given version, and notes what is asked about its settings or changes them.
     */
    private function createServer(
        string $version,
        ?string $setting,
        bool $isRefused
    ): Connection {
        $driver = new class($version) extends SQLiteDriver {
            /** @var string */
            private $version;

            public function __construct(string $version)
            {
                $this->version = $version;
            }

            public function connect(
                array $params,
                $username = null,
                $password = null,
                array $driverOptions = []
            ) {
                $connection = new class('sqlite::memory:') extends PDOConnection {
                    /** @var string */
                    public $version;

                    public function getServerVersion()
                    {
                        return $this->version;
                    }
                };
                $connection->version = $this->version;

                return $connection;
            }
        };
        $error = null;
        if ($isRefused) {
            $error = $this->createStub(DriverException::class);
            $error->method('getErrorCode')->willReturn(1227);
        }
        $connection = new class(['memory' => true], $driver) extends Connection {
            /** @var string|null */
            public $setting;

            /** @var \Doctrine\DBAL\Exception\DriverException|null */
            public $refusal;

            /** @var \Closure */
            public $note;

            public function getDatabasePlatform()
            {
                return new MySqlPlatform();
            }

            public function fetchNumeric(
                string $query,
                array $params = [],
                array $types = []
            ) {
                if (strpos($query, 'SHOW') !== 0) {
                    return parent::fetchNumeric($query, $params, $types);
                }
                ($this->note)($query);

                return $this->setting === null ? false : ['innodb_snapshot_isolation', $this->setting];
            }

            public function executeStatement(
                $sql,
                array $params = [],
                array $types = []
            ) {
                if (strpos($sql, 'SET') !== 0) {
                    return parent::executeStatement($sql, $params, $types);
                }
                ($this->note)($sql);
                if ($this->refusal !== null) {
                    throw $this->refusal;
                }

                return 0;
            }
        };
        $connection->setting = $setting;
        $connection->refusal = $error;
        $connection->note = function (string $sql): void {
            $this->settingStatements[] = $sql;
        };

        return $connection;
    }

    private function createSearchIndexWithDeadlocks(
        int $deadlocks,
        int &$attempts,
        ?DriverException $error = null
    ): SearchIndex {
        $searchIndex = $this->createStub(SearchIndex::class);
        $searchIndex->method('getContentObjectWords')->willReturnCallback(
            function () use ($deadlocks, &$attempts, $error): array {
                if (++$attempts <= $deadlocks) {
                    $this->connection->executeStatement('ROLLBACK');

                    throw $error ?? $this->createStub(DeadlockException::class);
                }

                return [];
            }
        );
        $searchIndex->method('getWords')->willReturn([['id' => 1, 'word' => 'foo']]);

        return $searchIndex;
    }

    public function testPurgeFailureRollsBackTransaction(): void
    {
        // no ezsearch_* tables in this database, so the first DELETE fails
        $searchIndex = new SearchIndex($this->connection);

        try {
            $searchIndex->purge();
            self::fail('Expected purge() to fail on missing tables');
        } catch (TableNotFoundException $e) {
        }

        self::assertFalse($this->connection->isTransactionActive());
    }

    private function createGateway(SearchIndex $searchIndex): DoctrineDatabase
    {
        $transformationProcessor = $this->createStub(TransformationProcessor::class);
        $transformationProcessor->method('transform')->willReturnArgument(0);
        $transformationProcessor->method('transformByGroup')->willReturnArgument(0);

        return new DoctrineDatabase(
            $this->connection,
            $this->createStub(ContentTypeHandler::class),
            $transformationProcessor,
            $searchIndex,
            $this->createStub(MaskGenerator::class),
            ['commands' => []]
        );
    }

    private static function createFullTextData(): FullTextData
    {
        return new FullTextData([
            'id' => 1,
            'contentTypeId' => 1,
            'sectionId' => 1,
            'published' => 1,
            'values' => [
                new FullTextValue([
                    'fieldDefinitionId' => 1,
                    'fieldDefinitionIdentifier' => 'name',
                    'languageCode' => 'eng-GB',
                    'value' => 'foo',
                    'isMainAndAlwaysAvailable' => true,
                    'transformationRules' => [],
                    'splitFlag' => true,
                ]),
            ],
        ]);
    }
}
