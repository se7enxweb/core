<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\Content\UrlWildcard;

use Doctrine\DBAL\DriverManager;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard\Query\Criterion;
use Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Query\CriteriaConverter;
use Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Query\CriterionHandler;
use PHPUnit\Framework\TestCase;

/**
 * Two conditions of the same kind in one query keep a value each.
 *
 * @covers \Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Query\CriterionHandler\DestinationUrl
 * @covers \Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Query\CriterionHandler\SourceUrl
 * @covers \Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Query\CriterionHandler\Type
 */
final class RepeatedCriteriaTest extends TestCase
{
    /**
     * @dataProvider provideCriteria
     *
     * @param list<Criterion> $criteria
     */
    public function testEveryConditionKeepsItsValue(array $criteria): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(
            'CREATE TABLE wildcard (id INTEGER, source_url TEXT, destination_url TEXT, type INTEGER)'
        );
        foreach ([['blog', 1], ['news', 2], ['shop', 3]] as $id => [$url, $type]) {
            $connection->insert(
                'wildcard',
                ['id' => $id + 1, 'source_url' => $url, 'destination_url' => $url, 'type' => $type]
            );
        }

        $query = $connection->createQueryBuilder()->select('id')->from('wildcard')->orderBy('id');
        $query->where(
            (new CriteriaConverter([
                new CriterionHandler\LogicalOr(),
                new CriterionHandler\DestinationUrl($connection),
                new CriterionHandler\SourceUrl($connection),
                new CriterionHandler\Type(),
            ]))->convertCriteria($query, new Criterion\LogicalOr($criteria))
        );

        self::assertSame([1, 2], array_map(intval(...), $query->executeQuery()->fetchFirstColumn()));
    }

    /**
     * @return iterable<string, array{list<Criterion>}>
     */
    public static function provideCriteria(): iterable
    {
        yield 'source' => [[new Criterion\SourceUrl('blog'), new Criterion\SourceUrl('news')]];
        yield 'destination' => [[new Criterion\DestinationUrl('blog'), new Criterion\DestinationUrl('news')]];
        yield 'type' => [[new Criterion\Type(true), new Criterion\Type(false)]];
    }
}
