<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\RepositoryInstaller\Sqlite\OptionalIds;
use Ibexa\DoctrineSchema\Database\DbPlatform\SqliteDbPlatform;
use Ibexa\DoctrineSchema\Importer\SchemaImporter;
use PHPUnit\Framework\TestCase;

/**
 * A new SQLite database gets its tables from the installer or from the SQL files, with the same columns.
 *
 * The id of three tables differs from schema.yaml on purpose. Exponential up to 6.0.14 can share the database; it inserts
 * a row without its id and numbers it right after that. It could not store content or classes if the id was mandatory.
 *
 * @covers \Ibexa\Bundle\RepositoryInstaller\Sqlite\OptionalIds
 */
final class InstallSchemaSqliteTest extends TestCase
{
    private const SOURCE_DIR = __DIR__ . '/../../../../src/bundle';

    /**
     * @dataProvider provideTablesWithAnOptionalId
     */
    public function testARowCanBeNumberedAfterTheInsert(string $table): void
    {
        $connection = $this->createDatabaseFromFile();

        self::assertSame(
            ['id 0 1', 'version 1 2'],
            $connection->fetchFirstColumn(
                "SELECT name || ' ' || \"notnull\" || ' ' || pk FROM pragma_table_info('$table') WHERE pk > 0 ORDER BY pk"
            )
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTablesWithAnOptionalId(): iterable
    {
        yield 'content types' => ['ezcontentclass'];
        yield 'field definitions' => ['ezcontentclass_attribute'];
        yield 'fields' => ['ezcontentobject_attribute'];
    }

    public function testTheFileCreatesTheSameColumnsAsTheInstaller(): void
    {
        self::assertSame(
            self::getColumns($this->createDatabaseAsTheInstaller()),
            self::getColumns($this->createDatabaseFromFile())
        );
    }

    private function createDatabaseAsTheInstaller(): Connection
    {
        $schema = (new SchemaImporter())->importFromFile(
            self::SOURCE_DIR . '/Core/Resources/config/storage/legacy/schema.yaml'
        );
        foreach ($schema->getTables() as $table) {
            OptionalIds::allowRowsWithoutId($table);
        }

        return $this->createDatabase($schema->toSql(new SqliteDbPlatform()));
    }

    private function createDatabaseFromFile(): Connection
    {
        $statements = [];
        foreach (['install-schema-sqlite.sql', 'add-extra-language-tables-sqlite.sql'] as $file) {
            $sql = file_get_contents(self::SOURCE_DIR . '/RepositoryInstaller/Migration/sql/' . $file);
            self::assertIsString($sql);
            $statements[] = $sql;
        }

        return $this->createDatabase($statements);
    }

    /**
     * @param string[] $statements
     */
    private function createDatabase(array $statements): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ($statements as $sql) {
            $connection->executeStatement($sql);
        }

        return $connection;
    }

    /**
     * @return array<array<int, array<string, mixed>>> the columns of every table, by its name
     */
    private static function getColumns(Connection $connection): array
    {
        $columns = [];
        $tables = $connection->fetchFirstColumn(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        );
        foreach ($tables as $table) {
            $columns[$table] = $connection->fetchAllAssociative("SELECT * FROM pragma_table_info('$table') ORDER BY name");
        }

        return $columns;
    }
}
