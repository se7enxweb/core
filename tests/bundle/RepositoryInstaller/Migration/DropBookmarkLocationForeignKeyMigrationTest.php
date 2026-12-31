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
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\PostgreSQL100Platform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Ibexa\Bundle\RepositoryInstaller\Migration\DropBookmarkLocationForeignKeyMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaMigrationTag;
use Ibexa\Contracts\DoctrineMigrations\Migrations\MigrationRunContext;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

/**
 * @covers \Ibexa\Bundle\RepositoryInstaller\Migration\DropBookmarkLocationForeignKeyMigration
 */
final class DropBookmarkLocationForeignKeyMigrationTest extends TestCase
{
    /**
     * @dataProvider provideDatabases
     *
     * @param string[] $expected
     */
    public function testDropsOnlyTheKeyToTheLocations(
        AbstractPlatform $platform,
        string $tableName,
        bool $hasKey,
        array $expected
    ): void {
        $table = new Table($tableName);
        $table->addColumn('node_id', 'integer');
        $table->addColumn('user_id', 'integer');
        $table->addForeignKeyConstraint($this->createOther('users'), ['user_id'], ['id'], [], 'key_to_users');
        if ($hasKey) {
            $table->addForeignKeyConstraint($this->createOther('locations'), ['node_id'], ['id'], [], 'another_name');
        }

        self::assertSame($expected, $this->getStatements($platform, $table));
    }

    /**
     * @return iterable<string, array{AbstractPlatform, string, bool, string[]}>
     */
    public function provideDatabases(): iterable
    {
        foreach (['ezcontentbrowsebookmark', 'ibexa_content_bookmark'] as $table) {
            yield "MySQL, $table" => [
                new MySQL80Platform(),
                $table,
                true,
                ["ALTER TABLE $table DROP FOREIGN KEY another_name"],
            ];
            yield "PostgreSQL, $table" => [
                new PostgreSQL100Platform(),
                $table,
                true,
                ["ALTER TABLE $table DROP CONSTRAINT another_name"],
            ];
            yield "MySQL, $table, key absent" => [new MySQL80Platform(), $table, false, []];
            yield "PostgreSQL, $table, key absent" => [new PostgreSQL100Platform(), $table, false, []];
            yield "SQLite, $table" => [new SqlitePlatform(), $table, true, []];
        }
    }

    public function testIsRegisteredAsMigration(): void
    {
        $container = new ContainerBuilder();
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../../../../src/bundle/Core/Resources/config'));
        $loader->load('doctrine_migrations.yml');

        self::assertTrue(
            $container->getDefinition(DropBookmarkLocationForeignKeyMigration::class)->hasTag(IbexaMigrationTag::TAG)
        );
    }

    public function testDoesNothingWithoutTheTable(): void
    {
        self::assertSame([], $this->getStatements(new MySQL80Platform(), null));
    }

    /**
     * @return string[]
     */
    private function getStatements(
        AbstractPlatform $platform,
        ?Table $table
    ): array {
        $schemaManager = $this->createStub(AbstractSchemaManager::class);
        $schemaManager->method('listTableForeignKeys')->willReturnCallback(
            static fn (string $name): array => $table !== null && $table->getName() === $name
                ? array_values($table->getForeignKeys())
                : []
        );
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('getConfiguration')->willReturn(new Configuration());
        $connection->method('getSchemaManager')->willReturn($schemaManager);

        $migration = new DropBookmarkLocationForeignKeyMigration($connection, new NullLogger(), new MigrationRunContext());
        // A filter of the project can hide the table, so the migration does not rely on the schema
        $migration->up(new Schema());

        return array_map(static fn ($query): string => $query->getStatement(), $migration->getSql());
    }

    private function createOther(string $name): Table
    {
        $table = new Table($name);
        $table->addColumn('id', 'integer');

        return $table;
    }
}
