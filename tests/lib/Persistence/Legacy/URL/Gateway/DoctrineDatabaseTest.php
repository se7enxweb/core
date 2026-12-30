<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\URL\Gateway;

use Ibexa\Contracts\Core\Repository\Values\URL\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\URL\Query\Criterion\MatchAll as MatchAllCriterion;
use Ibexa\Core\Persistence\Legacy\URL\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\URL\Query\CriteriaConverter;
use Ibexa\Core\Persistence\Legacy\URL\Query\CriterionHandler;
use Ibexa\Core\Persistence\Legacy\URL\Query\CriterionHandler\MatchAll;
use Ibexa\Tests\Core\Persistence\Legacy\TestCase;

/**
 * @covers \DoctrineDatabase
 */
class DoctrineDatabaseTest extends TestCase
{
    /**
     * Database gateway to test.
     *
     * @var DoctrineDatabase
     */
    private $gateway;

    /** @var array[] */
    private $fixtureData;

    protected function setUp(): void
    {
        parent::setUp();

        $fixtureLocation = __DIR__ . '/_fixtures/urls.php';
        $this->fixtureData = (require $fixtureLocation)[DoctrineDatabase::URL_TABLE];
        $this->insertDatabaseFixture($fixtureLocation);
        $this->initGateway();
    }

    public function testLoadUrlData(): void
    {
        $row = $this->gateway->loadUrlData(23);

        self::assertEquals(
            $this->fixtureData[0],
            $row[0]
        );
    }

    public function testLoadUrlDataByUrl(): void
    {
        $rows = $this->gateway->loadUrlDataByUrl('https://doc.ibexa.co/display/USER/');

        self::assertEquals(
            $this->fixtureData[0],
            $rows[0]
        );
    }

    public function testFind(): void
    {
        $criterion = new MatchAllCriterion();
        $results = $this->gateway->find($criterion, 0, 10);

        self::assertEquals(
            [
                'count' => count($this->fixtureData),
                'rows' => $this->fixtureData,
            ],
            $results
        );
    }

    public function testFindWithDisabledCounting(): void
    {
        $criterion = new MatchAllCriterion();
        $results = $this->gateway->find($criterion, 0, 10, [], false);

        self::assertEquals(
            [
                'count' => null,
                'rows' => $this->fixtureData,
            ],
            $results
        );
    }

    public function testFindWithSeveralConditionsOfOneKind(): void
    {
        $user = new Criterion\Pattern('USER');
        $bicycle = new Criterion\Pattern('bicycle');
        $valid = new Criterion\Validity(true);
        $invalid = new Criterion\Validity(false);

        self::assertSame([23, 25], $this->findIds(new Criterion\LogicalOr([$user, $bicycle])));
        self::assertSame([], $this->findIds(new Criterion\LogicalAnd([$user, $bicycle])));
        self::assertSame([23, 24, 25], $this->findIds(new Criterion\LogicalOr([$valid, $invalid])));
        self::assertSame([], $this->findIds(new Criterion\LogicalAnd([$valid, $invalid])));
    }

    public function testFindWithSeveralSectionIds(): void
    {
        $this->linkUrlsToContent();

        self::assertSame([23, 25], $this->findIds(new Criterion\LogicalOr([
            new Criterion\SectionId([23]),
            new Criterion\SectionId([25]),
        ])));
    }

    public function testFindWithSeveralSectionIdentifiers(): void
    {
        $this->linkUrlsToContent();

        self::assertSame([23, 25], $this->findIds(new Criterion\LogicalOr([
            new Criterion\SectionIdentifier(['first']),
            new Criterion\SectionIdentifier(['third']),
        ])));
    }

    public function testFindWithSeveralConditionsOnVisibleContent(): void
    {
        $this->linkUrlsToContent();

        self::assertSame([23, 25], $this->findIds(new Criterion\LogicalAnd([
            new Criterion\VisibleOnly(),
            new Criterion\VisibleOnly(),
        ])));
        self::assertSame([25], $this->findIds(new Criterion\LogicalAnd([
            new Criterion\VisibleOnly(),
            new Criterion\SectionIdentifier(['second', 'third']),
        ])));
    }

    /**
     * Links each of the three URLs to one content item in a section of its own. The second item is hidden.
     */
    private function linkUrlsToContent(): void
    {
        $connection = $this->getDatabaseConnection();
        foreach ([23 => 'first', 24 => 'second', 25 => 'third'] as $id => $section) {
            $connection->insert('ibexa_section', ['id' => $id, 'identifier' => $section]);
            $connection->insert('ibexa_content', ['id' => $id, 'section_id' => $id]);
            $connection->insert('ibexa_content_field', ['id' => $id, 'version' => 1, 'contentobject_id' => $id]);
            $connection->insert('ibexa_content_tree', [
                'node_id' => $id,
                'contentobject_id' => $id,
                'contentobject_version' => 1,
                'is_invisible' => $id === 24 ? 1 : 0,
            ]);
            $connection->insert('ibexa_url_content_link', [
                'url_id' => $id,
                'contentobject_attribute_id' => $id,
                'contentobject_attribute_version' => 1,
            ]);
        }
    }

    /**
     * @return int[]
     */
    private function findIds(Criterion $criterion): array
    {
        $gateway = new DoctrineDatabase($this->getDatabaseConnection(), new CriteriaConverter([
            new CriterionHandler\LogicalAnd(),
            new CriterionHandler\LogicalOr(),
            new CriterionHandler\Pattern($this->getDatabaseConnection()),
            new CriterionHandler\Validity(),
            new CriterionHandler\SectionId(),
            new CriterionHandler\SectionIdentifier(),
            new CriterionHandler\VisibleOnly(),
        ]));
        $ids = array_map('intval', array_column($gateway->find($criterion, 0, 10)['rows'], 'id'));
        sort($ids);

        return $ids;
    }

    /**
     * Return the DoctrineDatabase gateway to test.
     */
    protected function initGateway(): DoctrineDatabase
    {
        if (!isset($this->gateway)) {
            $criteriaConverter = new CriteriaConverter([new MatchAll()]);
            $this->gateway = new DoctrineDatabase($this->getDatabaseConnection(), $criteriaConverter);
        }

        return $this->gateway;
    }
}
