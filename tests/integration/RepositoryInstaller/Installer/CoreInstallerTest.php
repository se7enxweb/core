<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Installer\RepositoryInstaller;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Ibexa\Bundle\RepositoryInstaller\Installer\CoreInstaller;
use Ibexa\Tests\Integration\RepositoryInstaller\TestCase;
use Symfony\Component\Console\Output\NullOutput;

final class CoreInstallerTest extends TestCase
{
    private CoreInstaller $installer;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->installer = self::getServiceByClassName(CoreInstaller::class);
    }

    public function testImportSchema(): void
    {
        $this->installer->setOutput(new NullOutput());
        $this->installer->importSchema();
    }

    /**
     * A "schema_filter" of the project hides the tables from Doctrine.
     */
    public function testTablesTheProjectHidesAreCreatedAgain(): void
    {
        $this->installer->setOutput(new NullOutput());
        $this->installer->importSchema();
        $connection = self::getServiceByClassName(Connection::class);
        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static function (): bool {
            return false;
        });

        try {
            $this->installer->importSchema();
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }

        self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM ezcontentobject'));
    }

    /**
     * Exponential up to 6.0.14 numbers a row after the insert.
     */
    public function testRowsCanBeNumberedAfterTheInsertOnSqlite(): void
    {
        $connection = self::getServiceByClassName(Connection::class);
        if (!$connection->getDatabasePlatform() instanceof SqlitePlatform) {
            self::markTestSkipped('Other databases number the rows themselves.');
        }
        $this->installer->setOutput(new NullOutput());

        $this->installer->importSchema();
        $this->assertIdIsOptionalPartOfTheKey($connection);

        // creates the tables again
        $this->installer->importData();
        $this->assertIdIsOptionalPartOfTheKey($connection);
    }

    private function assertIdIsOptionalPartOfTheKey(Connection $connection): void
    {
        foreach (['ezcontentclass', 'ezcontentclass_attribute', 'ezcontentobject_attribute'] as $table) {
            self::assertSame(
                ['id 0 1', 'version 1 2'],
                $connection->fetchFirstColumn(
                    "SELECT name || ' ' || \"notnull\" || ' ' || pk FROM pragma_table_info('$table') WHERE pk > 0 ORDER BY pk"
                ),
                $table
            );
        }
    }
}
