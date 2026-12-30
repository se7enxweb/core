<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use DateTime;
use Ibexa\Bundle\Core\Imagine\VariationPurger\MongoDbImageFileRowReader;
use Ibexa\Bundle\IO\Migration\FileLister\FileRowReader\MongoDbFileRowReader;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Contracts\Core\Search\Content\IndexerGateway as IndexerGatewayInterface;
use Ibexa\Core\FieldType\Image\ImageStorage\Gateway\DoctrineStorage as ImageStorage;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Maintenance\Gateway;
use Ibexa\Core\Search\Legacy\Content\IndexerGateway;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What commands read and repair: the list of content for a new search index, old versions, dates, files.
 */
final class MaintenanceTest extends BaseGatewayComparisonTestCase
{
    /**
     * @param callable(IndexerGatewayInterface): mixed $call
     */
    #[DataProvider('provideIndexerCalls')]
    public function testListOfContentForTheIndex(callable $call): void
    {
        $sql = new IndexerGateway($this->getDatabaseConnection());
        $mongoDb = new IndexerGateway\MongoDb($this->storage);

        $this->assertSameBehavior(
            static fn (): mixed => $call($sql),
            static fn (): mixed => $call($mongoDb)
        );
    }

    /**
     * @return iterable<string, array{callable(IndexerGatewayInterface): mixed}>
     */
    public static function provideIndexerCalls(): iterable
    {
        $since = new DateTime('@1033920000');
        foreach ([1, 3, 1000] as $size) {
            yield 'all by ' . $size => [static fn (IndexerGatewayInterface $g): array => array_merge(
                ...iterator_to_array($g->getAllContent($size), false)
            )];
            yield 'changed by ' . $size => [static fn (IndexerGatewayInterface $g): array => array_merge(
                ...iterator_to_array($g->getContentSince($since, $size), false)
            )];
            yield 'subtree by ' . $size => [static fn (IndexerGatewayInterface $g): array => array_merge(
                ...iterator_to_array($g->getContentInSubtree('/1/5/', $size), false)
            )];
        }
        yield 'numbers' => [static fn (IndexerGatewayInterface $g): array => [
            $g->countAllContent(),
            $g->countContentSince($since),
            $g->countContentInSubtree('/1/5/'),
            $g->countContentInSubtree('/9/'),
        ]];
    }

    public function testContentWithTwoLocationsIsListedOnce(): void
    {
        $location = $this->storage->findOne(LocationGateway::CONTENT_TREE_TABLE, ['node_id' => 5]);
        self::assertNotNull($location);
        unset($location['node_id']);
        $gateway = new IndexerGateway\MongoDb($this->storage);
        $count = $gateway->countContentInSubtree('/1/5/');
        $this->storage->insert(
            LocationGateway::CONTENT_TREE_TABLE,
            ['path_string' => '/1/5/99999/', 'remote_id' => 'second'] + $location
        );

        self::assertSame($count, $gateway->countContentInSubtree('/1/5/'));
        $ids = array_merge(...iterator_to_array($gateway->getContentInSubtree('/1/5/', 1), false));
        self::assertSame(array_unique($ids), $ids);
    }

