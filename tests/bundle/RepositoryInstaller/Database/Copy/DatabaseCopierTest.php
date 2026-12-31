<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Database\Copy;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ServerVersionProvider;
use Ibexa\Bundle\RepositoryInstaller\Adoption\DatabaseContentInspector;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\CopyOptions;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\CopyProgress;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\CopyRefusedException;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\DatabaseCopier;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The copies themselves are tested on real servers, see the integration tests.
 */
#[CoversClass(DatabaseCopier::class)]
final class DatabaseCopierTest extends TestCase
{
    public function testADatabaseWithoutSqlIsRefusedBeforeItIsAsked(): void
    {
        $driver = new class() implements Driver {
            public function connect(array $params): Driver\Connection
            {
                throw new LogicException('No query is expected');
            }

            public function getDatabasePlatform(ServerVersionProvider $versionProvider): never
            {
                throw new LogicException('No SQL is expected');
            }

            public function getExceptionConverter(): never
            {
                throw new LogicException('No query is expected');
            }
        };
        $connection = DriverManager::getConnection(['driverClass' => $driver::class]);
        $copier = new DatabaseCopier(
            $connection,
            new DatabaseContentInspector($connection),
            self::createStub(SchemaBuilderInterface::class)
        );

        $this->expectException(CopyRefusedException::class);
        $this->expectExceptionMessage('The site uses a database this command cannot read yet.');

        $copier->copy('sqlite:///:memory:', new CopyOptions(false, false, false), self::createStub(CopyProgress::class));
    }
}
