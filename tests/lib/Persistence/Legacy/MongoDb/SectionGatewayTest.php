<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Section\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Section\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\Content\Section\Gateway\MongoDb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class SectionGatewayTest extends BaseGatewayComparisonTestCase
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
            [Gateway::CONTENT_SECTION_TABLE, ContentGateway::CONTENT_ITEM_TABLE]
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'load' => [static fn (Gateway $g): array => $g->loadSectionData(2)];
        yield 'load, not there' => [static fn (Gateway $g): array => $g->loadSectionData(4711)];
        yield 'load all' => [static fn (Gateway $g): array => $g->loadAllSectionData()];
        yield 'load by identifier' => [static fn (Gateway $g): array => $g->loadSectionDataByIdentifier('users')];
        yield 'insert' => [static fn (Gateway $g): int => $g->insertSection('New', 'new')];
        yield 'insert, looks like a number' => [static function (Gateway $g): array {
            $g->insertSection('2024', '007');
            $g->insertSection('1e3', '2024');

            return [$g->loadSectionDataByIdentifier('2024'), $g->loadSectionDataByIdentifier('007'), $g->loadSectionDataByIdentifier('7')];
        }];
        yield 'update' => [static function (Gateway $g): void {
            $g->updateSection(2, 'Changed', 'changed');
        }];
        yield 'delete' => [static function (Gateway $g): void {
            $g->deleteSection(2);
        }];
        yield 'assign' => [static function (Gateway $g): void {
            $g->assignSectionToContent(5, 4);
        }];
        yield 'counts' => [static fn (Gateway $g): array => array_map(
            static fn (int $id): string => implode(' ', [
                $id,
                $g->countContentObjectsInSection($id),
                $g->countPoliciesUsingSection($id),
                $g->countRoleAssignmentsUsingSection($id),
            ]),
            range(1, 8)
        )];
    }
}
