<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\AbstractAsset;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The installer has to see the tables a project hides from Doctrine with a schema assets filter.
 *
 * The Exponential Platform Nexus project sets doctrine.dbal.schema_filter to ~^(?!nglayouts_)~.
 * With that filter the schema manager lists no nglayouts_* table, so the media installer used to
 * skip them when it emptied the tables of the demo data. The layouts-core MySQL and PostgreSQL
 * schema files insert the root rule group, and the demo data inserted it a second time:
 * "Duplicate entry '1-1' for key 'PRIMARY'" on MySQL/MariaDB, "duplicate key value violates
 * unique constraint nglayouts_rule_group_pkey" on PostgreSQL. This test reproduces that flow on
 * SQLite: the root rule group is in the table (as the layouts-core schema leaves it), the Nexus
 * filter is set, the installer empties the tables and the demo data rows go in once.
 */
#[CoversClass(ExponentialMediaInstaller::class)]
#[RequiresPhpExtension('pdo_sqlite')]
final class ExponentialMediaInstallerSchemaFilterTest extends TestCase
{
    private const string NEXUS_SCHEMA_FILTER = '~^(?!nglayouts_)~';

    private Connection $db;

    private ExponentialMediaInstaller $installer;

    protected function setUp(): void
    {
        $configuration = new Configuration();
        $configuration->setSchemaAssetsFilter(
            static fn (string | AbstractAsset $asset): bool => preg_match(
                self::NEXUS_SCHEMA_FILTER,
                $asset instanceof AbstractAsset ? $asset->getName() : $asset
            ) === 1
        );

        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);

        // The two tables and the rows as the layouts-core MySQL and PostgreSQL schema files leave them.
        $this->db->executeStatement(
            'CREATE TABLE nglayouts_rule_group (id integer NOT NULL, status integer NOT NULL, uuid text NOT NULL, '
            . 'depth integer NOT NULL, path text NOT NULL, parent_id integer, name text NOT NULL, '
            . 'description text NOT NULL, PRIMARY KEY (id, status))'
        );
        $this->db->executeStatement(
            'CREATE TABLE nglayouts_rule_group_data (rule_group_id integer NOT NULL, enabled integer NOT NULL, '
            . 'priority integer NOT NULL, PRIMARY KEY (rule_group_id))'
        );
        $this->db->executeStatement(
            "INSERT INTO nglayouts_rule_group VALUES (1, 1, '00000000-0000-0000-0000-000000000000', 0, '/1/', NULL, 'Root', '')"
        );
        $this->db->executeStatement('INSERT INTO nglayouts_rule_group_data VALUES (1, 1, 0)');
        $this->db->executeStatement('CREATE TABLE eztags (id integer NOT NULL PRIMARY KEY)');

        $this->installer = new ExponentialMediaInstaller($this->db);
        $this->installer->setOutput(new BufferedOutput());
    }

    public function testTheFilterHidesTheLayoutsTablesFromTheSchemaManager(): void
    {
        $tables = $this->db->createSchemaManager()->listTableNames();

        self::assertSame(['eztags'], $tables, 'the Nexus schema filter no longer hides nglayouts_*');
    }

    public function testTablesHiddenByTheSchemaFilterAreSeen(): void
    {
        self::assertTrue($this->callInstaller('tableExists', 'nglayouts_rule_group'));
        self::assertTrue($this->callInstaller('tableExists', 'NGLAYOUTS_RULE_GROUP_DATA'));
        self::assertTrue($this->callInstaller('tableExists', 'eztags'));
        self::assertFalse($this->callInstaller('tableExists', 'nglayouts_layout'));

        self::assertSame(
            ['eztags', 'nglayouts_rule_group', 'nglayouts_rule_group_data'],
            $this->sorted($this->callInstaller('listAllTableNames'))
        );
    }

    public function testTheSchemaFilterIsRestored(): void
    {
        $this->callInstaller('listAllTableNames');

        self::assertSame(['eztags'], $this->db->createSchemaManager()->listTableNames());
    }

    public function testTheRootRuleGroupOfTheDemoDataGoesInOnceOverTheLayoutsSchemaRows(): void
    {
        $dataFile = dirname(__DIR__, 4) . '/data/sqlite/media_data.sql';
        $rootRows = array_values(array_filter(
            file($dataFile, FILE_IGNORE_NEW_LINES) ?: [],
            static fn (string $line): bool => preg_match('/^INSERT INTO "nglayouts_rule_group(_data)?" /', $line) === 1
        ));
        self::assertCount(2, $rootRows, 'the demo data has no root rule group rows');

        $this->callInstaller('emptyTables', ['nglayouts_rule_group', 'nglayouts_rule_group_data', 'nglayouts_missing']);

        foreach ($rootRows as $row) {
            $this->db->executeStatement(rtrim($row, ';'));
        }

        self::assertSame(
            [['id' => 1, 'status' => 1, 'uuid' => '00000000-0000-0000-0000-000000000000']],
            $this->db->fetchAllAssociative('SELECT id, status, uuid FROM nglayouts_rule_group')
        );
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM nglayouts_rule_group_data'));
    }

    private function callInstaller(
        string $method,
        mixed ...$arguments
    ): mixed {
        return (new ReflectionMethod($this->installer, $method))->invoke($this->installer, ...$arguments);
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function sorted(array $names): array
    {
        sort($names);

        return $names;
    }
}
