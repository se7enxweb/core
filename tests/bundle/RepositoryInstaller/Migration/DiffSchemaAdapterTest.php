<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Migration\DiffSchemaAdapter;
use Ibexa\DoctrineSchema\Database\DbPlatform\SqliteDbPlatform;
use Ibexa\DoctrineSchema\Importer\SchemaImporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * On SQLite, where a comparison with the schema as it is declared does the most harm. GeneratedMigrationTest covers the
 * other databases.
 */
#[CoversClass(DiffSchemaAdapter::class)]
final class DiffSchemaAdapterTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (self::getDeclaredSchema()->toSql(new SqliteDbPlatform()) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    public function testNothingIsChangedInACompleteDatabase(): void
    {
        self::assertSame([], $this->generateMigration(self::getDeclaredSchema()));
    }

    public function testATypeNotedInACommentIsNoDifference(): void
    {
        $this->connection->executeStatement('DROP TABLE ibexa_setting');
        $this->connection->executeStatement(
            <<<'SQL'
                CREATE TABLE ibexa_setting (
                    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                    "group" VARCHAR(128) NOT NULL,
                    identifier VARCHAR(128) NOT NULL,
                    value CLOB NOT NULL --(DC2Type:json)
                )
                SQL
        );
        $this->connection->executeStatement('CREATE INDEX ibexa_setting_id ON ibexa_setting (id)');
        $this->connection->executeStatement(
            'CREATE UNIQUE INDEX ibexa_setting_group_identifier ON ibexa_setting ("group", identifier)'
        );

        self::assertSame([], $this->generateMigration(self::getDeclaredSchema()));
    }

    /**
     * The table is rebuilt for the changed column, so its key is written again.
     */
    public function testAVersionOfARowCanStillBeAddedAfterAGeneratedMigration(): void
    {
        $this->insertContentType(1, 0);

        $schema = self::getDeclaredSchema();
        $schema->getTable('ibexa_content_type')->getColumn('identifier')->setLength(100);
        $schema->getTable('ibexa_content_type')->addIndex(['created'], 'extra_index');
        $statements = $this->generateMigration($schema);
        self::assertNotSame([], $statements);
        foreach ($statements as $sql) {
            $this->connection->executeStatement($sql);
        }

        $this->insertContentType(1, 1);

        self::assertSame(2, (int)$this->connection->fetchOne('SELECT COUNT(*) FROM ibexa_content_type WHERE id = 1'));
        self::assertSame([], $this->generateMigration($schema));
    }

    public function testTheDeclaredSchemaStaysAsItIs(): void
    {
        $schema = self::getDeclaredSchema();

        (new DiffSchemaAdapter($this->connection))->adapt($schema);

        $platform = new SQLitePlatform();
        self::assertSame(self::getDeclaredSchema()->toSql($platform), $schema->toSql($platform));
    }

    /**
     * @return list<string>
     */
    private function generateMigration(Schema $declaredSchema): array
    {
        $schemaManager = $this->connection->createSchemaManager();

        return array_values($this->connection->getDatabasePlatform()->getAlterSchemaSQL(
            $schemaManager->createComparator()->compareSchemas(
                $schemaManager->introspectSchema(),
                (new DiffSchemaAdapter($this->connection))->adapt($declaredSchema)
            )
        ));
    }

    private function insertContentType(
        int $id,
        int $status
    ): void {
        $this->connection->insert('ibexa_content_type', ['id' => $id, 'status' => $status, 'identifier' => 'folder']);
    }

    private static function getDeclaredSchema(): Schema
    {
        return (new SchemaImporter())->importFromFile(
            dirname(__DIR__, 4) . '/src/bundle/Core/Resources/config/storage/legacy/schema.yaml'
        );
    }
}
