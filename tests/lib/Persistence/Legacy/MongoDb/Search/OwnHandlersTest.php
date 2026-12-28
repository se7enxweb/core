<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Context;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\MissingHandlerException;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseConverter;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler\CommonHandler;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SqlHandlers;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Target;
use Ibexa\Tests\Core\Persistence\Legacy\MongoDb\BaseGatewayComparisonTestCase;
use Ibexa\Tests\Core\Persistence\Legacy\MongoDb\Search\Fixtures\OwnMongoDbSortClauseHandler;
use Ibexa\Tests\Core\Persistence\Legacy\MongoDb\Search\Fixtures\OwnSortClause;
use Ibexa\Tests\Core\Persistence\Legacy\MongoDb\Search\Fixtures\OwnSqlSortClauseHandler;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Sites write their own criteria and sort clauses. Those for SQL must not be left out without a word.
 */
#[CoversClass(SqlHandlers::class)]
final class OwnHandlersTest extends BaseGatewayComparisonTestCase
{
    public function testWithoutAnyHandler(): void
    {
        $this->expectException(MissingHandlerException::class);
        $this->expectExceptionMessage(SortClauseHandler::class);
        $this->getOrder(new OwnSortClause(), []);
    }

    public function testCoreDoesNotAnswerInPlaceOfTheHandlerForSql(): void
    {
        $this->expectException(MissingHandlerException::class);
        $this->expectExceptionMessage(sprintf(
            '"%s" has no handler for MongoDB, the database of this site. "%s" works with SQL only.',
            OwnSortClause::class,
            OwnSqlSortClauseHandler::class
        ));
        $this->getOrder(new OwnSortClause(), [$this->createCoreHandler()]);
    }

    public function testSortClauseOfCore(): void
    {
        self::assertSame(['name' => 1], $this->getOrder(new SortClause\ContentName(), [$this->createCoreHandler()]));
    }

    public function testOwnHandlerForMongoDb(): void
    {
        self::assertSame(['modified' => -1], $this->getOrder(
            new OwnSortClause(Query::SORT_DESC),
            [$this->createCoreHandler(), new OwnMongoDbSortClauseHandler()]
        ));
    }

    /**
     * @param \Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler[] $handlers
     *
     * @return array<string, int>
     */
    private function getOrder(
        SortClause $sortClause,
        array $handlers
    ): array {
        $converter = new SortClauseConverter($handlers, new SqlHandlers([], [], [], [OwnSqlSortClauseHandler::class]));
        $columns = $converter
            ->getOrder([$sortClause], new Context($this->storage, Target::content(), []))
            ->getColumns() ?? [];
        // The key of the item makes the order definite
        unset($columns['id']);

        return $columns;
    }

    private function createCoreHandler(): CommonHandler
    {
        return new CommonHandler($this->createMock(PermissionResolver::class));
    }
}
