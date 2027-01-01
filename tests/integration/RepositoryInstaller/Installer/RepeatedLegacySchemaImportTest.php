<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialOssInstaller;
use Ibexa\Tests\Integration\RepositoryInstaller\TestCase;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A project with an Exponential inside is installed again in the same database. The schema files have every kind of
 * statement the schema of Exponential has on that database.
 */
final class RepeatedLegacySchemaImportTest extends TestCase
{
    private const string MYSQL_SCHEMA = <<<'SQL'
        CREATE TABLE exprepeat_item (
          id int(11) NOT NULL auto_increment,
          name varchar(50) NOT NULL default '',
          search_text longtext,
          PRIMARY KEY (id),
          KEY exprepeat_item_name (name)
        ) ENGINE=InnoDB;

        -- The full text index has a statement of its own
        ALTER TABLE exprepeat_item ADD FULLTEXT INDEX exprepeat_item_fts (search_text);
        SQL;

    private const string POSTGRESQL_SCHEMA = <<<'SQL'
        CREATE SEQUENCE exprepeat_item_s
            START 1
            INCREMENT 1;

        CREATE TABLE exprepeat_item (
          id integer DEFAULT nextval('exprepeat_item_s'::text) NOT NULL,
          name character varying(50) DEFAULT ''::character varying NOT NULL,
          search_text text
        );

        CREATE INDEX exprepeat_item_name ON exprepeat_item USING btree (name);

        CREATE UNIQUE INDEX exprepeat_item_id ON exprepeat_item USING btree (id);

        ALTER TABLE ONLY exprepeat_item
            ADD CONSTRAINT exprepeat_item_pkey PRIMARY KEY (id);

        -- The full text column has a statement of its own
        ALTER TABLE exprepeat_item ADD COLUMN search_tsv tsvector GENERATED ALWAYS AS (to_tsvector('simple', coalesce(search_text, ''))) STORED;

        CREATE INDEX exprepeat_item_tsv ON exprepeat_item USING GIN (search_tsv);
        SQL;

    private const string SQLITE_SCHEMA = <<<'SQL'
        CREATE TABLE exprepeat_item (
          id integer PRIMARY KEY AUTOINCREMENT,
          name text NOT NULL DEFAULT '',
          search_text text
        );

        CREATE INDEX exprepeat_item_name ON exprepeat_item (name);

        CREATE UNIQUE INDEX exprepeat_item_id ON exprepeat_item (id);

        CREATE  INDEX exprepeat_item_text ON exprepeat_item  ( search_text );

        CREATE  UNIQUE INDEX exprepeat_item_id_name ON exprepeat_item  ( id, name );

        CREATE VIRTUAL TABLE exprepeat_item_fts USING fts4(search_text);
        SQL;

    private Connection $connection;

    private string $projectDir;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getServiceByClassName(Connection::class);
        $this->dropTestTables();

        $platform = $this->connection->getDatabasePlatform();
        [$file, $schema] = match (true) {
            $platform instanceof AbstractMySQLPlatform => ['mysql/kernel_schema.sql', self::MYSQL_SCHEMA],
            $platform instanceof PostgreSQLPlatform => ['postgresql/kernel_schema.sql', self::POSTGRESQL_SCHEMA],
            default => ['sqlite/schema.sql', self::SQLITE_SCHEMA],
        };
        $this->projectDir = sys_get_temp_dir() . '/' . uniqid('repeated-legacy-schema-', true);
        (new Filesystem())->dumpFile($this->projectDir . '/ezpublish_legacy/kernel/sql/' . $file, $schema);
    }

    protected function tearDown(): void
    {
        $this->dropTestTables();
        (new Filesystem())->remove($this->projectDir);

        parent::tearDown();
    }

    public function testADatabaseWithoutASchemaOfTheKernelIsRefusedBeforeAnyChange(): void
    {
        if ($this->hasSchemaOfTheKernel()) {
            self::markTestSkipped('The legacy kernel has a schema for this database.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('This installer has no schema of the legacy kernel for the database');
        // without the migrations, the next step would fail with another message
        $this->getInstaller()->importSchema();
    }

    public function testTheTablesOfExponentialAreKeptWithTheirRows(): void
    {
        $this->skipWithoutSchemaOfTheKernel();
        $this->importLegacySchema();
        $this->connection->insert('exprepeat_item', ['name' => 'Kept']);

        $this->importLegacySchema();
        $this->connection->insert('exprepeat_item', ['name' => 'Added later']);

        self::assertSame(
            [[1, 'Kept'], [2, 'Added later']],
            array_map(
                static fn (array $row): array => [(int)$row[0], $row[1]],
                $this->connection->fetchAllNumeric('SELECT id, name FROM exprepeat_item ORDER BY id')
            )
        );
        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->assertColumnWithAnotherDefinitionStopsTheImport();
        }
    }

    public function testATableRemovedInBetweenIsCreatedAgainWithItsIndexes(): void
    {
        $this->skipWithoutSchemaOfTheKernel();
        $this->importLegacySchema();
        $expected = $this->getIndexNames();
        self::assertContains('exprepeat_item_name', $expected);

        $this->connection->executeStatement('DROP TABLE exprepeat_item');
        $this->importLegacySchema();

        self::assertSame($expected, $this->getIndexNames());
    }

    /**
     * Only the schema for PostgreSQL adds a column with a statement of its own.
     */
    private function assertColumnWithAnotherDefinitionStopsTheImport(): void
    {
        $this->connection->executeStatement('ALTER TABLE exprepeat_item DROP COLUMN search_tsv');
        $this->connection->executeStatement(
            'ALTER TABLE exprepeat_item ADD COLUMN search_tsv tsvector '
            . "GENERATED ALWAYS AS (to_tsvector('simple', name)) STORED"
        );

        $reason = '';
        $this->connection->beginTransaction();
        try {
            $this->importLegacySchema();
        } catch (DriverException $e) {
            $reason = $e->getMessage();
        } finally {
            $this->connection->rollBack();
        }

        self::assertStringContainsString('column "search_tsv" of relation "exprepeat_item" already exists', $reason);
    }

    private function hasSchemaOfTheKernel(): bool
    {
        $platform = $this->connection->getDatabasePlatform();

        return $platform instanceof AbstractMySQLPlatform
            || $platform instanceof PostgreSQLPlatform
            || $platform instanceof SQLitePlatform;
    }

    private function skipWithoutSchemaOfTheKernel(): void
    {
        if (!$this->hasSchemaOfTheKernel()) {
            self::markTestSkipped('The legacy kernel has no schema for this database.');
        }
    }

    private function importLegacySchema(): void
    {
        $installer = $this->getInstaller();
        (new ReflectionMethod($installer, 'importLegacySchema'))->invoke($installer);
    }

    private function getInstaller(): ExponentialOssInstaller
    {
        $installer = new ExponentialOssInstaller($this->connection);
        $installer->setOutput(new BufferedOutput());
        $installer->setProjectDir($this->projectDir);

        return $installer;
    }

    /**
     * @return list<string>
     */
    private function getIndexNames(): array
    {
        $names = array_map(
            'strtolower',
            array_keys($this->connection->createSchemaManager()->listTableIndexes('exprepeat_item'))
        );
        sort($names);

        return $names;
    }

    private function dropTestTables(): void
    {
        if (!$this->hasSchemaOfTheKernel()) {
            return;
        }

        $this->connection->executeStatement('DROP TABLE IF EXISTS exprepeat_item');
        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement('DROP SEQUENCE IF EXISTS exprepeat_item_s');
        } elseif (!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS exprepeat_item_fts');
        }
    }
}
