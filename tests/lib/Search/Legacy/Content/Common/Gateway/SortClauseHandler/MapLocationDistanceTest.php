<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Search\Legacy\Content\Common\Gateway\SortClauseHandler;

use Doctrine\DBAL\DriverManager;
use Ibexa\Contracts\Core\Persistence\Content\Language\Handler as LanguageHandler;
use Ibexa\Contracts\Core\Persistence\Content\Type\Handler as ContentTypeHandler;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\LanguagePriorityConditionBuilder;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\SortClauseHandler\MapLocationDistance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MapLocationDistance::class)]
final class MapLocationDistanceTest extends TestCase
{
    /**
     * "Nearest to the equator place first, then nearest to the northern one": a degree of longitude is half as long at
     * 60 degrees north as at the equator, and each distance needs the length for its own place.
     */
    public function testNearestFirstWithTwoPlacesOfDifferentLatitude(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(
            'CREATE TABLE place (name TEXT, latitude DOUBLE PRECISION, longitude DOUBLE PRECISION)'
        );
        $connection->insert('place', ['name' => '10 degrees east', 'latitude' => 0, 'longitude' => 10]);
        $connection->insert('place', ['name' => '6 degrees north', 'latitude' => 6, 'longitude' => 0]);

        $languageHandler = self::createStub(LanguageHandler::class);
        $handler = new MapLocationDistance(
            $connection,
            $languageHandler,
            self::createStub(ContentTypeHandler::class),
            new LanguagePriorityConditionBuilder($connection, $languageHandler)
        );
        $query = $connection->createQueryBuilder()->select('c.name')->from('place', 'c');
        foreach ([0.0, 60.0] as $number => $latitude) {
            $sortClause = new SortClause\MapLocationDistance('place', 'location', $latitude, 0.0);
            foreach ($handler->applySelect($query, $sortClause, $number) as $column) {
                $query->addOrderBy($column);
            }
            $alias = 'sort_table_ibexa_map_location_' . $number;
            $query->innerJoin('c', 'place', $alias, $alias . '.name = c.name');
        }
        $rows = $query->executeQuery()->fetchAllNumeric();

        self::assertSame(['6 degrees north', '10 degrees east'], array_column($rows, 0));
        // the squares of the distances: 6^2 and 10^2, then 54^2 and 60^2 + (10 * 0.5)^2
        self::assertEqualsWithDelta([[36, 2916], [100, 3625]], array_map(
            static fn (array $row): array => array_slice($row, 1),
            $rows
        ), 0.001);
    }
}
