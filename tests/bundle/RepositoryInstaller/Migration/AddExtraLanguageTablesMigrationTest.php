<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddExtraLanguageTablesMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\MigrationRunContext;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\DoctrineSchema\Importer\SchemaImporter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @covers \Ibexa\Bundle\RepositoryInstaller\Migration\AddExtraLanguageTablesMigration
 */
final class AddExtraLanguageTablesMigrationTest extends TestCase
{
    private const string SCHEMA = __DIR__ . '/../../../../src/bundle/Core/Resources/config/storage/legacy/schema.yaml';

    public function testTablesAreThoseOfTheSchema(): void
    {
        $connection = $this->createConnection();
        $this->migrate($connection);

        $installed = $this->createConnection();
        $schema = (new SchemaImporter())->importFromFile(self::SCHEMA);
        foreach (Gateway::TABLES as $table) {
            $installed->createSchemaManager()->createTable($schema->getTable($table));
        }

        self::assertCount(5, $connection->createSchemaManager()->listTableNames());
        $difference = $connection->createSchemaManager()->createComparator()->compareSchemas(
            $installed->createSchemaManager()->introspectSchema(),
            $connection->createSchemaManager()->introspectSchema()
        );
        self::assertTrue($difference->isEmpty());
    }

    public function testAddsOnlyWhatIsMissing(): void
    {
        $connection = $this->createConnection();
        $this->migrate($connection);
        $connection->insert(Gateway::LANGUAGE_TABLE, ['id' => 1000000001, 'locale' => 'gsw-CH', 'name' => 'x']);
        $connection->executeStatement('DROP TABLE ' . Gateway::URL_ALIAS_TABLE);

        self::assertNotSame(0, $this->migrate($connection));
        self::assertTrue($connection->createSchemaManager()->tablesExist([Gateway::URL_ALIAS_TABLE]));
        self::assertSame('gsw-CH', $connection->fetchOne('SELECT locale FROM ' . Gateway::LANGUAGE_TABLE));
        self::assertSame(0, $this->migrate($connection));
    }

    /**
     * A new installation on these databases runs the migration after the schema made the tables.
     *
     * @dataProvider providePlatformsWithCurrentSchema
     */
    public function testInstallationWithTheCurrentSchemaGoesOn(AbstractPlatform $platform): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('getConfiguration')->willReturn(new Configuration());

        $migration = new AddExtraLanguageTablesMigration($connection, new NullLogger(), new MigrationRunContext());
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
    }

    /**
     * @return iterable<string, array{AbstractPlatform}>
     */
    public static function providePlatformsWithCurrentSchema(): iterable
    {
        yield 'Oracle' => [new OraclePlatform()];
        yield 'SQL Server' => [new SQLServerPlatform()];
    }

    private function createConnection(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    private function migrate(Connection $connection): int
    {
        $migration = new AddExtraLanguageTablesMigration($connection, new NullLogger(), new MigrationRunContext());
        $migration->up($connection->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }

        return count($migration->getSql());
    }
}
