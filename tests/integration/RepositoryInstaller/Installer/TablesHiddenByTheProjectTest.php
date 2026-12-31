<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\AbstractAsset;
use Ibexa\Bundle\RepositoryInstaller\Installer\CoreInstaller;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Tests\Integration\RepositoryInstaller\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A project may hide tables from Doctrine with doctrine.dbal.schema_filter. The installer adds the columns of
 * Exponential to them all the same.
 */
final class TablesHiddenByTheProjectTest extends TestCase
{
    private const string TABLE = 'exphidden_item';

    private const string SCHEMA = <<<'SQL'
        CREATE TABLE exphidden_item (
          id integer NOT NULL,
          folder_id integer DEFAULT 0 NOT NULL
        );

        CREATE INDEX exphidden_item_folder ON exphidden_item (folder_id);
        SQL;

    public function testAHiddenTableGetsTheColumnsOfExponential(): void
    {
        self::bootKernel();
        $connection = self::getServiceByClassName(Connection::class);
        $platform = $connection->getDatabasePlatform();
        if (!$platform instanceof AbstractMySQLPlatform && !$platform instanceof PostgreSQLPlatform && !$platform instanceof SqlitePlatform) {
            self::markTestSkipped('The legacy kernel has no schema for this database.');
        }
        $directory = match (true) {
            $platform instanceof AbstractMySQLPlatform => 'mysql/kernel_schema.sql',
            $platform instanceof PostgreSQLPlatform => 'postgresql/kernel_schema.sql',
            default => 'sqlite/schema.sql',
        };
        $projectDir = sys_get_temp_dir() . '/' . uniqid('hidden-tables-', true);
        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();

        try {
            (new Filesystem())->dumpFile($projectDir . '/ezpublish_legacy/kernel/sql/' . $directory, self::SCHEMA);

            $connection->executeStatement('DROP TABLE IF EXISTS exphidden_item');
            // As the platform makes it, without the column of Exponential
            $connection->executeStatement('CREATE TABLE exphidden_item (id integer NOT NULL)');
            $configuration->setSchemaAssetsFilter(
                static fn (string | AbstractAsset $asset): bool => ($asset instanceof AbstractAsset ? $asset->getName() : $asset) !== self::TABLE
            );

            $installer = new class($connection, $this->createMock(SchemaBuilderInterface::class), false) extends CoreInstaller {
                public string $projectDirectory = '';

                protected function getProjectDirectory(): string
                {
                    return $this->projectDirectory;
                }
            };
            $installer->projectDirectory = $projectDir;
            $installer->setOutput(new BufferedOutput());
            (new ReflectionMethod(CoreInstaller::class, 'importLegacySchema'))->invoke($installer);

            self::assertNotContains(
                self::TABLE,
                $connection->createSchemaManager()->listTableNames(),
                'The filter of the project is there again.'
            );
            self::assertSame(
                ['id', 'folder_id'],
                array_keys($connection->createSchemaManager()->listTableColumns(self::TABLE))
            );
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
            $connection->executeStatement('DROP TABLE IF EXISTS exphidden_item');
            (new Filesystem())->remove($projectDir);
        }
    }
}
