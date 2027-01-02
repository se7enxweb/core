<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\RenameSchemaTo5_0Migration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\MigrationRunContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A "schema_filter" of the project hides the tables of the platform, so they are not in the schema a migration gets.
 */
#[CoversClass(RenameSchemaTo5_0Migration::class)]
final class RenameHiddenTablesTest extends TestCase
{
    public function testAnIncompleteDatabaseIsNotChanged(): void
    {
        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessage('The tables cannot be renamed, and nothing was changed.');

        $this->getStatements('ezcontentobject');
    }

    public function testRenamedTablesAreLeftAlone(): void
    {
        self::assertSame([], $this->getStatements('ibexa_content'));
    }

    /**
     * @return array<mixed>
     */
    private function getStatements(string $existingTable): array
    {
        $connection = $this->createConnection();
        $connection->executeStatement(sprintf('CREATE TABLE %s (id INTEGER NOT NULL)', $existingTable));
        $migration = new RenameSchemaTo5_0Migration($connection, new NullLogger(), new MigrationRunContext());
        $migration->up(new Schema());

        return $migration->getSql();
    }

    private function createConnection(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->getConfiguration()->setSchemaAssetsFilter(static fn (): bool => false);

        return $connection;
    }
}
