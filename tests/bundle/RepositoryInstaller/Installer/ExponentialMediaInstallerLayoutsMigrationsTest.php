<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\Metadata\ExecutedMigration;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorage;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration;
use Doctrine\Migrations\Version\AlphabeticalComparator;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The migrations of Exponential Layouts are not reported as open after a fresh installation.
 */
#[CoversClass(ExponentialMediaInstaller::class)]
#[RequiresPhpExtension('pdo_sqlite')]
final class ExponentialMediaInstallerLayoutsMigrationsTest extends TestCase
{
    private const string TABLE = 'nglayouts_migration_versions';

    private const string LAYOUTS_SCHEMA = 'CREATE TABLE nglayouts_layout (id integer NOT NULL PRIMARY KEY);' . "\n";

    private Connection $db;

    private string $projectDir;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->projectDir = sys_get_temp_dir() . '/' . uniqid('layouts-migrations-', true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testMigrationsAreRecordedAsExecuted(): void
    {
        $this->createLayoutsPackage(self::LAYOUTS_SCHEMA, ['Version000700', 'Version010300']);
        $this->importLayoutsSchema();

        $configuration = new TableMetadataStorageConfiguration();
        $configuration->setTableName(self::TABLE);
        $storage = new TableMetadataStorage($this->db, new AlphabeticalComparator(), $configuration);

        // Fails if Doctrine expects another structure of the table
        $executed = $storage->getExecutedMigrations()->getItems();

        self::assertSame(
            [
                'Netgen\Layouts\Migrations\Doctrine\Version000700',
                'Netgen\Layouts\Migrations\Doctrine\Version010300',
            ],
            array_map(static fn (ExecutedMigration $migration): string => (string) $migration->getVersion(), $executed)
        );
        self::assertNotNull($executed[0]->getExecutedAt());
    }

    public function testRecordsOfTheSchemaFileAreKept(): void
    {
        $this->createLayoutsPackage(
            self::LAYOUTS_SCHEMA
            . 'CREATE TABLE ' . self::TABLE . " (version varchar(191) NOT NULL PRIMARY KEY);\n"
            . 'INSERT INTO ' . self::TABLE . " VALUES ('from the schema file');\n",
            ['Version000700']
        );
        $this->importLayoutsSchema();

        self::assertSame(['from the schema file'], $this->db->fetchFirstColumn('SELECT version FROM ' . self::TABLE));
    }

    public function testPackageWithoutMigrations(): void
    {
        $this->createLayoutsPackage(self::LAYOUTS_SCHEMA, []);
        $this->importLayoutsSchema();

        self::assertSame(['nglayouts_layout'], $this->db->createSchemaManager()->listTableNames());
    }

    /**
     * @param list<string> $migrations
     */
    private function createLayoutsPackage(
        string $schema,
        array $migrations
    ): void {
        $packageDir = $this->projectDir . '/vendor/se7enxweb/layouts-core';
        $filesystem = new Filesystem();
        $filesystem->dumpFile($packageDir . '/tests/_fixtures/schema/schema.sqlite.sql', $schema);
        foreach ($migrations as $migration) {
            $filesystem->dumpFile($packageDir . '/migrations/Doctrine/' . $migration . '.php', "<?php\n");
        }
    }

    private function importLayoutsSchema(): void
    {
        $installer = new ExponentialMediaInstaller($this->db);
        $installer->setOutput(new BufferedOutput());
        $installer->setProjectDir($this->projectDir);

        (new ReflectionMethod($installer, 'importLayoutsSchema'))->invoke($installer);
    }
}
