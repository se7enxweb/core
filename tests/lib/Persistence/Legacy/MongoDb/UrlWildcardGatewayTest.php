<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\Content\UrlWildcard;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard\Query\SortClause;
use Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Gateway\MongoDb;
use Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Query\CriteriaConverter;
use Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Query\CriterionHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class UrlWildcardGatewayTest extends BaseGatewayComparisonTestCase
{
    protected function insertFixtures(): void
    {
        parent::insertFixtures();
        $this->insertDatabaseFixture(__DIR__ . '/../Content/UrlWildcard/Gateway/_fixtures/urlwildcards.php');
    }

    /**
     * @param callable(Gateway): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testSameAsSql(callable $call): void
    {
        $sql = new DoctrineDatabase($this->getDatabaseConnection(), new CriteriaConverter([
            new CriterionHandler\MatchAll(),
            new CriterionHandler\MatchNone(),
            new CriterionHandler\LogicalAnd(),
            new CriterionHandler\LogicalOr(),
            new CriterionHandler\LogicalNot(),
            new CriterionHandler\SourceUrl($this->getDatabaseConnection()),
            new CriterionHandler\DestinationUrl($this->getDatabaseConnection()),
            new CriterionHandler\Type(),
        ]));
        $mongoDb = new MongoDb($this->storage);

        $this->assertSameBehavior(
            static fn (): mixed => $call($sql),
            static fn (): mixed => $call($mongoDb),
            [Gateway::URL_WILDCARD_TABLE]
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'insert' => [static fn (Gateway $g): int => $g->insertUrlWildcard(new UrlWildcard([
            'sourceUrl' => '/contact-information/*',
            'destinationUrl' => '/contact/{1}/',
            'forward' => true,
        ]))];
        yield 'update' => [static function (Gateway $g): void {
            $g->updateUrlWildcard(2, '/a/*', '/b/{1}', true);
        }];
        yield 'delete' => [static function (Gateway $g): void {
            $g->deleteUrlWildcard(2);
        }];
        yield 'load' => [static fn (Gateway $g): array => [
            $g->loadUrlWildcardData(1),
            $g->loadUrlWildcardData(99),
            $g->loadUrlWildcardBySourceUrl('repository/*'),
            $g->loadUrlWildcardBySourceUrl('nothing'),
        ]];
        yield 'list' => [static fn (Gateway $g): array => [
            $g->loadUrlWildcardsData(),
            $g->loadUrlWildcardsData(1, 1),
            [$g->countAll()],
        ]];

        $criteria = [
            'all' => new Criterion\MatchAll(),
            'none' => new Criterion\MatchNone(),
            'source' => new Criterion\SourceUrl('REPO'),
            'destination' => new Criterion\DestinationUrl('o/'),
            'type' => new Criterion\Type(true),
            'and' => new Criterion\LogicalAnd([new Criterion\SourceUrl('o'), new Criterion\DestinationUrl('dev')]),
            'or' => new Criterion\LogicalOr([new Criterion\SourceUrl('dev'), new Criterion\DestinationUrl('info')]),
            'not' => new Criterion\LogicalNot(new Criterion\SourceUrl('dev')),
        ];
        foreach ($criteria as $name => $criterion) {
            yield 'find ' . $name => [static function (Gateway $g) use ($criterion): string {
                $found = $g->find($criterion, 0, 10, [new SortClause\DestinationUrl(SortClause::SORT_DESC)]);

                return json_encode([$found['count'], array_column($found['rows'], 'id')], JSON_THROW_ON_ERROR);
            }];
        }
        yield 'find a page' => [static fn (Gateway $g): array => $g->find(new Criterion\MatchAll(), 2, 2)];
        yield 'find after the end' => [static fn (Gateway $g): array => $g->find(new Criterion\MatchAll(), 9, 2)];
        yield 'find without a count' => [
            static fn (Gateway $g): array => $g->find(new Criterion\MatchAll(), 0, 1, [], false),
        ];
        yield 'find nothing without a count' => [
            static fn (Gateway $g): array => $g->find(new Criterion\MatchAll(), 0, 0, [], false),
        ];
    }
}
