<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\Content;
use Ibexa\Contracts\Core\Persistence\Content\ContentInfo;
use Ibexa\Contracts\Core\Persistence\Content\CreateStruct;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\Language;
use Ibexa\Contracts\Core\Persistence\Content\Language\Handler as LanguageHandler;
use Ibexa\Contracts\Core\Persistence\Content\MetadataUpdateStruct;
use Ibexa\Contracts\Core\Persistence\Content\Relation\CreateStruct as RelationCreateStruct;
use Ibexa\Contracts\Core\Persistence\Content\UpdateStruct;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\RelationType;
use Ibexa\Core\Persistence\Legacy\Content\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\Content\Gateway\MongoDb;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldValue;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

use function MongoDB\Driver\Monitoring\addSubscriber;
use function MongoDB\Driver\Monitoring\removeSubscriber;

#[CoversClass(MongoDb::class)]
final class ContentGatewayTest extends BaseGatewayComparisonTestCase
{
    /** Taken once in each test, so that both gateways get the same value */
    private static int $anHourAgo;

    protected function setUp(): void
    {
        self::$anHourAgo = time() - 3600;
        parent::setUp();
    }

    /**
     * @param callable(Gateway): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testSameAsSql(callable $call): void
    {
        $connection = $this->getDatabaseConnection();
        $aliases = $this->createFieldTypeAliasResolver();
        $sql = new DoctrineDatabase(
            $connection,
            $this->getSharedGateway(),
            new DoctrineDatabase\QueryBuilder($connection),
            $this->getLanguageHandler(),
            $this->getLanguageMaskGenerator(),
            $aliases,
            new ExponentialNames()
        );
        $mongoDb = new MongoDb(
            $this->storage,
            $this->getLanguageHandler(),
            $this->getLanguageMaskGenerator(),
            $aliases
        );

        $this->assertSameBehavior(
            static fn (): mixed => $call($sql),
            static fn (): mixed => $call($mongoDb),
            [
                Gateway::CONTENT_ITEM_TABLE,
                Gateway::CONTENT_VERSION_TABLE,
                Gateway::CONTENT_FIELD_TABLE,
                Gateway::CONTENT_NAME_TABLE,
                Gateway::CONTENT_RELATION_TABLE,
            ]
        );
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function provideBlocks(): iterable
    {
        yield 'all in one block' => [MongoDb::ITEMS_READ_AHEAD, MongoDb::BYTES_READ_AHEAD, true];
        yield 'three items' => [3, MongoDb::BYTES_READ_AHEAD, false];
        yield 'few bytes' => [MongoDb::ITEMS_READ_AHEAD, 2000, false];
        yield 'each item larger than the limit' => [MongoDb::ITEMS_READ_AHEAD, 1, false];
    }

    #[DataProvider('provideBlocks')]
    public function testReadAheadGivesTheSame(
        int $items,
        int $bytes,
        bool $isOneBlock
    ): void {
        $plain = $this->createGateway();
        self::createVersions($plain);
        foreach ([[4, 1], [10, 2], [10, 21]] as [$contentId, $versionNo]) {
            $plain->insertRelation(new RelationCreateStruct([
                'sourceContentId' => $contentId,
                'sourceContentVersionNo' => $versionNo,
                'sourceFieldDefinitionId' => 0,
                'type' => RelationType::COMMON->value,
                'destinationContentId' => 14,
            ]));
        }
        $versionNumbers = array_column(
            $this->storage->find(Gateway::CONTENT_ITEM_TABLE, [], ['remote_id' => 1]),
            'current_version',
            'id'
        );
        self::assertGreaterThan(5, count($versionNumbers));
        $versionNumbers = [4711 => 1] + $versionNumbers;
        $copyId = 5000;

        $this->storage->getConnection()->beginTransaction();
        try {
            $expected = $actual = [];
            foreach ($versionNumbers as $contentId => $versionNo) {
                $expected[$contentId] = $this->readForCopy($plain, $contentId, $versionNo, ++$copyId);
            }

            $gateway = $this->createGateway($items, $bytes);
            $commands = $this->countReads(function () use (
                $gateway,
                $versionNumbers,
                &$actual,
                &$copyId
            ): void {
                $gateway->readAhead($versionNumbers);
                foreach ($versionNumbers as $contentId => $versionNo) {
                    $actual[$contentId] = $this->readForCopy($gateway, $contentId, $versionNo, ++$copyId);
                }
            });
        } finally {
            $this->storage->getConnection()->rollBack();
        }

        self::assertSame($expected, $actual);
        self::assertNotSame([], $expected[4]['relations']);
        if ($isOneBlock) {
            // sizes, items, fields, main locations, versions, names and relations, and the relations the test reads
            self::assertSame(7 + count($versionNumbers), $commands);
        }
    }

    public function testReadAheadOfAnItemLargerThanABlock(): void
    {
        $fields = $this->storage->find(
            Gateway::CONTENT_FIELD_TABLE,
            ['contentobject_id' => 10, 'version' => 2],
            ['id' => 1]
        );
        $large = str_repeat('0123456789abcdef', intdiv(MongoDb::BYTES_READ_AHEAD, 16) + 1);
        $this->storage->update(
            Gateway::CONTENT_FIELD_TABLE,
            ['id' => $fields[0]['id'], 'version' => 2],
            ['data_text' => $large]
        );
        $versionNumbers = [4 => 1, 10 => 2, 12 => 1];
        $plain = $this->createGateway();
        $gateway = $this->createGateway();

        $this->storage->getConnection()->beginTransaction();
        try {
            $gateway->readAhead($versionNumbers);
            $copyId = 5000;
            foreach ($versionNumbers as $contentId => $versionNo) {
                $actual = null;
                $reads = $this->countReads(function () use (
                    $gateway,
                    $contentId,
                    $versionNo,
                    &$copyId,
                    &$actual
                ): void {
                    $actual = $this->readForCopy($gateway, $contentId, $versionNo, ++$copyId);
                });
                $expected = $this->readForCopy($plain, $contentId, $versionNo, ++$copyId);

                // No text of 4 MB in the output of a failed test
                self::assertTrue($expected === $actual, "Item $contentId differs");
                // Six for the block and one of the test; the sizes are asked while more than one item is left
                self::assertSame($contentId === 12 ? 7 : 8, $reads, "Item $contentId had no block of its own");
            }
            self::assertSame($large, $plain->load(10, 2)[0]['content_field_data_text']);
        } finally {
            $this->storage->getConnection()->rollBack();
        }
    }

    /**
     * Its id is not a bit: rows in such a language have 0, and the bits of other languages stay.
     *
     * @param callable(Gateway): mixed $call
     */
    #[DataProvider('provideCallsWithALanguageWithoutABit')]
    public function testSameAsSqlForALanguageWithoutABit(callable $call): void
    {
        $others = $this->getLanguageHandler();
        $languageHandler = self::createStub(LanguageHandler::class);
        $languageHandler->method('loadByLanguageCode')->willReturnCallback(
            static fn (string $code): Language => $code === 'gsw-CH'
                ? new Language(['id' => 1000000001, 'languageCode' => $code])
                : $others->loadByLanguageCode($code)
        );
        $this->languageHandler = $languageHandler;

        $this->testSameAsSql(static function (Gateway $g) use ($call): void {
            $field = self::getField();
            $field->languageCode = 'gsw-CH';
            $g->insertNewField(self::getContent(), $field, self::getValue());
            $g->setName(10, 2, 'Name', 'gsw-CH');
            $call($g);
        });
        foreach ([
            [Gateway::CONTENT_NAME_TABLE, 'content_translation'],
            [Gateway::CONTENT_FIELD_TABLE, 'language_code'],
        ] as [$table, $column]) {
            foreach ($this->storage->find($table, [$column => 'gsw-CH']) as $row) {
                self::assertSame(0, $row['language_id']);
            }
        }
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCallsWithALanguageWithoutABit(): iterable
    {
        yield 'set a name again' => [static fn (Gateway $g) => $g->setName(10, 2, 'Another name', 'gsw-CH')];
        yield 'always available' => [static fn (Gateway $g) => $g->updateAlwaysAvailableFlag(10, true)];
        yield 'not always available' => [static fn (Gateway $g) => $g->updateAlwaysAvailableFlag(10, false)];
        yield 'delete the translation' => [static fn (Gateway $g) => $g->deleteTranslationFromContent(10, 'gsw-CH')];
        yield 'delete the translation of a version' => [
            static fn (Gateway $g) => $g->deleteTranslationFromVersion(10, 2, 'gsw-CH'),
        ];
    }

    public function testNothingIsKeptAfterTheTransaction(): void
    {
        $gateway = $this->createGateway();
        $connection = $this->storage->getConnection();
        $connection->beginTransaction();
        $gateway->readAhead([4 => 1, 10 => 2]);
        $gateway->load(4, 1);
        $connection->rollBack();

        $this->storage->update(Gateway::CONTENT_ITEM_TABLE, ['id' => 10], ['name' => 'Changed']);
        self::assertSame('Changed', $gateway->load(10, 2)[0]['content_name']);

        $connection->beginTransaction();
        try {
            self::assertSame('Changed', $gateway->load(10, 2)[0]['content_name']);
        } finally {
            $connection->rollBack();
        }
    }

    public function testNothingIsReadAheadWithoutATransaction(): void
    {
        $gateway = $this->createGateway();
        $gateway->readAhead([4 => 1, 10 => 2]);
        $gateway->load(4, 1);

        $this->storage->update(Gateway::CONTENT_ITEM_TABLE, ['id' => 10], ['name' => 'Changed']);

        self::assertSame('Changed', $gateway->load(10, 2)[0]['content_name']);
    }

    /**
     * @return array{rows: array<mixed>, names: array<mixed>, relations: string[]}
     */
    private function readForCopy(
        Gateway $gateway,
        int $contentId,
        int $versionNo,
        int $copyId
    ): array {
        $rows = $gateway->load($contentId, $versionNo);
        $names = $gateway->loadVersionedNameData([['id' => $contentId, 'version' => $versionNo]]);
        $gateway->copyRelations($contentId, $copyId, $versionNo);
        $relations = $this->toRelations($this->storage->find(
            Gateway::CONTENT_RELATION_TABLE,
            ['from_contentobject_id' => $copyId],
            ['id' => 1]
        ));

        return ['rows' => $rows, 'names' => $names, 'relations' => $relations];
    }

    /**
     * What relations say, without the ids they have, in the order in which they were copied.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return string[]
     */
    private function toRelations(array $rows): array
    {
        self::assertCount(count($rows), array_unique(array_column($rows, 'id')), 'Two relations have the same id');

        return array_values(array_map(static fn (array $row): string => sprintf(
            'version %d to %d, type %d, field %d',
            $row['from_contentobject_version'],
            $row['to_contentobject_id'],
            $row['relation_type'],
            $row['content_type_field_definition_id']
        ), $rows));
    }

    /**
     * @param callable(): void $call
     */
    private function countReads(callable $call): int
    {
        $subscriber = new class() implements CommandSubscriber {
            public int $reads = 0;

            public function commandStarted(CommandStartedEvent $event): void
            {
                if (in_array($event->getCommandName(), ['find', 'aggregate'], true)) {
                    ++$this->reads;
                }
            }

            public function commandSucceeded(CommandSucceededEvent $event): void {}

            public function commandFailed(CommandFailedEvent $event): void {}
        };
        addSubscriber($subscriber);
        try {
            $call();
        } finally {
            removeSubscriber($subscriber);
        }

        return $subscriber->reads;
    }

    private function createGateway(
        int $items = MongoDb::ITEMS_READ_AHEAD,
        int $bytes = MongoDb::BYTES_READ_AHEAD
    ): MongoDb {
        return new MongoDb(
            $this->storage,
            $this->getLanguageHandler(),
            $this->getLanguageMaskGenerator(),
            $this->createFieldTypeAliasResolver(),
            $items,
            $bytes
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'load' => [static fn (Gateway $g): array => $g->load(10)];
        yield 'items of a content type' => [
            static fn (Gateway $g): array => [$g->getContentIdsByContentTypeId(3), $g->getContentIdsByContentTypeId(4711)],
        ];
        yield 'load a version' => [static fn (Gateway $g): array => $g->load(4, 1)];
        yield 'load, not there' => [static fn (Gateway $g): array => [$g->load(4711), $g->load(4, 99)]];
        yield 'load in languages' => [
            static fn (Gateway $g): array => [
                $g->load(4, null, ['eng-US']),
                $g->load(4, null, ['eng-GB']),
                $g->load(4, null, []),
            ],
        ];
        yield 'load list' => [static fn (Gateway $g): array => $g->loadContentList([4, 10, 14, 4711])];
        yield 'load list in languages' => [
            static fn (Gateway $g): array => $g->loadContentList([4, 10], ['eng-US', 'eng-GB']),
        ];
        yield 'info' => [static fn (Gateway $g): array => $g->loadContentInfo(4)];
        yield 'info, not there' => [static fn (Gateway $g): array => $g->loadContentInfo(4711)];
        yield 'info list' => [static fn (Gateway $g): array => $g->loadContentInfoList([4, 10, 4711])];
        yield 'info by remote id' => [static function (Gateway $g): array {
            return $g->loadContentInfoByRemoteId($g->loadContentInfo(10)['remote_id']);
        }];
        yield 'info by remote id, not there' => [
            static fn (Gateway $g): array => $g->loadContentInfoByRemoteId('nothing'),
        ];
        yield 'info by location' => [static fn (Gateway $g): array => $g->loadContentInfoByLocationId(5)];
        yield 'info by location, not there' => [
            static fn (Gateway $g): array => $g->loadContentInfoByLocationId(4711),
        ];
        yield 'version info' => [
            static fn (Gateway $g): array => [
                $g->loadVersionInfo(10),
                $g->loadVersionInfo(4, 1),
                $g->loadVersionInfo(4, 99),
            ],
        ];
        yield 'version info list' => [static fn (Gateway $g): array => $g->loadVersionInfoList([4, 10, 11, 4711])];
        yield 'versions' => [static function (Gateway $g): array {
            self::createVersions($g);

            return [
                $g->listVersions(10),
                $g->listVersions(10, VersionInfo::STATUS_ARCHIVED),
                $g->listVersions(10, null, 1),
                $g->listVersionNumbers(10),
                [$g->getLastVersionNumber(10), $g->getLastVersionNumber(4711), $g->getLastVersionNumberForUpdate(10)],
                $g->loadVersionNoArchivedWithin(10, 7200),
                $g->loadVersionNoArchivedWithin(10, 0),
            ];
        }];
        yield 'versions of a user' => [static function (Gateway $g): string {
            self::createVersions($g);

            return json_encode([
                $g->countVersionsForUser(14),
                array_column($g->loadVersionsForUser(14), 'content_version_id'),
                array_column($g->loadVersionsForUser(14, VersionInfo::STATUS_DRAFT, 1, 1), 'content_version_id'),
                array_column($g->loadVersionsForUser(14, VersionInfo::STATUS_ARCHIVED), 'content_version_id'),
            ], JSON_THROW_ON_ERROR);
        }];
        yield 'list of the versions of a user' => [static function (Gateway $g): array {
            self::createVersions($g);

            return $g->listVersionsForUser(14);
        }];
        yield 'locations' => [static fn (Gateway $g): array => $g->getAllLocationIds(4)];
        yield 'ids of the fields' => [
            static fn (Gateway $g): array => [
                $g->getFieldIdsByType(4),
                $g->getFieldIdsByType(4, 1),
                $g->getFieldIdsByType(4, 1, 'eng-US'),
                $g->getFieldIdsByType(4, 1, 'ger-DE'),
            ],
        ];
        yield 'names' => [static fn (Gateway $g): array => $g->loadVersionedNameData([
            ['id' => 4, 'version' => 1],
            ['id' => 10, 'version' => 2],
            ['id' => 11, 'version' => 99],
        ])];
        yield 'insert' => [static function (Gateway $g): int {
            $struct = new CreateStruct();
            $struct->typeId = 23;
            $struct->sectionId = 42;
            $struct->ownerId = 13;
            $struct->initialLanguageId = 2;
            $struct->remoteId = 'some_remote_id';
            $struct->alwaysAvailable = true;
            $struct->name = ['eng-US' => 'Content name'];
            $struct->fields = [new Field(['languageCode' => 'eng-US']), new Field(['languageCode' => 'eng-GB'])];

            return $g->insertContentObject($struct);
        }];
        yield 'insert versions' => [static function (Gateway $g): void {
            self::createVersions($g);
        }];
        yield 'publish' => [static function (Gateway $g): bool {
            $published = $g->loadContentInfo(10)['current_version'];
            self::createVersions($g);
            $g->setStatus(10, $published, VersionInfo::STATUS_ARCHIVED);

            return $g->setStatus(10, 20, VersionInfo::STATUS_PUBLISHED);
        }];
        yield 'publish when another version is published' => [static function (Gateway $g): bool {
            self::createVersions($g);

            return $g->setStatus(10, 20, VersionInfo::STATUS_PUBLISHED);
        }];
        yield 'status, not there' => [
            static fn (Gateway $g): bool => $g->setStatus(4711, 1, VersionInfo::STATUS_PENDING),
        ];
        yield 'update' => [static function (Gateway $g): void {
            $struct = new MetadataUpdateStruct();
            $struct->ownerId = 42;
            $struct->publicationDate = 123456;
            $struct->mainLanguageId = 2;
            $struct->modificationDate = 234567;
            $struct->remoteId = 'ghjk1234567890ghjk1234567890';
            $struct->name = 'Thoth';
            $struct->isHidden = true;
            $g->updateContent(10, $struct);
        }];
        yield 'update nothing' => [static function (Gateway $g): void {
            $g->updateContent(10, new MetadataUpdateStruct());
        }];
        yield 'update when publishing' => [static function (Gateway $g): void {
            $struct = new MetadataUpdateStruct();
            $struct->alwaysAvailable = false;
            $version = new VersionInfo();
            $version->languageCodes = ['eng-US', 'eng-GB'];
            $version->contentInfo = new ContentInfo(['alwaysAvailable' => true]);
            $g->updateContent(10, $struct, $version);
        }];
        yield 'update a version' => [static function (Gateway $g): void {
            $struct = new UpdateStruct();
            $struct->creatorId = 23;
            $struct->fields = [new Field(['languageCode' => 'eng-GB'])];
            $struct->modificationDate = 234567;
            $struct->initialLanguageId = 2;
            $g->updateVersion(10, 2, $struct);
        }];
        foreach (['on' => true, 'off' => false, 'kept' => null] as $name => $flag) {
            yield 'always available ' . $name => [static function (Gateway $g) use ($flag): void {
                $g->updateAlwaysAvailableFlag(4, $flag);
                self::addTranslation($g);
                $g->updateAlwaysAvailableFlag(10, $flag);
            }];
        }
        yield 'fields' => [static function (Gateway $g): int {
            $id = $g->insertNewField(self::getContent(), self::getField(), self::getValue());
            $field = self::getField();
            $field->id = $id;
            $field->versionNo = 3;
            $g->insertExistingField(self::getContent(), $field, self::getValue());
            $value = new StorageFieldValue([
                'dataFloat' => null,
                'dataInt' => 42,
                'dataText' => 'Changed',
                'sortKeyInt' => 23,
                'sortKeyString' => str_repeat('ä', 300),
            ]);
            $g->updateField($field, $value);

            return $id;
        }];
        yield 'field for all languages' => [static function (Gateway $g): void {
            $g->insertNewField(self::getContent(), self::getField(), self::getValue());
            $g->updateNonTranslatableField(self::getField(), new StorageFieldValue(), 10);
        }];
        yield 'delete one field' => [static function (Gateway $g): void {
            $g->deleteField($g->load(4)[0]['content_field_id']);
        }];
        yield 'delete a version' => [static function (Gateway $g): void {
            $g->deleteRelations(4, 1);
            $g->deleteFields(4, 1);
            $g->deleteNames(4, 1);
            $g->deleteVersions(4, 1);
        }];
        yield 'delete everything' => [static function (Gateway $g): void {
            $g->deleteRelations(10);
            $g->deleteFields(10);
            $g->deleteNames(10);
            $g->deleteVersions(10);
            $g->deleteContent(10);
        }];
        yield 'set names' => [static function (Gateway $g): void {
            $g->setName(10, 2, 'New name', 'eng-US');
            $g->setName(10, 2, 'Second name', 'eng-GB');
            $g->setName(10, 20, 'Name of a new version', 'eng-US');
        }];
        yield 'name of a content that is not there' => [static function (Gateway $g): void {
            $g->setName(4711, 1, 'Nobody', 'eng-US');
        }];
        yield 'relations' => [static function (Gateway $g): array {
            $id = self::createRelations($g);

            return [
                $g->loadRelations(10),
                $g->loadRelations(10, 2, RelationType::COMMON->value),
                $g->loadRelations(4711),
                [$g->countRelations(10), $g->countRelations(10, 99), $g->countReverseRelations(4)],
                $g->loadReverseRelations(4),
                $g->loadReverseRelations(4, RelationType::FIELD->value),
                $g->loadRelation($id),
            ];
        }];
        yield 'pages of relations' => [static function (Gateway $g): string {
            self::createRelations($g);

            return json_encode([
                array_column($g->listRelations(10, 2), 'content_link_id'),
                array_column($g->listRelations(10, 2, 1), 'content_link_id'),
                array_column($g->listReverseRelations(4), 'content_link_id'),
                array_column($g->listReverseRelations(4, 1, 1), 'content_link_id'),
            ], JSON_THROW_ON_ERROR);
        }];
        yield 'relation, not there' => [static fn (Gateway $g): array => $g->loadRelation(4711)];
        yield 'delete relations' => [static function (Gateway $g): void {
            $id = self::createRelations($g);
            $g->deleteRelation($id, RelationType::LINK->value);
            $g->deleteRelation($id - 1, RelationType::COMMON->value);
            $g->removeRelationsByFieldDefinitionId(180);
        }];
        yield 'copy relations' => [static function (Gateway $g): void {
            self::createRelations($g);
            $g->copyRelations(10, 11);
            $g->copyRelations(10, 12, 2);
        }];
        yield 'relations in fields' => [static function (Gateway $g): void {
            foreach ([
                'ibexa_object_relation' => null,
                'ibexa_image_asset' => '{"destinationContentId":4}',
                'ibexa_object_relation_list' => '<?xml version="1.0" encoding="utf-8"?><related-objects>'
                    . '<relation-list><relation-item contentobject-id="4"/><relation-item contentobject-id="11"/>'
                    . '</relation-list></related-objects>',
            ] as $type => $text) {
                $field = self::getField();
                $field->type = $type;
                $g->insertNewField(self::getContent(), $field, new StorageFieldValue(['dataText' => $text]));
            }
            self::createRelations($g);
            $g->removeReverseFieldRelations(4);
        }];
        yield 'delete a translation' => [static function (Gateway $g): void {
            self::addTranslation($g);
            $g->deleteTranslationFromContent(10, 'eng-GB');
            $g->deleteTranslatedFields('eng-GB', 10);
        }];
        yield 'delete the only translation' => [
            static function (Gateway $g): void {
                $g->deleteTranslationFromContent(10, 'eng-US');
            },
        ];
        yield 'delete a translation of a version' => [static function (Gateway $g): void {
            self::addTranslation($g);
            $g->deleteTranslationFromVersion(10, 2, 'eng-US');
            $g->deleteTranslatedFields('eng-US', 10, 2);
        }];
        yield 'delete the only translation of a version' => [
            static function (Gateway $g): void {
                $g->deleteTranslationFromVersion(10, 2, 'eng-US');
            },
        ];
    }

    private static function createVersions(Gateway $gateway): void
    {
        foreach ([
            20 => VersionInfo::STATUS_DRAFT,
            21 => VersionInfo::STATUS_DRAFT,
            22 => VersionInfo::STATUS_ARCHIVED,
        ] as $versionNo => $status) {
            $version = new VersionInfo();
            $version->versionNo = $versionNo;
            $version->creatorId = 14;
            $version->status = $status;
            $version->creationDate = 1312278322;
            $version->modificationDate = $status === VersionInfo::STATUS_ARCHIVED ? self::$anHourAgo : 1312278323;
            $version->initialLanguageCode = 'eng-GB';
            $version->contentInfo = new ContentInfo(['id' => 10, 'alwaysAvailable' => true]);
            $gateway->insertVersion($version, [new Field(['languageCode' => 'eng-US'])]);
        }
    }

    private static function addTranslation(Gateway $gateway): void
    {
        $version = new VersionInfo();
        $version->languageCodes = ['eng-US', 'eng-GB'];
        $version->contentInfo = new ContentInfo(['alwaysAvailable' => true]);
        $gateway->updateContent(10, new MetadataUpdateStruct(), $version);

        $struct = new UpdateStruct();
        $struct->creatorId = 14;
        $struct->fields = [new Field(['languageCode' => 'eng-GB'])];
        $struct->modificationDate = 234567;
        $struct->initialLanguageId = 2;
        $gateway->updateVersion(10, 2, $struct);

        $field = self::getField();
        $field->languageCode = 'eng-GB';
        $gateway->insertNewField(self::getContent(), $field, self::getValue());
        $gateway->setName(10, 2, 'Second name', 'eng-GB');
    }

    private static function createRelations(Gateway $gateway): int
    {
        $id = 0;
        foreach ([
            [10, 2, 4, RelationType::COMMON->value, 0],
            [10, 2, 11, RelationType::FIELD->value, 180],
            [10, 2, 4, RelationType::FIELD->value, 180],
            [10, 1, 4, RelationType::COMMON->value, 0],
            [11, 1, 4, RelationType::EMBED->value, 0],
            [10, 2, 4711, RelationType::COMMON->value, 0],
            [10, 2, 11, RelationType::COMMON->value, 0],
            [10, 2, 4, RelationType::EMBED->value | RelationType::LINK->value, 0],
        ] as list($source, $versionNo, $destination, $type, $fieldDefinitionId)) {
            $struct = new RelationCreateStruct();
            $struct->sourceContentId = $source;
            $struct->sourceContentVersionNo = $versionNo;
            $struct->destinationContentId = $destination;
            $struct->type = $type;
            $struct->sourceFieldDefinitionId = $fieldDefinitionId;
            $id = $gateway->insertRelation($struct);
        }

        return $id;
    }

    private static function getContent(): Content
    {
        $content = new Content();
        $content->versionInfo = new VersionInfo();
        $content->versionInfo->contentInfo = new ContentInfo([
            'id' => 10,
            'mainLanguageCode' => 'eng-US',
            'alwaysAvailable' => true,
        ]);

        return $content;
    }

    private static function getField(): Field
    {
        return new Field([
            'fieldDefinitionId' => 180,
            'type' => 'ibexa_string',
            'languageCode' => 'eng-US',
            'versionNo' => 2,
        ]);
    }

    private static function getValue(): StorageFieldValue
    {
        $value = new StorageFieldValue();
        $value->dataFloat = 24.42;
        $value->dataInt = 42;
        $value->dataText = 'Test text';
        $value->sortKeyInt = 23;
        $value->sortKeyString = 'Test';

        return $value;
    }
}
