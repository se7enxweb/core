<?php

/**
 * @copyright Copyright (C) Exponential Platform Contributors. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * @covers \Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller
 */
final class ExponentialMediaInstallerTest extends TestCase
{
    public function testWithoutLayoutsTheInstallStopsBeforeTheDatabaseChanges(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE novaseo_meta (objectattribute_id INTEGER)');
        $connection->executeStatement('INSERT INTO novaseo_meta VALUES (7)');

        $schemaBuilder = $this->createMock(SchemaBuilderInterface::class);
        $schemaBuilder->expects(self::never())->method('buildSchema');

        $installer = new ExponentialMediaInstaller($connection, $schemaBuilder, false);
        $installer->setOutput(new BufferedOutput());

        try {
            $installer->importSchema();
            self::fail('The install went on without the Layouts tables.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('bin/add-netgen-layouts', $e->getMessage());
        }

        self::assertSame('7', (string)$connection->fetchOne('SELECT objectattribute_id FROM novaseo_meta'));
    }

    public function testAnotherInstallationKeepsWhatVisitorsSentInForms(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $installer = new ExponentialMediaInstaller($connection, self::createStub(SchemaBuilderInterface::class), false);
        $installer->setOutput(new BufferedOutput());
        $schemaFile = dirname(__DIR__, 4) . '/data/sqlite/media_schema.sql';

        $import = new ReflectionMethod($installer, 'runQueriesFromFile');
        $import->invoke($installer, $schemaFile);
        $connection->executeStatement('INSERT INTO ezinfocollection (id, contentobject_id) VALUES (7, 42)');
        $connection->executeStatement(
            "INSERT INTO ezinfocollection_attribute (id, informationcollection_id, data_text) VALUES (9, 7, 'Answer')"
        );

        (new ReflectionMethod($installer, 'dropMediaSchemaTables'))->invoke($installer, $schemaFile);

        self::assertFalse(
            $connection->createSchemaManager()->tablesExist(['eztags']),
            'The tables of the demo are still created anew.'
        );

        $import->invoke($installer, $schemaFile);

        self::assertSame(
            'Answer',
            $connection->fetchOne(
                'SELECT a.data_text FROM ezinfocollection c'
                . ' INNER JOIN ezinfocollection_attribute a ON a.informationcollection_id = c.id'
                . ' WHERE c.contentobject_id = 42'
            )
        );
    }
}
