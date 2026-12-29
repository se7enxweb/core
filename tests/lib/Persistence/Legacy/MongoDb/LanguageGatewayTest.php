<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\Content\Language;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway\MongoDb;
use Ibexa\Core\Persistence\Legacy\Content\ObjectState\Gateway as ObjectStateGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

#[CoversClass(MongoDb::class)]
final class LanguageGatewayTest extends BaseGatewayComparisonTestCase
{
    /**
     * @param callable(Gateway): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testSameAsSql(callable $call): void
    {
        $sql = new DoctrineDatabase($this->getDatabaseConnection());
        $mongoDb = new MongoDb($this->storage);

        $this->assertSameBehavior(
            static fn (): mixed => $call($sql),
            static fn (): mixed => $call($mongoDb),
            [Gateway::CONTENT_LANGUAGE_TABLE]
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'load all' => [static fn (Gateway $g): array => $g->loadAllLanguagesData()];
        yield 'load by ids' => [static fn (Gateway $g): iterable => $g->loadLanguageListData([2, 8, 4711])];
        yield 'load by codes' => [
            static fn (Gateway $g): iterable => $g->loadLanguageListDataByLanguageCode(['ger-DE', 'xxx-XX']),
        ];
        yield 'insert' => [static fn (Gateway $g): array => [
            $g->insertLanguage(self::createLanguage('fre-FR', true)),
            $g->insertLanguage(self::createLanguage('nor-NO', false)),
        ]];
        yield 'insert into an empty table' => [static function (Gateway $g): int {
            foreach ([2, 4, 8] as $id) {
                $g->deleteLanguage($id);
            }

            return $g->insertLanguage(self::createLanguage('fre-FR', true));
        }];
        yield 'update' => [static function (Gateway $g): void {
            $language = self::createLanguage('fre-FR', false);
            $language->id = 4;
            $g->updateLanguage($language);
        }];
        yield 'delete' => [static function (Gateway $g): void {
            $g->deleteLanguage(4);
        }];
        yield 'can be deleted' => [static fn (Gateway $g): string => implode(' ', array_map(
            static fn (int $id): string => $id . ($g->canDeleteLanguage($id) ? ' yes' : ' no'),
            [2, 4, 8, 16]
        ))];
    }

    public function testThePlaceOfARemovedLanguageIsUsedAgain(): void
    {
        $this->addLanguage(32);

        self::assertSame(16, $this->insertOnBoth());
    }

    /**
     * @param array<string, int|string> $row
     */
    #[DataProvider('provideLeftovers')]
    public function testAPlaceWithContentOfARemovedLanguageIsSkipped(
        string $table,
        array $row
    ): void {
        $this->addLanguage(32);
        $this->getDatabaseConnection()->insert($table, $row);
        $this->storage->insert($table, $row);

        self::assertSame(64, $this->insertOnBoth());
    }

    /**
     * @return iterable<string, array{string, array<string, int|string>}>
     */
    public static function provideLeftovers(): iterable
    {
        $version = ['id' => 90001, 'contentobject_id' => 90001];
        yield 'mask of a draft' => [
            ContentGateway::CONTENT_VERSION_TABLE,
            $version + ['language_mask' => 19, 'initial_language_id' => 2],
        ];
        yield 'main language of a draft' => [
            ContentGateway::CONTENT_VERSION_TABLE,
            $version + ['language_mask' => 3, 'initial_language_id' => 16],
        ];
        yield 'name that is always available' => [ContentGateway::CONTENT_NAME_TABLE, [
            'contentobject_id' => 90001,
            'content_version' => 1,
            'content_translation' => 'xxx-XX',
            'language_id' => 17,
        ]];
        yield 'group of object states' => [ObjectStateGateway::OBJECT_STATE_GROUP_LANGUAGE_TABLE, [
            'contentobject_state_group_id' => 90001,
            'language_id' => 2,
            'real_language_id' => 16,
            'description' => '',
            'name' => 'x',
        ]];
    }

    public function testTagsCountWithoutTheirPackage(): void
    {
        $connection = $this->storage->getConnection();
        $connection->insert('eztags', ['id' => 1, 'main_language_id' => 2, 'language_mask' => 18]);
        $connection->insert('eztags_keyword', ['keyword_id' => 1, 'language_id' => 32]);

        try {
            self::assertSame(
                64,
                (new MongoDb($this->storage))->insertLanguage(self::createLanguage('fre-FR', true))
            );
        } finally {
            $connection->delete('eztags', []);
            $connection->delete('eztags_keyword', []);
        }
    }

    /**
     * An approval or multiplexer event of Exponential can be limited to a removed language. Other events have other
     * numbers in the same column.
     */
    public function testWorkflowEventsOfExponentialCount(): void
    {
        $sql = $this->getDatabaseConnection();
        $mongoDb = $this->storage->getConnection();
        $sql->executeStatement(
            'CREATE TABLE ezworkflow_event (id INTEGER, workflow_type_string VARCHAR(50), data_int2 INTEGER)'
        );

        try {
            $events = ['event_ezapprove' => 18, 'event_ezmultiplexer' => 32, 'event_ezwaituntildate' => 64];
            foreach ($events as $type => $number) {
                $row = ['id' => $number, 'workflow_type_string' => $type, 'data_int2' => $number];
                $sql->insert('ezworkflow_event', $row);
                $mongoDb->insert('ezworkflow_event', $row);
            }

            self::assertSame(64, $this->insertOnBoth());
        } finally {
            $sql->executeStatement('DROP TABLE ezworkflow_event');
            $mongoDb->runOutsideTransaction(['drop' => 'ezworkflow_event']);
        }
    }

