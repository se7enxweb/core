<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\URL\URL;
use Ibexa\Contracts\Core\Repository\Values\URL\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\URL\Query\SortClause;
use Ibexa\Core\Persistence\Doctrine\JoinedTablesTracker;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\URL\Gateway;
use Ibexa\Core\Persistence\Legacy\URL\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\URL\Gateway\MongoDb;
use Ibexa\Core\Persistence\Legacy\URL\Query\CriteriaConverter;
use Ibexa\Core\Persistence\Legacy\URL\Query\CriterionHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class UrlGatewayTest extends BaseGatewayComparisonTestCase
{
    protected function insertFixtures(): void
    {
        parent::insertFixtures();
        $connection = $this->getDatabaseConnection();
        $connection->executeStatement('DELETE FROM ' . DoctrineDatabase::URL_LINK_TABLE);
        $connection->executeStatement('DELETE FROM ' . DoctrineDatabase::URL_TABLE);
        $this->insertDatabaseFixture(__DIR__ . '/../URL/Gateway/_fixtures/urls.php');

        // Every address is used by some fields of the content that is there
        $fields = $connection->fetchAllAssociative(
            sprintf('SELECT id, version FROM %s ORDER BY id, version', ContentGateway::CONTENT_FIELD_TABLE)
        );
        foreach ($fields as $i => $field) {
            if ($i % 4 !== 3) {
                $connection->insert(DoctrineDatabase::URL_LINK_TABLE, [
                    'contentobject_attribute_id' => $field['id'],
                    'contentobject_attribute_version' => $field['version'],
                    'url_id' => 23 + intdiv($i, 7) % 2,
                ]);
            }
        }
    }

    /**
     * @param callable(Gateway): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testSameAsSql(callable $call): void
    {
        $mongoDb = new MongoDb($this->storage);

        $this->assertSameBehavior(
            fn (): mixed => $call($this->createSqlGateway()),
            static fn (): mixed => $call($mongoDb),
            [DoctrineDatabase::URL_TABLE]
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'update' => [static function (Gateway $g): void {
            $url = new URL();
            $url->id = 24;
            $url->url = 'https://example.com/';
            $url->originalUrlMd5 = md5('https://example.com/');
            $url->modified = 1700000000;
            $url->lastChecked = 1700000001;
            $url->isValid = false;
            $g->updateUrl($url);
        }];
        yield 'load' => [static fn (Gateway $g): array => [
            $g->loadUrlData(23),
            $g->loadUrlData(4711),
            $g->loadUrlDataByUrl('https://doc.ezplatform.com/en/latest/'),
            $g->loadUrlDataByUrl('nothing'),
        ]];
        yield 'usages' => [static fn (Gateway $g): array => [
            $g->findUsages(23),
            $g->findUsages(24),
            $g->findUsages(25),
        ]];

        $sections = new Criterion\SectionId([1, 2]);
        $names = new Criterion\SectionIdentifier(['users', 'media']);
        $criteria = [
            'all' => new Criterion\MatchAll(),
            'none' => new Criterion\MatchNone(),
            'text' => new Criterion\Pattern('EZPLATFORM'),
            'valid' => new Criterion\Validity(true),
            'not valid' => new Criterion\Validity(false),
            'and' => new Criterion\LogicalAnd([new Criterion\Pattern('doc'), new Criterion\Pattern('bicycle')]),
            'or' => new Criterion\LogicalOr([new Criterion\Pattern('USER'), new Criterion\Pattern('bicycle')]),
            'not' => new Criterion\LogicalNot(new Criterion\Pattern('bicycle')),
            'visible' => new Criterion\VisibleOnly(),
            'section' => $sections,
            'section that is not there' => new Criterion\SectionId([4711]),
            'section name' => $names,
            'visible in a section' => new Criterion\LogicalAnd([new Criterion\VisibleOnly(), $sections]),
            'visible, by section name' => new Criterion\LogicalAnd([$names, new Criterion\VisibleOnly()]),
        ];
        foreach ($criteria as $name => $criterion) {
            yield 'find ' . $name => [static function (Gateway $g) use ($criterion): string {
                $found = $g->find($criterion, 0, 10, [new SortClause\URL(SortClause::SORT_DESC)]);

                return json_encode([$found['count'], array_column($found['rows'], 'id')], JSON_THROW_ON_ERROR);
            }];
        }
        yield 'find a page' => [static fn (Gateway $g): array => $g->find(
            new Criterion\MatchAll(),
            1,
            1,
            [new SortClause\Id()]
        )];
        yield 'find after the end' => [static fn (Gateway $g): array => $g->find(new Criterion\MatchAll(), 9, 1)];
        yield 'find all without a count' => [
            static fn (Gateway $g): array => $g->find(new Criterion\MatchAll(), 0, -1, [], false),
        ];
        yield 'find nothing without a count' => [
            static fn (Gateway $g): array => $g->find(new Criterion\MatchAll(), 0, 0, [], false),
        ];
    }

    private function createSqlGateway(): DoctrineDatabase
    {
        $tracker = new JoinedTablesTracker();

        return new DoctrineDatabase($this->getDatabaseConnection(), new CriteriaConverter([
            new CriterionHandler\MatchAll(),
            new CriterionHandler\MatchNone(),
            new CriterionHandler\LogicalAnd(),
            new CriterionHandler\LogicalOr(),
            new CriterionHandler\LogicalNot(),
            new CriterionHandler\Pattern($this->getDatabaseConnection()),
            new CriterionHandler\Validity(),
            new CriterionHandler\VisibleOnly($tracker),
            new CriterionHandler\SectionId($tracker),
            new CriterionHandler\SectionIdentifier($tracker),
        ]));
    }
}
