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
use Ibexa\Tests\Bundle\RepositoryInstaller\Sqlite\TestDatabase;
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
     * The migrations create the tables from these files, with an optional id in the three tables that keep several versions
     * of a row. A generated migration leaves them alone, and if it rebuilds them for another change, the id stays optional.
     *
     * @dataProvider providePlatforms
     */
    public function testADatabaseInstalledByMigrationsKeepsItsOptionalIds(SqlitePlatform $platform): void
    {
        $this->connect($platform);
        foreach (['install-schema-sqlite.sql', 'add-extra-language-tables-sqlite.sql'] as $file) {
            $sql = file_get_contents(dirname(__DIR__, 4) . '/src/bundle/RepositoryInstaller/Migration/sql/' . $file);
            self::assertIsString($sql);
            $this->connection->executeStatement($sql);
        }
        $this->assertIdsAreOptional();

        self::assertSame([], $this->generateMigration(self::getDeclaredSchema()));

        $schema = self::getDeclaredSchema();
        $schema->getTable('ezcontentclass')->getColumn('identifier')->setLength(100);
        $schema->getTable('ezcontentclass_attribute')->getColumn('identifier')->setLength(100);
        $schema->getTable('ezcontentobject_attribute')->getColumn('data_type_string')->setLength(100);
        $statements = $this->generateMigration($schema);
        foreach (TestDatabase::TABLES as $table) {
            self::assertContains("DROP TABLE $table", $statements);
        }
        foreach ($statements as $statement) {
            $this->connection->executeStatement($statement);
        }

        $this->assertIdsAreOptional();
        self::assertSame([], $this->generateMigration($schema));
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
     * The bookmarks of installations up to 4.6.33 have their columns in another order.
     *
     * @dataProvider providePlatforms
     */
    public function testAnotherOrderOfColumnsIsNoDifference(SqlitePlatform $platform): void
    {
        $this->install($platform);
        $create = $this->connection->fetchOne("SELECT sql FROM sqlite_master WHERE name = 'ezcontentbrowsebookmark'");
        $indexes = $this->connection->fetchFirstColumn(
            "SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'ezcontentbrowsebookmark' AND sql IS NOT NULL"
        );
        $swapped = preg_replace('/(user_id [^,]+), (node_id [^,]+),/', '$2, $1,', $create, 1);
        self::assertNotSame($create, $swapped);

        $this->connection->executeStatement('DROP TABLE ezcontentbrowsebookmark');
        foreach ([$swapped, ...$indexes] as $sql) {
            $this->connection->executeStatement($sql);
        }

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

        $foreignKeys = $this->connection->fetchAllAssociative("PRAGMA foreign_key_list('ezcontentbrowsebookmark')");
        self::assertSame(
            [['ezuser', 'user_id', 'contentobject_id', 'CASCADE']],
            array_map(
                static fn (array $key): array => [$key['table'], $key['from'], $key['to'], $key['on_delete']],
                $foreignKeys
            )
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

    private function connect(SqlitePlatform $platform): void
    {
        $this->connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
            'platform' => $platform,
        ]);
    }

    private function install(SqlitePlatform $platform): void
    {
        $this->connect($platform);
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

    private function assertIdsAreOptional(): void
    {
        foreach (TestDatabase::TABLES as $table) {
            self::assertSame(
                ['id 0 1', 'version 1 2'],
                $this->connection->fetchFirstColumn(
                    "SELECT name || ' ' || \"notnull\" || ' ' || pk FROM pragma_table_info('$table') WHERE pk > 0 ORDER BY pk"
                ),
                $table
            );
        }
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
