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
use Doctrine\DBAL\Platforms\MySQL84Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Ibexa\Bundle\RepositoryInstaller\Migration\DropBookmarkLocationForeignKeyMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaMigrationTag;
use Ibexa\Contracts\DoctrineMigrations\Migrations\MigrationRunContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

#[CoversClass(DropBookmarkLocationForeignKeyMigration::class)]
final class DropBookmarkLocationForeignKeyMigrationTest extends TestCase
{
    /**
     * @param string[] $expected
     */
    #[DataProvider('provideDatabases')]
    public function testDropsOnlyTheKeyToTheLocations(
        AbstractPlatform $platform,
        string $tableName,
        bool $hasKey,
        array $expected
    ): void {
        $table = new Table($tableName);
        $table->addColumn('node_id', 'integer');
        $table->addColumn('user_id', 'integer');
        $table->addForeignKeyConstraint('users', ['user_id'], ['id'], [], 'key_to_users');
        if ($hasKey) {
            $table->addForeignKeyConstraint('locations', ['node_id'], ['id'], [], 'another_name');
        }

        self::assertSame($expected, $this->getStatements($platform, $table));
    }

    /**
     * @return iterable<string, array{AbstractPlatform, string, bool, string[]}>
     */
    public static function provideDatabases(): iterable
    {
        foreach (['ezcontentbrowsebookmark', 'ibexa_content_bookmark'] as $table) {
            yield "MySQL, $table" => [
                new MySQL84Platform(),
                $table,
                true,
                ["ALTER TABLE $table DROP FOREIGN KEY `another_name`"],
            ];
            yield "PostgreSQL, $table" => [
                new PostgreSQLPlatform(),
                $table,
                true,
                ['ALTER TABLE ' . $table . ' DROP CONSTRAINT "another_name"'],
            ];
            yield "MySQL, $table, key absent" => [new MySQL84Platform(), $table, false, []];
            yield "PostgreSQL, $table, key absent" => [new PostgreSQLPlatform(), $table, false, []];
            yield "SQLite, $table" => [new SQLitePlatform(), $table, true, []];
        }
    }

    public function testIsRegisteredAsMigration(): void
    {
        $container = new ContainerBuilder();
        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../../../src/bundle/Core/Resources/config'));
        $loader->load('doctrine_migrations.php');

        self::assertTrue(
            $container->getDefinition(DropBookmarkLocationForeignKeyMigration::class)->hasTag(IbexaMigrationTag::TAG)
        );
    }

    public function testDoesNothingWithoutTheTable(): void
    {
        self::assertSame([], $this->getStatements(new MySQL84Platform(), null));
    }

    /**
     * @return string[]
     */
    private function getStatements(
        AbstractPlatform $platform,
        ?Table $table
    ): array {
        $schemaManager = self::createStub(AbstractSchemaManager::class);
        $schemaManager->method('introspectTableForeignKeyConstraintsByUnquotedName')->willReturnCallback(
            static fn (string $name): array => $table !== null && $table->getObjectName()->getUnqualifiedName()->getValue() === $name
                ? array_values($table->getForeignKeys())
                : []
        );
        $connection = self::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('getConfiguration')->willReturn(new Configuration());
        $connection->method('createSchemaManager')->willReturn($schemaManager);

        $migration = new DropBookmarkLocationForeignKeyMigration($connection, new NullLogger(), new MigrationRunContext());
        // A filter of the project can hide the table, so the migration does not rely on the schema
        $migration->up(new Schema());

        return array_map(static fn ($query): string => $query->getStatement(), $migration->getSql());
    }
}
