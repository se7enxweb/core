<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Ibexa\Bundle\RepositoryInstaller\Installer\CoreInstaller;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Tests\Integration\RepositoryInstaller\TestCase;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The media demo is installed again in a database that has the tables of Exponential Platform Layouts.
 */
final class RepeatedLayoutsSchemaImportTest extends TestCase
{
    /** The schema file of Exponential Platform Layouts for PostgreSQL has these kinds of statements. */
    private const string SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS "exprepeat_layout" (
          "id" integer NOT NULL,
          PRIMARY KEY ("id")
        );

        CREATE TABLE IF NOT EXISTS "exprepeat_zone" (
          "layout_id" integer NOT NULL,
          FOREIGN KEY ("layout_id") REFERENCES exprepeat_layout ("id")
        );

        INSERT INTO exprepeat_layout VALUES (1);
        SQL;

    private Connection $connection;

    private string $schemaFile;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getServiceByClassName(Connection::class);
        if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('The schema files for the other databases drop the tables themselves.');
        }

        $this->schemaFile = sys_get_temp_dir() . '/' . uniqid('repeated-layouts-schema-', true) . '.sql';
        (new Filesystem())->dumpFile($this->schemaFile, self::SCHEMA);
    }

    protected function tearDown(): void
    {
        if (isset($this->schemaFile)) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS exprepeat_layout, exprepeat_zone');
            (new Filesystem())->remove($this->schemaFile);
        }

        parent::tearDown();
    }

    public function testTheMediaDemoStartsWithNewTablesEvenIfTheProjectHidesThem(): void
    {
        $this->importLayoutsSchema();
        $this->connection->executeStatement('INSERT INTO exprepeat_layout VALUES (2)');
        $this->connection->executeStatement('INSERT INTO exprepeat_zone VALUES (2)');

        $configuration = $this->connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(
            static fn ($asset): bool => !str_contains(is_string($asset) ? $asset : $asset->getName(), 'exprepeat_')
        );
        try {
            $this->importLayoutsSchema();
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }

        self::assertSame(
            [1],
            array_map('intval', $this->connection->fetchFirstColumn('SELECT id FROM exprepeat_layout'))
        );
        self::assertSame(0, (int)$this->connection->fetchOne('SELECT COUNT(*) FROM exprepeat_zone'));
    }

    public function testTheLayoutsOfADatabaseExponentialUsesStay(): void
    {
        $this->importLayoutsSchema();
        $this->connection->executeStatement('INSERT INTO exprepeat_layout VALUES (2)');
        $this->connection->executeStatement('CREATE TABLE ezworkflow (id integer NOT NULL)');
        $installer = $this->getInstaller();
        $installer->setUsedByExponential(true);

        $reason = '';
        try {
            $installer->importSchema();
        } catch (RuntimeException $e) {
            $reason = $e->getMessage();
        } finally {
            $this->connection->executeStatement('DROP TABLE ezworkflow');
        }

        self::assertStringEndsWith('Nothing was changed.', $reason);
        self::assertSame(
            [1, 2],
            array_map('intval', $this->connection->fetchFirstColumn('SELECT id FROM exprepeat_layout ORDER BY id'))
        );
    }

    private function importLayoutsSchema(): void
    {
        (new ReflectionMethod(CoreInstaller::class, 'importNetgenLayoutsSchema'))->invoke($this->getInstaller());
    }

    private function getInstaller(): ExponentialMediaInstaller
    {
        $schemaBuilder = $this->createMock(SchemaBuilderInterface::class);
        $installer = new class($this->connection, $schemaBuilder, false) extends ExponentialMediaInstaller {
            public string $layoutsSchemaFile = '';

            protected function findLayoutsSchemaFile(): ?string
            {
                return $this->layoutsSchemaFile;
            }
        };
        $installer->layoutsSchemaFile = $this->schemaFile;
        $installer->setOutput(new BufferedOutput());

        return $installer;
    }
}
