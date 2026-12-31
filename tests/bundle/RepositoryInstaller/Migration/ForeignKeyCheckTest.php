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
use Ibexa\Bundle\RepositoryInstaller\Migration\DiffSchemaAdapter;
use Ibexa\Bundle\RepositoryInstaller\Migration\ForeignKeyCheck;
use Ibexa\DoctrineSchema\Database\DbPlatform\SqliteDbPlatform;
use Ibexa\DoctrineSchema\Importer\SchemaImporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ForeignKeyCheck::class)]
final class ForeignKeyCheckTest extends TestCase
{
    /** The translations of field definitions point to it. */
    private const string LANGUAGES = 'ibexa_content_language';

    private const string CONTENT_TYPES = 'ibexa_content_type';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (self::getDeclaredSchema()->toSql(new SqliteDbPlatform()) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    public function testAMigrationThatDropsATableOthersPointToIsStopped(): void
    {
        $this->connection->executeStatement('PRAGMA foreign_keys = ON');
        $schema = self::getDeclaredSchema();
        $schema->getTable(self::LANGUAGES)->getColumn('name')->setLength(100);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('create again: ' . self::LANGUAGES . '.');
        $this->check($schema);
    }

    /**
     * SQLite adds a column without a new table, but Doctrine removes it with one.
     */
    public function testTheWayBackIsCheckedToo(): void
    {
        $this->connection->executeStatement('PRAGMA foreign_keys = ON');
        $schema = self::getDeclaredSchema();
        $schema->getTable(self::LANGUAGES)->addColumn('extra', 'integer', ['notnull' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('create again: ' . self::LANGUAGES . '.');
        $this->check($schema);
    }

    #[DataProvider('provideHarmlessMigrations')]
    public function testOtherMigrationsAreNotStopped(
        bool $isEnforced,
        ?string $changedTable
    ): void {
        $this->connection->executeStatement('PRAGMA foreign_keys = ' . ($isEnforced ? 'ON' : 'OFF'));
        $schema = self::getDeclaredSchema();
        if ($changedTable !== null) {
            $schema->getTable($changedTable)->addColumn('extra', 'integer', ['notnull' => false]);
        }

        $this->check($schema);

        $this->expectNotToPerformAssertions();
    }

    /**
     * @return iterable<string, array{bool, string|null}>
     */
    public static function provideHarmlessMigrations(): iterable
    {
        yield 'no difference' => [true, null];
        yield 'no other table points to the table' => [true, self::CONTENT_TYPES];
        yield 'foreign keys are not enforced' => [false, self::LANGUAGES];
    }

    private function check(Schema $schema): void
    {
        (new ForeignKeyCheck($this->connection))->check((new DiffSchemaAdapter($this->connection))->adapt($schema));
    }

    private static function getDeclaredSchema(): Schema
    {
        return (new SchemaImporter())->importFromFile(
            dirname(__DIR__, 4) . '/src/bundle/Core/Resources/config/storage/legacy/schema.yaml'
        );
    }
}
