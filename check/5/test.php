<?php

/**
 * @copyright Copyright (C) Exponential Platform Contributors. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use PHPUnit\Framework\TestCase;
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

    /**
     * @group legacy the schema comes from the event, which is deprecated
     */
    public function testAnotherInstallationKeepsWhatVisitorsSentInForms(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schemaBuilder = self::createStub(SchemaBuilderInterface::class);
        $schemaBuilder->method('buildSchema')->willReturn(new Schema());
        $installer = new class($connection, $schemaBuilder, false) extends ExponentialMediaInstaller {
            protected function findLayoutsSchemaFile(): string
            {
                return __FILE__;
            }
        };
        $installer->setOutput(new BufferedOutput());
        $installer->importSchema();

        $connection->executeStatement('INSERT INTO ezinfocollection (id, contentobject_id) VALUES (7, 42)');
        $connection->executeStatement(
            "INSERT INTO ezinfocollection_attribute (id, informationcollection_id, data_text) VALUES (9, 7, 'Answer')"
        );
        $connection->executeStatement("INSERT INTO novaseo_meta VALUES (1, 'title', 'Demo', 1)");

        $installer->importSchema();

        self::assertSame(
            'Answer',
            $connection->fetchOne(
                'SELECT a.data_text FROM ezinfocollection c'
                . ' INNER JOIN ezinfocollection_attribute a ON a.informationcollection_id = c.id'
                . ' WHERE c.contentobject_id = 42'
            )
        );
        self::assertSame(
            0,
            (int)$connection->fetchOne('SELECT COUNT(*) FROM novaseo_meta'),
            'The tables of the demo are still created anew.'
        );
    }
}
