<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Another installation of the demo does not delete what visitors sent in forms.
 */
#[CoversClass(ExponentialMediaInstaller::class)]
#[RequiresPhpExtension('pdo_sqlite')]
final class ExponentialMediaInstallerFormsTest extends TestCase
{
    public function testAnotherInstallationKeepsWhatVisitorsSentInForms(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $installer = new ExponentialMediaInstaller($connection);
        $installer->setOutput(new BufferedOutput());
        $schemaFile = dirname(__DIR__, 4) . '/data/sqlite/media_schema.sql';

        $import = new ReflectionMethod($installer, 'runQueriesFromFile');
        $import->invoke($installer, $schemaFile);
        $connection->executeStatement('INSERT INTO ezinfocollection (id, contentobject_id) VALUES (7, 42)');
        $connection->executeStatement(
            "INSERT INTO ezinfocollection_attribute (id, informationcollection_id, data_text) VALUES (9, 7, 'Answer')"
        );

        (new ReflectionMethod($installer, 'dropTablesCreatedBy'))->invoke($installer, $schemaFile);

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