    public function testEveryConditionOfSqlHasOneOnMongoDb(): void
    {
        self::assertSame(array_keys(Gateway::LANGUAGE_USAGE_CONDITIONS), array_keys(MongoDb::CONDITIONS));
        foreach (Gateway::LANGUAGE_USAGE_CONDITIONS as $table => $sql) {
            $parts = [];
            foreach (MongoDb::CONDITIONS[$table] as $column => $texts) {
                $parts[] = sprintf("%s IN ('%s')", $column, implode("', '", $texts));
            }
            self::assertSame($sql, implode(' AND ', $parts));
        }
    }

    public function testTheMessageNamesTheTablesWithLeftovers(): void
    {
        [$sql, $mongoDb] = $this->getMessagesWithoutAFreePlace();

        self::assertSame($sql, $mongoDb);
        self::assertStringEndsWith('Tables and rows: ibexa_content_version (1).', $mongoDb);
    }

    public function testTheMessageNamesTheCommandOfExponentialWhereItIsInstalled(): void
    {
        $sql = $this->getDatabaseConnection();
        $mongoDb = $this->storage->getConnection();
        $sql->executeStatement('CREATE TABLE exp_migration (id INTEGER)');
        $mongoDb->insert('exp_migration', ['id' => 1]);

        try {
            $messages = $this->getMessagesWithoutAFreePlace();
        } finally {
            $sql->executeStatement('DROP TABLE exp_migration');
            $mongoDb->runOutsideTransaction(['drop' => 'exp_migration']);
        }

        self::assertSame($messages[0], $messages[1]);
        self::assertStringContainsString('"./console exp:language:purge-leftovers"', $messages[1]);
    }

    /**
     * @return array{string, string} of SQL and of MongoDB
     */
    private function getMessagesWithoutAFreePlace(): array
    {
        for ($bit = 5; $bit <= 62; ++$bit) {
            $this->addLanguage(1 << $bit);
        }
        $row = ['id' => 90001, 'contentobject_id' => 90001, 'language_mask' => 18, 'initial_language_id' => 16];
        $this->getDatabaseConnection()->insert(ContentGateway::CONTENT_VERSION_TABLE, $row);
        $this->storage->insert(ContentGateway::CONTENT_VERSION_TABLE, $row);

        return array_map(static function (Gateway $gateway): string {
            try {
                $gateway->insertLanguage(self::createLanguage('fre-FR', true));
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }

            self::fail('A language was added on a place with content of a removed one.');
        }, $this->createGateways());
    }

    /**
     * Both requests saw the same free place. The unique index lets only one of them have it.
     */
    public function testTwoLanguagesAtTheSameTime(): void
    {
        $first = $this->storage->getConnection();
        $connection = new Connection(ConnectionSettings::fromUrl((string)getenv('MONGODB_URL')));
        $second = new Storage(
            $connection,
            new CollectionDefinitions(),
            new IdGenerator($connection),
            new ExponentialNames()
        );
        $first->beginTransaction();
        $connection->beginTransaction();

        try {
            // A transaction sees the database as it was at its first read
            (new MongoDb($second))->loadAllLanguagesData();
            $id = (new MongoDb($this->storage))->insertLanguage(self::createLanguage('fre-FR', true));

            try {
                (new MongoDb($second))->insertLanguage(self::createLanguage('nor-NO', true));
                self::fail('Two languages have the same place');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Please try again', $e->getMessage());
            }
        } finally {
            $connection->rollBack();
            $first->commit();
        }

        self::assertCount(1, $this->storage->find(Gateway::CONTENT_LANGUAGE_TABLE, ['id' => $id]));
    }

    private function insertOnBoth(): int
    {
        [$sql, $mongoDb] = $this->createGateways();
        $id = $mongoDb->insertLanguage(self::createLanguage('fre-FR', true));
        self::assertSame($sql->insertLanguage(self::createLanguage('fre-FR', true)), $id);

        return $id;
    }

    /**
     * @return array{DoctrineDatabase, MongoDb}
     */
    private function createGateways(): array
    {
        return [new DoctrineDatabase($this->getDatabaseConnection()), new MongoDb($this->storage)];
    }

    private function addLanguage(int $id): void
    {
        $row = ['id' => $id, 'locale' => 'x' . $id, 'name' => 'x' . $id, 'disabled' => 0];
        $this->getDatabaseConnection()->insert(Gateway::CONTENT_LANGUAGE_TABLE, $row);
        $this->storage->insert(Gateway::CONTENT_LANGUAGE_TABLE, $row);
    }

    private static function createLanguage(
        string $code,
        bool $isEnabled
    ): Language {
        $language = new Language();
        $language->languageCode = $code;
        $language->name = 'Language ' . $code;
        $language->isEnabled = $isEnabled;

        return $language;
    }
}
