<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Databases without SQL files of their own get the demo from data/portable. It has to be the same demo.
 */
#[CoversClass(ExponentialMediaInstaller::class)]
#[RequiresPhpExtension('pdo_sqlite')]
final class ExponentialMediaPortableDataTest extends TestCase
{
    private const string DATA_DIR = __DIR__ . '/../../../../data';

    public function testThePortableFileHasTheRowsOfTheSqlFile(): void
    {
        $tables = [];
        $fromSqlFile = $this->createConnection();
        foreach (file(self::DATA_DIR . '/sqlite/media_data.sql', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^INSERT INTO "(\w+)" \(([^()]*)\)/', $line, $matches) !== 1) {
                continue;
            }
            if (!isset($tables[$matches[1]])) {
                // columns without a type keep the values as they are
                $tables[$matches[1]] = sprintf('CREATE TABLE "%s" (%s)', $matches[1], $matches[2]);
                $fromSqlFile->executeStatement($tables[$matches[1]]);
            }
            $fromSqlFile->executeStatement(rtrim($line, ';'));
        }
        self::assertNotEmpty($tables);

        $fromPortableFile = $this->createConnection();
        foreach ($tables as $statement) {
            $fromPortableFile->executeStatement($statement);
        }
        $installer = $this->createInstaller($fromPortableFile);
        $this->call($installer, 'importPortableData');

        self::assertSame(array_keys($tables), $this->call($installer, 'getTablesOfPortableData'));
        foreach (array_keys($tables) as $table) {
            $query = sprintf('SELECT * FROM "%s" ORDER BY rowid', $table);
            self::assertSame($fromSqlFile->fetchAllNumeric($query), $fromPortableFile->fetchAllNumeric($query), $table);
        }
    }

    public function testThePortableSchemaHasTheTablesAndColumnsOfTheSqlFile(): void
    {
        $fromSqlFile = $this->createConnection();
        foreach (explode(';', (string) file_get_contents(self::DATA_DIR . '/sqlite/media_schema.sql')) as $statement) {
            if (trim($statement) !== '') {
                $fromSqlFile->executeStatement($statement);
            }
        }

        $fromPortableFile = $this->createConnection();
        $schema = $this->getPortableSchema($fromPortableFile);
        foreach ($schema->toSql($fromPortableFile->getDatabasePlatform()) as $statement) {
            $fromPortableFile->executeStatement($statement);
        }

        self::assertSame($this->getColumns($fromSqlFile), $this->getColumns($fromPortableFile));
    }

    /**
     * @return iterable<string, array{AbstractPlatform}>
     */
    public static function provideDatabasesWithoutSqlFile(): iterable
    {
        yield 'oracle' => [new OraclePlatform()];
        yield 'sqlserver' => [new SQLServerPlatform()];
    }

    #[DataProvider('provideDatabasesWithoutSqlFile')]
    public function testEveryTableOfThePortableSchemaIsCreated(AbstractPlatform $platform): void
    {
        $schema = $this->getPortableSchema($this->createConnection());
        $created = preg_grep('/^CREATE TABLE /', $schema->toSql($platform));

        self::assertIsArray($created);
        self::assertCount(8, $created);
    }

    /**
     * @return array<string, list<string>> names of the columns per table
     */
    private function getColumns(Connection $connection): array
    {
        $columns = [];
        foreach ($connection->fetchAllAssociative(
            "SELECT m.name AS table_name, c.name AS column_name FROM sqlite_master m, pragma_table_info(m.name) c
              WHERE m.type = 'table' AND m.name NOT LIKE 'sqlite_%' ORDER BY m.name, c.name"
        ) as $row) {
            $columns[(string) $row['table_name']][] = (string) $row['column_name'];
        }

        return $columns;
    }

    private function getPortableSchema(Connection $connection): Schema
    {
        $schema = $this->call($this->createInstaller($connection), 'getPortableSchema');
        self::assertInstanceOf(Schema::class, $schema);

        return $schema;
    }

    private function createConnection(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    private function createInstaller(Connection $connection): ExponentialMediaInstaller
    {
        $installer = new ExponentialMediaInstaller($connection);
        $installer->setOutput(new BufferedOutput());

        return $installer;
    }

    private function call(
        ExponentialMediaInstaller $installer,
        string $method
    ): mixed {
        return (new ReflectionMethod($installer, $method))->invoke($installer);
    }
}
