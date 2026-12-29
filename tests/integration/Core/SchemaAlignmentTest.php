<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core;

use Doctrine\DBAL\Schema\Schema;
use Ibexa\Contracts\Test\Core\Schema\AbstractSchemaAlignmentTestCase;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;

#[CoversNothing]
#[Group('sql')]
final class SchemaAlignmentTest extends AbstractSchemaAlignmentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The migrations leave the tables of Exponential as they are: with its indexes, and without identity columns
        if (
            $this->name() === 'testDatabaseMatchesTheSchemaBuilderEventSchema'
            && getenv('IBEXA_TEST_SCHEMA_BUILDER_EVENT_ENABLED') === '0'
            && NamesMiddleware::isUsedBy($this->getDatabaseConnection())
        ) {
            self::markTestSkipped('Exponential defines the indexes and the ids of its tables itself.');
        }
    }

    public function testDatabaseHasEveryTableAndColumn(): void
    {
        $database = self::getColumns($this->getDatabaseConnection()->createSchemaManager()->introspectSchema());

        $missing = [];
        foreach (self::getColumns($this->getSchemaBuilder()->buildSchema()) as $table => $columns) {
            foreach (array_diff($columns, $database[$table] ?? []) as $column) {
                $missing[] = $table . '.' . $column;
            }
        }

        self::assertSame([], $missing);
    }

    /**
     * @return array<string, list<string>> columns by table
     */
    private static function getColumns(Schema $schema): array
    {
        $columns = [];
        foreach ($schema->getTables() as $table) {
            $name = strtolower($table->getObjectName()->getUnqualifiedName()->getValue());
            foreach ($table->getColumns() as $column) {
                $columns[$name][] = strtolower($column->getObjectName()->getIdentifier()->getValue());
            }
        }

        return $columns;
    }
}
