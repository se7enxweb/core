<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Migration\DiffSchemaAdapter;
use Ibexa\DoctrineSchema\Database\DbPlatform\SqliteDbPlatform;
use Ibexa\DoctrineSchema\Importer\SchemaImporter;
use PHPUnit\Framework\TestCase;

/**
 * On SQLite, where a comparison with the schema as it is declared does the most harm. GeneratedMigrationTest covers the
 * other databases.
 *
 * @covers \Ibexa\Bundle\RepositoryInstaller\Migration\DiffSchemaAdapter
 */
final class DiffSchemaAdapterTest extends TestCase
{
    private Connection $connection;

    /**
     * A project can use the SQLite platform of Doctrine or the one of doctrine-schema, which also reads foreign keys.
     *
     * @return iterable<string, array{SqlitePlatform}>
     */
    public static function providePlatforms(): iterable
    {
        yield 'Doctrine' => [new SqlitePlatform()];
        yield 'doctrine-schema' => [new SqliteDbPlatform()];
    }

    /**
     * @dataProvider providePlatforms
     */
    public function testNothingIsChangedInACompleteDatabase(SqlitePlatform $platform): void
    {
        $this->install($platform);

        self::assertSame([], $this->generateMigration(self::getDeclaredSchema()));
    }

    /**
     * The table is rebuilt for the changed column, so its key is written again.
     *
     * @dataProvider providePlatforms
     */
    public function testAVersionOfARowCanStillBeAddedAfterAGeneratedMigration(SqlitePlatform $platform): void
    {
        $this->install($platform);

        $this->insertContentType(1, 0);

        $schema = self::getDeclaredSchema();
        $schema->getTable('ezcontentclass')->getColumn('identifier')->setLength(100);
        $schema->getTable('ezcontentclass')->addIndex(['created'], 'extra_index');
        $statements = $this->generateMigration($schema);
        self::assertNotSame([], $statements);
        foreach ($statements as $sql) {
            $this->connection->executeStatement($sql);
        }

        $this->insertContentType(1, 1);

        self::assertSame(2, (int)$this->connection->fetchOne('SELECT COUNT(*) FROM ezcontentclass WHERE id = 1'));
        self::assertSame([], $this->generateMigration($schema));
    }

    /**
     * As the installer creates it for Exponential up to 6.0.14, which numbers a row after it has inserted it.
     *
     * @dataProvider providePlatforms
     */
    public function testAnIdThatIsNotMandatoryStaysSo(SqlitePlatform $platform): void
    {
        $this->install($platform);

        $schema = self::getDeclaredSchema();
        $schema->getTable('ezcontentclass')->getColumn('id')->setNotnull(false);
        $this->connection->executeStatement('DROP TABLE ezcontentclass');
        foreach ((new SqliteDbPlatform())->getCreateTableSQL($schema->getTable('ezcontentclass')) as $sql) {
            $this->connection->executeStatement($sql);
        }

        self::assertSame([], $this->generateMigration(self::getDeclaredSchema()));

        // the table is rebuilt for another change
        $schema = self::getDeclaredSchema();
        $schema->getTable('ezcontentclass')->getColumn('identifier')->setLength(100);
        $statements = $this->generateMigration($schema);
        self::assertNotSame([], $statements);
        foreach ($statements as $sql) {
            $this->connection->executeStatement($sql);
        }

        $this->assertARowCanBeNumberedAfterTheInsert();
    }

    /**
     * @dataProvider providePlatforms
     */
    public function testATableThatIsAddedAcceptsRowsWithoutId(SqlitePlatform $platform): void
    {
        $this->install($platform);
        $this->connection->executeStatement('DROP TABLE ezcontentclass');

        foreach ($this->generateMigration(self::getDeclaredSchema()) as $sql) {
            $this->connection->executeStatement($sql);
        }

        $this->assertARowCanBeNumberedAfterTheInsert();
        self::assertSame([], $this->generateMigration(self::getDeclaredSchema()));
    }

    /**
     * Doctrine rebuilds the table, and does not know the foreign keys the database has.
     *
     * @dataProvider providePlatforms
     */
    public function testAChangedTableKeepsItsForeignKeys(SqlitePlatform $platform): void
    {
        $this->install($platform);

        $schema = self::getDeclaredSchema();
        $schema->getTable('ezcontentbrowsebookmark')->getColumn('name')->setLength(100);
        foreach ($this->generateMigration($schema) as $sql) {
            $this->connection->executeStatement($sql);
        }

        self::assertCount(
            2,
            $this->connection->fetchAllAssociative("PRAGMA foreign_key_list('ezcontentbrowsebookmark')")
        );
        self::assertSame([], $this->generateMigration($schema));
    }

    /**
     * @dataProvider providePlatforms
     */
    public function testTheDeclaredSchemaStaysAsItIs(SqlitePlatform $platform): void
    {
        $this->install($platform);

        $schema = self::getDeclaredSchema();

        (new DiffSchemaAdapter($this->connection))->adapt($schema);

        $sqlite = new SqlitePlatform();
        self::assertSame(self::getDeclaredSchema()->toSql($sqlite), $schema->toSql($sqlite));
    }

    private function install(SqlitePlatform $platform): void
    {
        $this->connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
            'platform' => $platform,
        ]);
        foreach (self::getDeclaredSchema()->toSql(new SqliteDbPlatform()) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    /**
     * @return list<string>
     */
    private function generateMigration(Schema $declaredSchema): array
    {
        $schemaDiff = (new Comparator())->compare(
            $this->connection->getSchemaManager()->createSchema(),
            (new DiffSchemaAdapter($this->connection))->adapt($declaredSchema)
        );

        return array_values($schemaDiff->toSql($this->connection->getDatabasePlatform()));
    }

    private function insertContentType(
        int $id,
        int $version
    ): void {
        $this->connection->insert('ezcontentclass', ['id' => $id, 'version' => $version, 'identifier' => 'folder']);
    }

    private function assertARowCanBeNumberedAfterTheInsert(): void
    {
        $this->connection->insert('ezcontentclass', ['version' => 0, 'identifier' => 'folder']);
        $this->connection->executeStatement('UPDATE ezcontentclass SET id = 1 WHERE id IS NULL');

        self::assertSame(1, (int)$this->connection->fetchOne('SELECT id FROM ezcontentclass'));
    }

    private static function getDeclaredSchema(): Schema
    {
        return (new SchemaImporter())->importFromFile(
            dirname(__DIR__, 4) . '/src/bundle/Core/Resources/config/storage/legacy/schema.yaml'
        );
    }
}
