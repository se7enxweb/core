<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Search\Legacy\Content\WordIndexer\Gateway;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DoctrineException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\TableNotFoundException;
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
        $this->connection->setNestTransactionsWithSavepoints(true);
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
    private function createSearchIndexWithDeadlocks(
        int $deadlocks,
        int &$attempts
    ): SearchIndex {
        $searchIndex = self::createStub(SearchIndex::class);
        $searchIndex->method('getContentObjectWords')->willReturnCallback(
            function () use ($deadlocks, &$attempts): array {
                if (++$attempts <= $deadlocks) {
                    $this->connection->executeStatement('ROLLBACK');

                    throw new DeadlockException(new class('Deadlock found') extends AbstractException {}, null);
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