    /**
     * @param callable(Gateway): mixed $call
     */
    #[DataProvider('provideRepairs')]
    public function testRepairs(callable $call): void
    {
        $sql = new Gateway\DoctrineDatabase($this->getDatabaseConnection());
        $mongoDb = new Gateway\MongoDb($this->storage);

        $this->assertSameBehavior(
            static fn (): mixed => $call($sql),
            static fn (): mixed => $call($mongoDb),
            [ContentGateway::CONTENT_FIELD_TABLE]
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideRepairs(): iterable
    {
        foreach ([null, VersionInfo::STATUS_ARCHIVED, VersionInfo::STATUS_PUBLISHED] as $status) {
            foreach ([0, 1, 5] as $keep) {
                foreach ([[], ['user', 'user_group', 'none']] as $excluded) {
                    yield sprintf('versions %s, %d, %d', $status ?? 'all', $keep, count($excluded)) => [
                        static fn (Gateway $g): array => $g->findContentWithManyVersions($keep, $status, $excluded),
                    ];
                }
            }
        }
        // The data has no dates, so other fields with numbers stand in for them
        // The command asks for the stored names
        $types = ['ezboolean', 'ezinteger', 'ezuser', 'ezselection'];
        foreach ([[null, null], [1033920000, null], [null, 1033920830], [1033920000, 1100000000]] as [$from, $to]) {
            yield sprintf('dates %d to %d', $from, $to) => [static fn (Gateway $g): array => [
                $g->countDates($types, $from, $to),
                $g->findDates($types, $from, $to, 0, 1000),
                $g->findDates($types, $from, $to, 1000, 10),
            ]];
        }
        yield 'date changed' => [static function (Gateway $g): void {
            $g->updateDate(1, 1, 1234567);
        }];
        yield 'duplicates' => [static function (Gateway $g): array {
            $results = [];
            foreach ($g->findDuplicateFields() as $field) {
                $results[] = $field + ['ids' => implode(',', $g->findDuplicateFieldIds($field))];
            }

            return $results;
        }];
        yield 'fields deleted' => [static fn (Gateway $g): int => $g->deleteFields([1, 2, 99999], 1)];
    }

    /**
     * The command changes the dates in pages, so a date on two pages would be moved twice.
     */
    public function testDatesAreSortedAndListedOnce(): void
    {
        $sql = $this->getDatabaseConnection();
        // Databases of Exponential have no unique key for the versions of a content item
        $table = ContentGateway::CONTENT_VERSION_TABLE;
        $sql->executeStatement(sprintf('CREATE TABLE versions_copy AS SELECT * FROM %s', $table));
        $sql->executeStatement(sprintf('DROP TABLE %s', $table));
        $sql->executeStatement(sprintf('ALTER TABLE versions_copy RENAME TO %s', $table));

        $field = $this->storage->findOne(ContentGateway::CONTENT_FIELD_TABLE, [], ['id' => 1]);
        self::assertNotNull($field);
        $version = $this->storage->findOne(
            $table,
            ['contentobject_id' => $field['contentobject_id'], 'version' => $field['version']]
        );
        self::assertNotNull($version);
        $date = ['data_type_string' => 'ezdate', 'data_int' => 86400] + $field;
        $rows = [
            [$table, ['id' => 90001] + $version],
            [ContentGateway::CONTENT_FIELD_TABLE, ['id' => 90003] + $date],
            [ContentGateway::CONTENT_FIELD_TABLE, ['id' => 90001] + $date],
            [ContentGateway::CONTENT_FIELD_TABLE, ['id' => 90002] + $date],
            // left over from a version that is gone
            [ContentGateway::CONTENT_FIELD_TABLE, ['id' => 90004, 'version' => 98765] + $date],
        ];
        foreach ($rows as [$rowTable, $row]) {
            $sql->insert($rowTable, $row);
            $this->storage->insert($rowTable, $row);
        }

        foreach ([new Gateway\DoctrineDatabase($sql), new Gateway\MongoDb($this->storage)] as $gateway) {
            foreach ([[null, null], [$version['modified'], $version['modified']]] as [$from, $to]) {
                $call = static fn (int $offset, int $limit): array => array_column(
                    $gateway->findDates(['ezdate'], $from, $to, $offset, $limit),
                    'id'
                );
                self::assertSame(3, $gateway->countDates(['ezdate'], $from, $to));
                self::assertSame([90001, 90002, 90003], $call(0, 10));
                self::assertSame([[90001, 90002], [90003], []], [$call(0, 2), $call(2, 2), $call(4, 2)]);
            }
        }
    }

    public function testDuplicateFields(): void
    {
        $field = $this->storage->findOne(ContentGateway::CONTENT_FIELD_TABLE, [], ['id' => 1]);
        self::assertNotNull($field);
        $sql = new Gateway\DoctrineDatabase($this->getDatabaseConnection());
        $mongoDb = new Gateway\MongoDb($this->storage);
        $before = count($mongoDb->findDuplicateFields());
        $versionNo = (int)$field['version'];
        foreach ([90001, 90002] as $id) {
            $this->storage->insert(ContentGateway::CONTENT_FIELD_TABLE, ['id' => $id] + $field);
            $this->getDatabaseConnection()->insert(ContentGateway::CONTENT_FIELD_TABLE, ['id' => $id] + $field);
        }
        $key = array_intersect_key($field, array_flip(
            ['version', 'content_type_field_definition_id', 'contentobject_id', 'language_id', 'language_code']
        ));

        foreach ([$sql, $mongoDb] as $gateway) {
            self::assertCount($before + 1, $gateway->findDuplicateFields());
            self::assertSame($before + 1, $gateway->countDuplicateFields());
            self::assertCount(1, $gateway->findDuplicateFields(1));
            self::assertSame([90001, 90002], $gateway->findDuplicateFieldIds($key));
            self::assertSame(0, $gateway->deleteFields([90001, 90002], $versionNo + 1));
            self::assertSame(2, $gateway->deleteFields([90001, 90002], $versionNo));
            self::assertCount($before, $gateway->findDuplicateFields());
        }
    }

    /**
     * Their language_id is always 0.
     */
    public function testDuplicatesInLanguagesWithoutABit(): void
    {
        $field = $this->storage->findOne(ContentGateway::CONTENT_FIELD_TABLE, [], ['id' => 1]);
        self::assertNotNull($field);
        $rows = [90001 => 'gsw-CH', 90002 => 'nds-DE', 90003 => 'gsw-CH'];
        foreach ($rows as $id => $languageCode) {
            $row = ['id' => $id, 'language_id' => 0, 'language_code' => $languageCode] + $field;
            $this->storage->insert(ContentGateway::CONTENT_FIELD_TABLE, $row);
            $this->getDatabaseConnection()->insert(ContentGateway::CONTENT_FIELD_TABLE, $row);
        }

        foreach (
            [
                new Gateway\DoctrineDatabase($this->getDatabaseConnection()),
                new Gateway\MongoDb($this->storage),
            ] as $gateway
        ) {
            $duplicates = array_values(array_filter(
                $gateway->findDuplicateFields(),
                static fn (array $duplicate): bool => (int)$duplicate['language_id'] === 0
            ));
            self::assertSame(['gsw-CH'], array_column($duplicates, 'language_code'));
            self::assertSame([90003], $gateway->findDuplicateFieldIds($duplicates[0]));
        }
    }

    /**
     * Versions can be left over from content that is gone. The command could not load it.
     */
    public function testVersionsWithoutContentOrTypeAreNotListed(): void
    {
        $sql = $this->getDatabaseConnection();
        foreach ([[4, ['content_type_id' => 98765]], [10, null]] as [$contentId, $values]) {
            if ($values === null) {
                $sql->delete(ContentGateway::CONTENT_ITEM_TABLE, ['id' => $contentId]);
                $this->storage->delete(ContentGateway::CONTENT_ITEM_TABLE, ['id' => $contentId]);
            } else {
                $sql->update(ContentGateway::CONTENT_ITEM_TABLE, $values, ['id' => $contentId]);
                $this->storage->update(ContentGateway::CONTENT_ITEM_TABLE, ['id' => $contentId], $values);
            }
            self::assertGreaterThan(
                0,
                $this->storage->count(
                    ContentGateway::CONTENT_VERSION_TABLE,
                    ['contentobject_id' => $contentId, 'status' => VersionInfo::STATUS_PUBLISHED]
                )
            );
        }

        foreach ([[], ['user_group']] as $excluded) {
            $call = static fn (Gateway $g): array => $g->findContentWithManyVersions(
                0,
                VersionInfo::STATUS_PUBLISHED,
                $excluded
            );
            $ids = $call(new Gateway\MongoDb($this->storage));
            self::assertNotEmpty($ids);
            self::assertSame([], array_intersect([4, 10], $ids));
            $this->assertSameBehavior(
                static fn (): array => $call(new Gateway\DoctrineDatabase($sql)),
                static fn (): array => $ids
            );
        }
    }

    public function testListsOfFiles(): void
    {
        $this->storage->insert('ibexa_binary_file', [
            'contentobject_attribute_id' => 500,
            'version' => 1,
            'filename' => 'abc.pdf',
            'mime_type' => 'application/pdf',
            'original_filename' => 'A.pdf',
        ]);
        foreach (['var/a.jpg', '', 'var/b.jpg'] as $path) {
            $this->storage->insert(
                ImageStorage::IMAGE_FILE_TABLE,
                ['contentobject_attribute_id' => 500, 'filepath' => $path]
            );
        }

        $files = new MongoDbFileRowReader($this->storage, 'ibexa_binary_file');
        $files->init();
        self::assertSame(1, $files->getCount());
        self::assertSame('application/abc.pdf', $files->getRow());
        self::assertNull($files->getRow());

        $images = new MongoDbImageFileRowReader($this->storage);
        $images->init();
        $paths = [];
        while (($path = $images->getRow()) !== null) {
            $paths[] = $path;
        }
        self::assertContains('var/a.jpg', $paths);
        self::assertContains('var/b.jpg', $paths);
        self::assertCount($images->getCount(), $paths);
    }
}
