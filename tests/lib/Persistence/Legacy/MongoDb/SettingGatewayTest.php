<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Core\Persistence\Legacy\Setting\Gateway;
use Ibexa\Core\Persistence\Legacy\Setting\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\Setting\Gateway\MongoDb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class SettingGatewayTest extends BaseGatewayComparisonTestCase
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
            [Gateway::SETTING_TABLE]
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'all' => [static function (Gateway $g): array {
            $id = $g->insertSetting('group', 'first', '"one"');
            $g->insertSetting('group', 'second', '"two"');
            $g->insertSetting('other', 'first', '"three"');
            $g->updateSetting('group', 'first', '"new"');
            $g->deleteSetting('group', 'second');

            return [
                $g->loadSetting('group', 'first'),
                $g->loadSetting('group', 'second'),
                $g->loadSettingById($id),
                $g->loadSettingById(4711),
            ];
        }];
    }
}
