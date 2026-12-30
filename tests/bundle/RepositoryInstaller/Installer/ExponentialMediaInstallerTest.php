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
}
