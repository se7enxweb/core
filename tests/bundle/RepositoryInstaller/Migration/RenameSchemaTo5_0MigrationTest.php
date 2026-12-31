<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Migration\RenameSchemaTo5_0Migration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\MigrationRunContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(RenameSchemaTo5_0Migration::class)]
final class RenameSchemaTo5_0MigrationTest extends TestCase
{
    /**
     * In a dry run, the tables of a new installation are not there yet when this migration is asked.
     */
    #[TestWith([new SQLServerPlatform()])]
    #[TestWith([new OraclePlatform()])]
    public function testRenamesNothingWhereInstallationsStartWithTheCurrentSchema(AbstractPlatform $platform): void
    {
        self::assertSame(0, $this->countQueuedStatements($platform));
    }

    public function testRenamesWhereInstallationsStartWithTheSchemaOfVersion46(): void
    {
        self::assertGreaterThan(0, $this->countQueuedStatements(new SQLitePlatform()));
    }

    private function countQueuedStatements(AbstractPlatform $platform): int
    {
        $schemaManager = self::createStub(AbstractSchemaManager::class);
        $schemaManager->method('tablesExist')->willReturn(false);
        $connection = self::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('getConfiguration')->willReturn(new Configuration());
        $connection->method('createSchemaManager')->willReturn($schemaManager);

        $migration = new RenameSchemaTo5_0Migration($connection, new NullLogger(), new MigrationRunContext());
        $migration->up(new Schema());

        return count($migration->getSql());
    }
}
