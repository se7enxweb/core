<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\UserPreference\UserPreferenceSetStruct;
use Ibexa\Core\Persistence\Legacy\UserPreference\Gateway;
use Ibexa\Core\Persistence\Legacy\UserPreference\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\UserPreference\Gateway\MongoDb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class UserPreferenceGatewayTest extends BaseGatewayComparisonTestCase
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
            [DoctrineDatabase::TABLE_USER_PREFERENCES]
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'set and read' => [static function (Gateway $g): array {
            foreach (['a' => '1', 'b' => '2', 'c' => '3'] as $name => $value) {
                $g->setUserPreference(self::getPreference($name, $value));
            }
            $g->setUserPreference(self::getPreference('b', 'new'));

            return [
                $g->getUserPreferenceByUserIdAndName(14, 'b'),
                $g->getUserPreferenceByUserIdAndName(14, 'z'),
                $g->loadUserPreferences(14),
                $g->loadUserPreferences(14, 1, 1),
                [$g->countUserPreferences(14), $g->countUserPreferences(4711)],
            ];
        }];
    }

    private static function getPreference(
        string $name,
        string $value
    ): UserPreferenceSetStruct {
        $struct = new UserPreferenceSetStruct();
        $struct->userId = 14;
        $struct->name = $name;
        $struct->value = $value;

        return $struct;
    }
}
