<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\URL\Query\CriterionHandler;

use Doctrine\DBAL\DriverManager;
use Ibexa\Contracts\Core\Repository\Values\URL\Query\Criterion;
use Ibexa\Core\Persistence\Doctrine\JoinedTablesTracker;
use Ibexa\Core\Persistence\Legacy\URL\Query\CriteriaConverter;
use Ibexa\Core\Persistence\Legacy\URL\Query\CriterionHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Two conditions of the same kind in one query keep a value each.
 */
#[CoversClass(CriterionHandler\Pattern::class)]
#[CoversClass(CriterionHandler\SectionId::class)]
#[CoversClass(CriterionHandler\SectionIdentifier::class)]
#[CoversClass(CriterionHandler\Validity::class)]
final class RepeatedCriteriaTest extends TestCase
{
    /**
     * @param list<Criterion> $criteria
     */
    #[DataProvider('provideCriteria')]
    public function testEveryConditionKeepsItsValue(array $criteria): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (
            [
                'ibexa_url (id INTEGER, url TEXT, is_valid INTEGER)',
                'ibexa_url_content_link (url_id INTEGER, contentobject_attribute_id INTEGER, contentobject_attribute_version INTEGER)',
                'ibexa_content_field (id INTEGER, version INTEGER, contentobject_id INTEGER)',
                'ibexa_content (id INTEGER, section_id INTEGER)',
                'ibexa_section (id INTEGER, identifier TEXT)',
            ] as $table
        ) {
            $connection->executeStatement('CREATE TABLE ' . $table);
        }
        // the ids of a URL, its field, content item and section are the same
        foreach ([1 => ['blog', 1], 2 => ['news', 0], 3 => ['shop', 2]] as $id => [$name, $isValid]) {
            $connection->insert('ibexa_url', ['id' => $id, 'url' => $name, 'is_valid' => $isValid]);
            $connection->insert(
                'ibexa_url_content_link',
                ['url_id' => $id, 'contentobject_attribute_id' => $id, 'contentobject_attribute_version' => 1]
            );
            $connection->insert('ibexa_content_field', ['id' => $id, 'version' => 1, 'contentobject_id' => $id]);
            $connection->insert('ibexa_content', ['id' => $id, 'section_id' => $id]);
            $connection->insert('ibexa_section', ['id' => $id, 'identifier' => $name]);
        }

        $tracker = new JoinedTablesTracker();
        $query = $connection->createQueryBuilder()->select('url.id')->from('ibexa_url', 'url')->orderBy('url.id');
        $query->where(
            (new CriteriaConverter([
                new CriterionHandler\LogicalOr(),
                new CriterionHandler\Pattern(),
                new CriterionHandler\SectionId($tracker),
                new CriterionHandler\SectionIdentifier($tracker),
                new CriterionHandler\Validity(),
            ]))->convertCriteria($query, new Criterion\LogicalOr($criteria))
        );

        self::assertSame([1, 2], array_map(intval(...), $query->executeQuery()->fetchFirstColumn()));
    }

    /**
     * @return iterable<string, array{list<Criterion>}>
     */
    public static function provideCriteria(): iterable
    {
        yield 'pattern' => [[new Criterion\Pattern('blog'), new Criterion\Pattern('news')]];
        yield 'section id' => [[new Criterion\SectionId([1]), new Criterion\SectionId([2])]];
        yield 'section identifier' => [
            [new Criterion\SectionIdentifier(['blog']), new Criterion\SectionIdentifier(['news'])],
        ];
        yield 'validity' => [[new Criterion\Validity(true), new Criterion\Validity(false)]];
    }
}
