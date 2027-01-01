<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialOssInstaller;
use Ibexa\Bundle\RepositoryInstaller\Migration\TaggedMigrationsRunner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A project with Exponential Layouts has its tables after the installation, and the pages that need them work.
 */
#[CoversClass(ExponentialOssInstaller::class)]
#[RequiresPhpExtension('pdo_sqlite')]
final class ExponentialOssInstallerLayoutsTest extends TestCase
{
    private const string LAYOUTS_SCHEMA = <<<'SQL'
        CREATE TABLE nglayouts_layout (id integer NOT NULL PRIMARY KEY);
        CREATE TABLE nglayouts_rule_group (id integer, status integer, uuid char(36), depth integer, path varchar(191),
            parent_id integer, name varchar(191), description text, PRIMARY KEY (id, status));
        CREATE TABLE nglayouts_rule_group_data (rule_group_id integer PRIMARY KEY, enabled boolean, priority integer);

        SQL;

    private Connection $db;

    private string $projectDir;

    private BufferedOutput $output;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->projectDir = sys_get_temp_dir() . '/' . uniqid('oss-layouts-', true);
        $this->output = new BufferedOutput();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testCreatesTheTablesOnce(): void
    {
        $filesystem = new Filesystem();
        $packageDir = $this->projectDir . '/vendor/se7enxweb/layouts-core';
        $filesystem->dumpFile($packageDir . '/tests/_fixtures/schema/schema.sqlite.sql', self::LAYOUTS_SCHEMA);
        $filesystem->dumpFile($packageDir . '/migrations/Doctrine/Version010300.php', "<?php\n");

        $this->importSchema();
        $this->db->insert('nglayouts_layout', ['id' => 7]);
        $this->importSchema();

        self::assertSame([7], $this->db->fetchFirstColumn('SELECT id FROM nglayouts_layout'));
        self::assertSame(
            [[1, 1, '/1/', 'Root', 1]],
            $this->db->fetchAllNumeric(
                'SELECT g.id, g.status, g.path, g.name, d.enabled FROM nglayouts_rule_group g '
                . 'INNER JOIN nglayouts_rule_group_data d ON d.rule_group_id = g.id'
            )
        );
        self::assertSame(
            ['Netgen\Layouts\Migrations\Doctrine\Version010300'],
            $this->db->fetchFirstColumn('SELECT version FROM nglayouts_migration_versions')
        );
    }

    public function testProjectWithoutLayouts(): void
    {
        $this->importSchema();

        self::assertSame([], preg_grep('/^nglayouts_/', $this->db->createSchemaManager()->listTableNames()));
    }

    public function testPackageWithoutSchemaDoesNotStopTheInstallation(): void
    {
        (new Filesystem())->mkdir($this->projectDir . '/vendor/netgen/layouts-core');

        $this->importSchema();

        self::assertStringContainsString('were not created', $this->output->fetch());
    }

    private function importSchema(): void
    {
        // No migration is registered: only what the installer adds to them is tested
        $installer = new ExponentialOssInstaller($this->db, new TaggedMigrationsRunner(
            DependencyFactory::fromConnection(new ConfigurationArray([]), new ExistingConnection($this->db))
        ));
        $installer->setOutput($this->output);
        $installer->setProjectDir($this->projectDir);

        $installer->importSchema();
    }
}
