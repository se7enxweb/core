<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Search\Legacy\Content\WordIndexer\Gateway;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\PDO\SQLite\Driver;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DoctrineException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL84Platform;
use Error;
use Ibexa\Contracts\Core\Persistence\Content\Type\Handler as ContentTypeHandler;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\TransformationProcessor;
use Ibexa\Core\Search\Legacy\Content\FullTextData;
use Ibexa\Core\Search\Legacy\Content\FullTextValue;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Gateway\DoctrineDatabase;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Repository\SearchIndex;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(DoctrineDatabase::class)]
#[CoversClass(SearchIndex::class)]
final class DoctrineDatabaseTest extends TestCase
{
    private Connection $connection;

    /** @var list<string> */
    private array $settingStatements = [];

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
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
     * @param callable(DoctrineDatabase): void $call
     */
    #[DataProvider('providerForTestFailureRollsBackTransaction')]
    public function testFailureRollsBackTransaction(
        string $failingMethod,
        callable $call
    ): void {
        $error = new Error('Search index failed');

        $searchIndex = self::createStub(SearchIndex::class);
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
     * On MariaDB another process has changed a word. Another error, or the same number on another database, is told at once.
     */
    #[TestWith([1020, true, 3])]
    #[TestWith([1054, true, 1])]
    #[TestWith([1020, false, 1])]
    public function testItemIsWrittenAgainAfterRecordHasChanged(
        int $code,
        bool $isMariaDb,
        int $expectedAttempts
    ): void {
        if ($isMariaDb) {
            // Refuses the setting, so that the item can only be repeated
            $this->connection = $this->createServer('11.8.10-MariaDB', 'ON', true);
        }
        $attempts = 0;
        $searchIndex = $this->createSearchIndexWithDeadlocks(
            2,
            $attempts,
            new DriverException(new class('Not the text decides', null, $code) extends AbstractException {}, null)
        );

        $error = null;
        try {
            $this->createGateway($searchIndex)->index(self::createFullTextData());
        } catch (DriverException $error) {
        }

        self::assertSame($expectedAttempts, $attempts);
        self::assertSame($expectedAttempts === 1, $error !== null);
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
    }

    /**
     * @param list<string> $expectedForTwoItems
     */
    #[DataProvider('provideServers')]
    public function testSnapshotIsolationIsSwitchedOffForOwnTransactions(
        string $version,
        ?string $setting,
        bool $isRefused,
        array $expectedForTwoItems,
        ?AbstractPlatform $platform = null
    ): void {
        $this->connection = $this->createServer($version, $setting, $isRefused, $platform);
        $searchIndex = self::createStub(SearchIndex::class);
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
     * @return iterable<string, array{string, string|null, bool, list<string>, 4?: AbstractPlatform}>
     */
    public static function provideServers(): iterable
    {
        $read = "SHOW VARIABLES LIKE 'innodb_snapshot_isolation'";
        $off = 'SET @search_index_isolation = @@innodb_snapshot_isolation, SESSION innodb_snapshot_isolation = OFF';
        $restore = 'SET SESSION innodb_snapshot_isolation = @search_index_isolation';

        yield 'MySQL' => ['8.4.0', null, false, []];
        yield 'MariaDB without the variable' => ['10.6.17-MariaDB', null, false, [$read]];
        yield 'MariaDB, switched off by the site' => ['11.8.10-MariaDB', 'OFF', false, [$read]];
        yield 'MariaDB' => ['11.8.10-MariaDB', 'ON', false, [$read, $off, $restore, $off, $restore]];
        yield 'MariaDB, MySQL in the settings of the project' => [
            '11.8.10-MariaDB',
            'ON',
            false,
            [$read, $off, $restore, $off, $restore],
            new MySQL84Platform(),
        ];
        yield 'MariaDB that refuses the setting' => ['11.8.10-MariaDB', 'ON', true, [$read, $off]];
    }

    public function testSnapshotIsolationOfNewConnectionIsReadAgain(): void
    {
        $this->connection = $this->createServer('11.8.10-MariaDB', 'ON', false);
        $attempts = 0;

        // The transaction cannot be ended after the deadlock, so that the connection is closed
        $this->createGateway($this->createSearchIndexWithDeadlocks(1, $attempts))->index(self::createFullTextData());

        self::assertSame(2, $attempts);
        self::assertSame(
            ['SHOW', 'SET @search_index_isolation', 'SHOW', 'SET @search_index_isolation', 'SET SESSION'],
            array_map(static fn (string $sql): string => (string)preg_replace('/^(SHOW|SET \S+).*/', '$1', $sql), $this->settingStatements)
        );
    }

    public function testItemIsGivenUpAfterFiveDeadlocks(): void
    {
        $attempts = 0;
        $searchIndex = $this->createSearchIndexWithDeadlocks(100, $attempts);

        try {
            $this->createGateway($searchIndex)->index(self::createFullTextData());
            self::fail('Expected the deadlock to be told');
        } catch (DeadlockException) {
        }

        self::assertSame(5, $attempts);
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function providerForTestTransactionOfCallerCannotBeSavedAfterDeadlock(): iterable
    {
        yield 'one transaction' => [1, false];
        yield 'a transaction in another one' => [2, false];
        yield 'the caller has decided not to save it' => [1, true];
        yield 'a transaction in another one, decided not to save it' => [2, true];
    }

    #[DataProvider('providerForTestTransactionOfCallerCannotBeSavedAfterDeadlock')]
    public function testTransactionOfCallerCannotBeSavedAfterDeadlock(
        int $level,
        bool $isRollbackOnly
    ): void {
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
        } catch (DeadlockException) {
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
        $this->connection->executeStatement('CREATE TABLE change (name TEXT)');
        $searchIndex = self::createStub(SearchIndex::class);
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
        } catch (Error) {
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
        bool $isRefused,
        ?AbstractPlatform $platform = null
    ): Connection {
        $platform ??= str_contains($version, 'MariaDB') ? new MariaDBPlatform() : new MySQL84Platform();

        $connection = new class(['memory' => true], new Driver()) extends Connection {
            public string $version;

            public ?string $setting;

            public bool $isRefused;

            public AbstractPlatform $serverPlatform;

            public Closure $note;

            public function getDatabasePlatform(): AbstractPlatform
            {
                return $this->serverPlatform;
            }

            public function getServerVersion(): string
            {
                return $this->version;
            }

            public function fetchNumeric(
                string $query,
                array $params = [],
                array $types = []
            ): array | false {
                if (!str_starts_with($query, 'SHOW')) {
                    return parent::fetchNumeric($query, $params, $types);
                }
                ($this->note)($query);

                return $this->setting === null ? false : ['innodb_snapshot_isolation', $this->setting];
            }

            public function executeStatement(
                string $sql,
                array $params = [],
                array $types = []
            ): int | string {
                if (!str_starts_with($sql, 'SET')) {
                    return parent::executeStatement($sql, $params, $types);
                }
                ($this->note)($sql);
                if ($this->isRefused) {
                    throw new DriverException(new class('Access denied', null, 1227) extends AbstractException {}, null);
                }

                return 0;
            }
        };
        $connection->setting = $setting;
        $connection->isRefused = $isRefused;
        $connection->version = $version;
        $connection->serverPlatform = $platform;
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
        $searchIndex = self::createStub(SearchIndex::class);
        $searchIndex->method('getContentObjectWords')->willReturnCallback(
            function () use ($deadlocks, &$attempts, $error): array {
                if (++$attempts <= $deadlocks) {
                    $this->connection->executeStatement('ROLLBACK');

                    throw $error ?? new DeadlockException(new class('Deadlock found') extends AbstractException {}, null);
                }

                return [];
            }
        );
        $searchIndex->method('getWords')->willReturn([['id' => 1, 'word' => 'foo']]);

        return $searchIndex;
    }

    public function testPurgeFailureRollsBackTransaction(): void
    {
        // no ibexa_search_* tables in this database, so the first DELETE fails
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
        $transformationProcessor = self::createStub(TransformationProcessor::class);
        $transformationProcessor->method('transform')->willReturnArgument(0);
        $transformationProcessor->method('transformByGroup')->willReturnArgument(0);

        return new DoctrineDatabase(
            $this->connection,
            self::createStub(ContentTypeHandler::class),
            $transformationProcessor,
            $searchIndex,
            self::createStub(MaskGenerator::class),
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
