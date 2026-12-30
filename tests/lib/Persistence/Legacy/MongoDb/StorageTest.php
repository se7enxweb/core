<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\MongoDb\TooManyIdsException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Data an Exponential installation can have written, and queries that must find it.
 */
#[CoversClass(Storage::class)]
final class StorageTest extends BaseGatewayComparisonTestCase
{
    private const string TABLE = 'ibexa_section';

    public function testFindsWhatAnOlderExponentialStored(): void
    {
        // a number where text belongs, and fields that are missing
        $this->storage->getConnection()->insert('ezsection', ['id' => 90, 'name' => 2024]);

        self::assertSame('2024', $this->storage->findOne(self::TABLE, ['name' => '2024'])['name'] ?? null);
        // a missing field counts as one with its default, and one without a default as NULL
        $isFound = fn (array $filter): bool => $this->storage->count(self::TABLE, ['id' => 90] + $filter) === 1;
        self::assertTrue($isFound(['navigation_part_identifier' => 'ezcontentnavigationpart']));
        self::assertTrue($isFound(['navigation_part_identifier' => ['lt' => 'f']]));
        self::assertFalse($isFound(['navigation_part_identifier' => ['gt' => 'f']]));
        self::assertFalse($isFound(['identifier' => '']));
        self::assertNotContains(90, $this->storage->findColumn(self::TABLE, 'id', ['name' => ['not' => '2024']]));
    }

    public function testUpdateKeepsFieldsOnlyExponentialKnows(): void
    {
        $this->storage->getConnection()->insert('ezsection', ['id' => 91, 'name' => 'A', 'extra' => 'kept']);

        self::assertSame(1, $this->storage->update(self::TABLE, ['id' => 91], ['name' => 'B']));
        self::assertSame(
            ['id' => 91, 'name' => 'B', 'extra' => 'kept'],
            $this->storage->getConnection()->findOne('ezsection', ['id' => 91])
        );
    }

    public function testColumnsAndFieldTypesHaveTheNamesOfExponential(): void
    {
        $filter = ['content_type_id' => 1, 'status' => 0, 'data_type_string' => 'ibexa_string'];
        $rows = $this->storage->find('ibexa_content_type_field_definition', $filter, ['placement' => 1]);

        self::assertNotEmpty($rows);
        // Not translated back: whoever asks a gateway resolves it, on SQL too
        self::assertSame('ezstring', $rows[0]['data_type_string']);
        self::assertSame(
            count($rows),
            $this->storage->getConnection()->count(
                'ezcontentclass_attribute',
                ['contentclass_id' => 1, 'version' => 0, 'data_type_string' => 'ezstring']
            )
        );
    }

    public function testAsManyIdsAsPossible(): void
    {
        $ids = range(1, Storage::MOST_IDS);

        self::assertSame(
            $this->storage->count(self::TABLE),
            $this->storage->count(self::TABLE, ['id' => ['ids' => $ids]])
        );
    }

    public function testTooManyIdsAreRefusedWithTheirNumber(): void
    {
        $half = range(1, intdiv(Storage::MOST_IDS, 2));

        $this->expectException(TooManyIdsException::class);
        $this->expectExceptionMessage('a list of 1000001 ids, MongoDB takes up to 1000000 in one query');
        $this->storage->count(self::TABLE, ['id' => ['ids' => $half], 'nor' => [['id' => ['ids' => [...$half, 0]]]]]);
    }

    public function testConditions(): void
    {
        $ids = fn (array $filter): array => $this->sorted($this->storage->findColumn('ibexa_content_tree', 'node_id', $filter));

        self::assertSame($ids(['depth' => ['gte' => 2]]), $ids(['or' => [['depth' => 2], ['depth' => ['gt' => 2]]]]));
        self::assertSame([], $ids(['or' => []]));
        self::assertSame([], $ids(['node_id' => ['in' => []]]));
        // As in SQL, no bit at all fits nothing
        self::assertSame([], $ids(['depth' => ['bits' => 0]]));
        self::assertSame($ids(['depth' => ['in' => [1, 3, 5, 7]]]), $ids(['depth' => ['bits' => 1]]));
        self::assertSame($ids(['path_string' => ['prefix' => '/1/5/']]), $ids(['path_string' => ['gte' => '/1/5/', 'lt' => '/1/50']]));
        self::assertContains(5, $ids(['path_string' => ['prefix' => '/1/5/']]));
    }

    public function testEveryRowIsNeverDeleted(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->storage->delete(self::TABLE, []);
    }

    /**
     * @param array<int, mixed> $values
     *
     * @return array<int, mixed>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
