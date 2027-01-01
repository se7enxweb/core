<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Core\Persistence\Legacy\SharedDatabase\ChangeReader;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\MongoDbChangeReader;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\MongoDb as SiteData;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDbChangeReader::class)]
final class ChangeReaderTest extends BaseGatewayComparisonTestCase
{
    private ChangeReader $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reader = new MongoDbChangeReader(
            $this->storage->getConnection(),
            $this->storage,
            new SiteData($this->storage, ConnectionSettings::fromUrl((string)MongoDbDatabase::getUrl()))
        );
        // One time for all, so that the tests choose what is new
        $this->storage->update('ibexa_content_tree', [], ['modified_subnode' => 1000]);
    }

    public function testChangedLocationsAreFoundNewestFirst(): void
    {
        self::assertSame(1000, $this->reader->findLatestTime(5000));
        self::assertSame(0, $this->reader->findLatestTime(999));
        self::assertSame([], $this->reader->readChanges(1000, [])['locations']);

        $this->storage->update('ibexa_content_tree', ['node_id' => 5], ['modified_subnode' => 2000]);
        $this->storage->update('ibexa_content_tree', ['node_id' => 2], ['modified_subnode' => 3000]);
        $locations = $this->reader->readChanges(1500, [])['locations'];

        self::assertSame([2, 5], array_keys($locations));
        $row = $this->storage->findOne('ibexa_content_tree', ['node_id' => 5]);
        self::assertNotNull($row);
        self::assertSame(
            ['content' => $row['contentobject_id'], 'path' => $row['path_string'], 'time' => 2000],
            $locations[5]
        );
        self::assertSame(3000, $this->reader->findLatestTime(5000));
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $change
     */
    #[DataProvider('provideSmallChanges')]
    public function testChangeOfASmallCollectionIsSeen(
        string $table,
        array $filter,
        array $change
    ): void {
        $before = $this->reader->readChanges(1000, []);
        self::assertSame($before, $this->reader->readChanges(1000, []));

        if ($change === []) {
            self::assertGreaterThan(0, $this->storage->delete($table, $filter));
        } else {
            self::assertGreaterThan(0, $this->storage->update($table, $filter, $change));
        }

        self::assertNotSame($before['small'], $this->reader->readChanges(1000, [])['small']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, mixed>}>
     */
    public static function provideSmallChanges(): iterable
    {
        yield 'section' => ['ibexa_section', ['id' => 1], ['name' => 'Another']];
        yield 'state' => ['ibexa_object_state', ['id' => 1], ['priority' => 7]];
        yield 'state name' => ['ibexa_object_state_language', ['contentobject_state_id' => 1], ['name' => 'Another']];
        yield 'language' => ['ibexa_content_language', ['id' => 2], ['disabled' => 1]];
        yield 'role' => ['ibexa_role', ['id' => 1], ['name' => 'Another']];
        yield 'policy' => ['ibexa_policy', ['role_id' => 1], []];
        yield 'role assignment' => ['ibexa_user_role', ['role_id' => 1], []];
        yield 'content type' => ['ibexa_content_type', ['id' => 1, 'status' => 0], ['modified' => 1999999999]];
    }

    /**
     * @param array<string, scalar> $row
     * @param array<string, scalar> $change
     */
    #[DataProvider('provideExtraLanguageChanges')]
    public function testChangeOfAnExtraLanguageIsSeen(
        string $table,
        array $row,
        array $change
    ): void {
        self::assertSame([], $this->reader->findOptionalTables());
        $tables = $this->reader->findOptionalTables(true);
        self::assertSame(['exp_language', 'exp_state_translation'], $tables);

        $empty = $this->reader->readChanges(1000, $tables)['small'];
        self::assertSame($this->reader->readChanges(1000, [])['small'], $empty);

        $this->storage->insert($table, $row);
        $inserted = $this->reader->readChanges(1000, $tables)['small'];
        self::assertNotSame($empty, $inserted);
        self::assertSame(1, $this->storage->update($table, [], $change));
        self::assertNotSame($inserted, $this->reader->readChanges(1000, $tables)['small']);

        // Nobody looks there before Exponential has switched these languages on
        self::assertSame($empty, $this->reader->readChanges(1000, [])['small']);
    }

    /**
     * @return iterable<string, array{string, array<string, scalar>, array<string, scalar>}>
     */
    public static function provideExtraLanguageChanges(): iterable
    {
        $language = ['id' => 1000000001, 'locale' => 'gsw-CH', 'name' => 'Swiss', 'disabled' => 0];
        yield 'name of a language' => ['exp_language', $language, ['name' => 'Another']];
        yield 'disabled language' => ['exp_language', $language, ['disabled' => 1]];
        yield 'name of a state' => [
            'exp_state_translation',
            ['owner_type' => 1, 'owner_id' => 1, 'language_id' => 1000000001, 'name' => 'Offe', 'description' => ''],
            ['name' => 'Another'],
        ];
    }

    public function testMoreLocationsThanAreToldApart(): void
    {
        $rows = [];
        for ($id = 100001; $id <= 100000 + ChangeReader::MAX_LOCATIONS + 5; ++$id) {
            $rows[] = [
                'contentobject_id' => $id, 'path_string' => "/1/2/$id/", 'modified_subnode' => $id,
                'path_identification_string' => "n$id", 'parent_node_id' => 2, 'main_node_id' => $id, 'remote_id' => "r$id",
            ];
        }
        $this->storage->insertAll('ibexa_content_tree', $rows);
        $latest = $this->storage->find('ibexa_content_tree', [], ['modified_subnode' => -1], 0, 1)[0];

        $locations = $this->reader->readChanges(1000, [])['locations'];
        self::assertCount(ChangeReader::MAX_LOCATIONS + 1, $locations);
        self::assertSame((int)$latest['node_id'], array_key_first($locations));
    }

    /**
     * Asked every two seconds, on sites with up to a million locations.
     */
    public function testLargeCollectionsAreReadWithAnIndex(): void
    {
        $locations = $this->countUses('ezcontentobject_tree', 'modified_subnode');
        $addresses = $this->countUses('ezurlalias_ml', 'ezurlalias_ml_id');

        $this->reader->findLatestTime(5000);
        self::assertSame($locations + 1, $this->countUses('ezcontentobject_tree', 'modified_subnode'));

        $this->reader->readChanges(1000, []);
        self::assertSame($locations + 2, $this->countUses('ezcontentobject_tree', 'modified_subnode'));
        self::assertSame($addresses + 1, $this->countUses('ezurlalias_ml', 'ezurlalias_ml_id'));
    }

    /**
     * How often the server has used an index, as it counts itself.
     */
    private function countUses(
        string $collection,
        string $index
    ): int {
        $rows = $this->storage->getConnection()->aggregate($collection, [
            ['$indexStats' => (object)[]],
            ['$match' => ['name' => $index]],
            ['$project' => ['uses' => '$accesses.ops']],
        ]);
        self::assertCount(1, $rows, "There is no index $index");

        return (int)$rows[0]['uses'];
    }

    public function testNewAliasIsSeen(): void
    {
        $before = $this->reader->readChanges(1000, [])['alias'];
        $this->storage->insert('ibexa_url_alias_ml', [
            'id' => $before + 1, 'link' => $before + 1, 'parent' => 0, 'text' => 'new', 'text_md5' => md5('new'),
            'action' => 'eznode:2', 'action_type' => 'eznode', 'lang_mask' => 2,
        ]);

        self::assertSame($before + 1, $this->reader->readChanges(1000, [])['alias']);
    }

    public function testSumsTellWhatWasKnownFromWhatIsNew(): void
    {
        $first = $this->reader->readSums([]);
        self::assertSame('0/0', $first['ezcontentobject']['known']);
        $sum = 0;
        $rows = $this->storage->find('ibexa_content');
        foreach ($rows as $row) {
            $sum += $row['id'] * ($row['section_id'] + 1) % 1000003;
        }
        self::assertSame(count($rows) . '/' . $sum, $first['ezcontentobject']['all']);
        $sum = 0;
        $rows = $this->storage->find('ibexa_content_tree');
        foreach ($rows as $row) {
            $sum += $row['node_id'] * (($row['main_node_id'] ?? 0) + 3 * $row['parent_node_id'] + 1) % 1000003;
        }
        self::assertSame(count($rows) . '/' . $sum, $first['ezcontentobject_tree']['all']);

        $lastIds = array_column(
            array_map(static fn (string $table, array $s): array => [$table, $s['last']], array_keys($first), $first),
            1,
            0
        );
        $this->storage->insert('ibexa_content', ['id' => $lastIds['ezcontentobject'] + 1, 'section_id' => 1]);
        $second = $this->reader->readSums($lastIds);
        self::assertSame($first['ezcontentobject']['all'], $second['ezcontentobject']['known']);
        self::assertNotSame($first['ezcontentobject']['all'], $second['ezcontentobject']['all']);

        $this->storage->update('ibexa_content', ['id' => 4], ['section_id' => 5]);
        self::assertNotSame(
            $first['ezcontentobject']['all'],
            $this->reader->readSums($lastIds)['ezcontentobject']['known']
        );
    }

    public function testRelatedContent(): void
    {
        foreach ([[4, 1, 10], [4, 2, 10], [4, 2, 11], [12, 1, 13]] as [$from, $version, $to]) {
            $this->storage->insert('ibexa_content_relation', [
                'from_contentobject_id' => $from, 'from_contentobject_version' => $version, 'to_contentobject_id' => $to,
            ]);
        }

        self::assertEqualsCanonicalizing([10, 11], $this->reader->findRelatedContent([4]));
        self::assertSame([], $this->reader->findRelatedContent([]));
    }
}
