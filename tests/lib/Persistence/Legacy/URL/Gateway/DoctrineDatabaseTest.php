<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\URL\Gateway;

use Ibexa\Contracts\Core\Repository\Values\URL\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\URL\Query\Criterion\MatchAll as MatchAllCriterion;
use Ibexa\Core\Persistence\Doctrine\JoinedTablesTracker;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\Section\Gateway as SectionGateway;
use Ibexa\Core\Persistence\Legacy\URL\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\URL\Query\CriteriaConverter;
use Ibexa\Core\Persistence\Legacy\URL\Query\CriterionHandler;
use Ibexa\Core\Persistence\Legacy\URL\Query\CriterionHandler\MatchAll;
use Ibexa\Tests\Core\Persistence\Legacy\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(DoctrineDatabase::class)]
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

    public function testFindWithSeveralConditionsOnTheContentOfAUrl(): void
    {
        $this->insertContentWithUrl(1, 23, 'standard', false);
        $this->insertContentWithUrl(2, 24, 'media', true);
        $standard = new Criterion\SectionIdentifier(['standard']);
        $media = new Criterion\SectionIdentifier(['media']);
        $visible = new Criterion\VisibleOnly();

        self::assertSame([23, 24], $this->findIds(new Criterion\LogicalOr([$standard, $media])));
        self::assertSame([], $this->findIds(new Criterion\LogicalAnd([$standard, $media])));
        self::assertSame([23], $this->findIds(new Criterion\LogicalAnd([$visible, $visible])));
        self::assertSame([], $this->findIds(new Criterion\LogicalAnd([$visible, $media])));
    }

    /**
     * Creates a section and a content item in it, whose only field refers to the URL.
     */
    private function insertContentWithUrl(
        int $id,
        int $urlId,
        string $section,
        bool $isInvisible
    ): void {
        $connection = $this->getDatabaseConnection();
        $connection->insert(SectionGateway::CONTENT_SECTION_TABLE, ['id' => $id, 'identifier' => $section]);
        $connection->insert(ContentGateway::CONTENT_ITEM_TABLE, ['id' => $id, 'section_id' => $id]);
        $connection->insert(
            ContentGateway::CONTENT_FIELD_TABLE,
            ['id' => $id, 'version' => 1, 'contentobject_id' => $id]
        );
        $connection->insert(
            LocationGateway::CONTENT_TREE_TABLE,
            [
                'node_id' => $id,
                'contentobject_id' => $id,
                'contentobject_version' => 1,
                'is_invisible' => (int)$isInvisible,
                'path_string' => '/' . $id . '/',
            ]
        );
        $connection->insert(
            DoctrineDatabase::URL_LINK_TABLE,
            ['contentobject_attribute_id' => $id, 'contentobject_attribute_version' => 1, 'url_id' => $urlId]
        );
    }

    /**
     * @return int[]
     */
    private function findIds(Criterion $criterion): array
    {
        $joinedTables = new JoinedTablesTracker();
        $gateway = new DoctrineDatabase($this->getDatabaseConnection(), new CriteriaConverter([
            new CriterionHandler\LogicalAnd(),
            new CriterionHandler\LogicalOr(),
            new CriterionHandler\Pattern($this->getDatabaseConnection()),
            new CriterionHandler\SectionIdentifier($joinedTables),
            new CriterionHandler\Validity(),
            new CriterionHandler\VisibleOnly($joinedTables),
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
