<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Databases;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\DoctrineDatabase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A value that several processes write without waiting for each other.
 */
final class ReplaceSiteDataTest extends TestCase
{
    private const string NAME = 'exp-platform-changes';

    #[DataProvider('provideEnginesAndTables')]
    public function testWritesOneRow(
        string $engine,
        string $table
    ): void {
        $connection = $this->createSiteData($engine, $table)->connect();
        $siteData = new DoctrineDatabase($connection);
        foreach (['first', 'second'] as $value) {
            $siteData->replaceValue(self::NAME, $value);
            self::assertSame([['other', 'kept'], [self::NAME, $value]], $this->getRows($connection, $table));
        }
        $connection->close();
    }

    /**
     * Both find no row, and the other one is the first to insert it. On PostgreSQL an error ends an open transaction; here
     * is none, and the connection can be used afterwards.
     */
    #[DataProvider('provideEnginesAndTables')]
    public function testTheFirstValueOfTwoProcesses(
        string $engine,
        string $table
    ): void {
        $database = $this->createSiteData($engine, $table);
        $other = $database->connect();
        $plain = $database->connect();
        $connection = new RacingConnection($plain->getParams(), $plain->getDriver(), $plain->getConfiguration());
        $connection->beforeInsert = static function () use ($other, $table): void {
            $other->insert($table, ['name' => self::NAME, 'value' => 'of the other']);
        };

        (new DoctrineDatabase($connection))->replaceValue(self::NAME, 'of this one');

        self::assertNull($connection->beforeInsert);
        self::assertFalse($connection->isTransactionActive());
        self::assertSame([['other', 'kept'], [self::NAME, 'of this one']], $this->getRows($connection, $table));
        foreach ([$connection, $plain, $other] as $open) {
            $open->close();
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideEnginesAndTables(): iterable
    {
        foreach (TestDatabase::getTestedEngines() as $engine) {
            yield "$engine, of Exponential" => [$engine, 'ezsite_data'];
            yield "$engine, of the platform" => [$engine, 'ibexa_site_data'];
        }
    }

    private function createSiteData(
        string $engine,
        string $name
    ): TestDatabase {
        $database = $this->createDatabase($engine, 'sitedata');
        $connection = $database->connect();
        $table = new Table($name);
        $table->addColumn('name', Types::STRING, ['length' => 60]);
        $table->addColumn('value', Types::TEXT);
        $table->setPrimaryKey(['name']);
        $connection->createSchemaManager()->createTable($table);
        $connection->insert($name, ['name' => 'other', 'value' => 'kept']);
        $connection->close();

        return $database;
    }

    /**
     * @return list<array{string, string}>
     */
    private function getRows(
        Connection $connection,
        string $table
    ): array {
        $rows = [];
        foreach ($connection->fetchAllNumeric("SELECT name, value FROM $table") as [$name, $value]) {
            $rows[] = [(string)$name, is_resource($value) ? (string)stream_get_contents($value) : (string)$value];
        }
        usort($rows, static fn (array $a, array $b): int => ($a[0] === self::NAME) <=> ($b[0] === self::NAME));

        return $rows;
    }
}
