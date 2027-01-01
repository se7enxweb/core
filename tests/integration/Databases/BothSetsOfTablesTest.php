<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Databases;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Table;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\DoctrineSchema\Database\DbPlatform\SqliteDbPlatform;
use Ibexa\Tests\Integration\SharedDatabase\ExponentialDatabase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The platform is set to use the tables of Exponential, and the database also has tables with the platform's own names.
 */
final class BothSetsOfTablesTest extends TestCase
{
    /** A table Exponential does not have, with the name the platform gives it there */
    private const string MISSING_TABLE = 'ezcontentclass_attribute_ml';

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($_ENV[TestKernel::NAMES]);
    }

    #[DataProvider('provideEngines')]
    public function testAdoptedDatabase(string $engine): void
    {
        if (TestDatabase::get($engine, 'both')->isOracle()) {
            // Exponential has no SQL files for it that the tests could use
            $this->expectNotToPerformAssertions();

            return;
        }
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory === '') {
            self::markTestSkipped('EXPONENTIAL_DIR is the path of a checkout of Exponential.');
        }

        $database = $this->createDatabase($engine, 'both');
        $connection = $database->connect();
        putenv('EXPECTED_DATABASE=' . str_replace('-', ' ', $engine));
        $exponential = new ExponentialDatabase($connection, $directory);
        $exponential->create();
        $_ENV[TestKernel::NAMES] = '1';
        $this->useDatabase($database->url);
        $this->createTablesOfThePlatform($connection, $database->isSqlite());
        $connection->insert('ibexa_section', ['identifier' => 'kept', 'name' => 'Kept']);
        $rows = $exponential->countRows();
        self::assertArrayNotHasKey(self::MISSING_TABLE, $rows);

        $tester = $this->executeCommand('exponential:database:adopt', ['--dump-sql' => true]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString(self::MISSING_TABLE, $tester->getDisplay());
        self::assertSame($rows, $exponential->countRows());

        $this->useDatabase($database->url);
        $tester = $this->executeCommand('exponential:database:check', ['--format' => 'json']);
        self::assertStringNotContainsString('There is no table with name', $tester->getDisplay());

        $options = ['--apply' => true, '--backup-exists' => true];
        $this->useDatabase($database->url);
        $tester = $this->executeCommand('exponential:database:adopt', $options);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $rowsAfter = $exponential->countRows();
        self::assertSame(0, $rowsAfter[self::MISSING_TABLE] ?? null);
        // The note for Exponential that the platform can save in more than 62 languages
        ++$rows['ezsite_data'];
        self::assertSame($rows, array_intersect_key($rowsAfter, $rows));

        $this->useDatabase($database->url);
        $tester = $this->executeCommand('exponential:database:adopt', $options);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Nothing to do', $tester->getDisplay());
        $connection->close();
    }

    private function createTablesOfThePlatform(
        Connection $connection,
        bool $isSqlite
    ): void {
        $schemaBuilder = self::getContainer()->get(SchemaBuilderInterface::class);
        self::assertInstanceOf(SchemaBuilderInterface::class, $schemaBuilder);
        $existingTables = [];
        foreach ($connection->createSchemaManager()->introspectTableNames() as $name) {
            $existingTables[] = $name->getUnqualifiedName()->getValue();
        }
        $tables = [];
        foreach ($schemaBuilder->buildSchema()->getTables() as $table) {
            // Exponential and the platform have a few names in common
            if (!in_array($table->getObjectName()->getUnqualifiedName()->getValue(), $existingTables, true)) {
                $tables[] = $this->withoutCommonIndexes($table);
            }
        }
        $platform = $isSqlite ? new SqliteDbPlatform() : $connection->getDatabasePlatform();
        foreach ($platform->getCreateTablesSQL($tables) as $statement) {
            $connection->executeStatement($statement);
        }
    }

    /**
     * Some indexes have the same name in both. PostgreSQL and SQLite allow it once in a database.
     */
    private function withoutCommonIndexes(Table $table): Table
    {
        return $table->edit()->setIndexes(...array_values(array_filter(
            $table->getIndexes(),
            static fn (Index $index): bool => str_starts_with(
                $index->getObjectName()->getIdentifier()->getValue(),
                'ibexa_'
            )
        )))->create();
    }
}
