<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddExtraLanguageTablesMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\MigrationRunContext;
use Ibexa\Contracts\DoctrineSchema\Database\Collation\SiteCollationReaderInterface;
use Ibexa\Contracts\DoctrineSchema\Database\Collation\TableCollation;
use Ibexa\Contracts\DoctrineSchema\Database\DefaultTableOptions;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\DoctrineSchema\Importer\SchemaImporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\ErrorHandler\BufferingLogger;

#[CoversClass(AddExtraLanguageTablesMigration::class)]
final class AddExtraLanguageTablesMigrationTest extends TestCase
{
    private const string SCHEMA = __DIR__ . '/../../../../src/bundle/Core/Resources/config/storage/legacy/schema.yaml';

    public function testTablesAreThoseOfTheSchema(): void
    {
        $connection = $this->createConnection();
        $this->migrate($connection);

        $installed = $this->createConnection();
        $schema = (new SchemaImporter())->importFromFile(self::SCHEMA);
        foreach (Gateway::TABLES as $table) {
            $installed->createSchemaManager()->createTable($schema->getTable($table));
        }

        self::assertCount(5, $connection->createSchemaManager()->introspectTableNames());
        $difference = $connection->createSchemaManager()->createComparator()->compareSchemas(
            $installed->createSchemaManager()->introspectSchema(),
            $connection->createSchemaManager()->introspectSchema()
        );
        self::assertTrue($difference->isEmpty());
    }

    public function testAddsOnlyWhatIsMissing(): void
    {
        $connection = $this->createConnection();
        $this->migrate($connection);
        $connection->insert(Gateway::LANGUAGE_TABLE, ['id' => 1000000001, 'locale' => 'gsw-CH', 'name' => 'x']);
        $connection->executeStatement('DROP TABLE ' . Gateway::URL_ALIAS_TABLE);

        self::assertNotSame(0, $this->migrate($connection));
        self::assertTrue($connection->createSchemaManager()->tableExists(Gateway::URL_ALIAS_TABLE));
        self::assertSame('gsw-CH', $connection->fetchOne('SELECT locale FROM ' . Gateway::LANGUAGE_TABLE));
        self::assertSame(0, $this->migrate($connection));
    }

    private function createConnection(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    private function migrate(Connection $connection): int
    {
        $migration = new AddExtraLanguageTablesMigration($connection, new NullLogger(), new MigrationRunContext());
        $migration->up($connection->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }

        return count($migration->getSql());
    }

    /**
     * The tables of its content were created a moment before, with the default options.
     */
    public function testNewInstallationGetsTheSameTablesAsBefore(): void
    {
        $logger = new BufferingLogger();
        $options = new MigrationRunContext(DefaultTableOptions::AS_ARRAY);
        $collation = new TableCollation(DefaultTableOptions::CHARSET, DefaultTableOptions::COLLATION);

        $statements = $this->getMySqlStatements($logger, $options, $collation);

        self::assertCount(count(Gateway::TABLES), $statements);
        self::assertSame($this->getMySqlStatements($logger, $options, null), $statements);
        self::assertSame([], $logger->cleanLogs());
    }

    public function testNewTablesFollowTheContentAndNotTheOptions(): void
    {
        $logger = new BufferingLogger();
        foreach ([
            DefaultTableOptions::AS_ARRAY,
            ['charset' => 'utf8mb4', 'collate' => 'utf8mb4_unicode_ci'],
            ['collate' => 'utf8mb4_unicode_ci'],
        ] as $options) {
            $statements = $this->getMySqlStatements(
                $logger,
                new MigrationRunContext($options),
                new TableCollation('utf8mb4', 'utf8mb4_general_ci')
            );

            self::assertCount(count(Gateway::TABLES), $statements);
            foreach ($statements as $statement) {
                self::assertStringContainsString(
                    "\n) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB",
                    $statement
                );
                self::assertSame(1, substr_count($statement, 'COLLATE'));
            }
        }

        $messages = array_column($logger->cleanLogs(), 1);
        self::assertCount(3, $messages);
        self::assertStringContainsString('utf8mb4_unicode_520_ci', $messages[0]);
        self::assertStringContainsString('utf8mb4_unicode_ci', $messages[1]);
    }

    /**
     * @return list<string>
     */
    private function getMySqlStatements(
        LoggerInterface $logger,
        MigrationRunContext $runContext,
        ?TableCollation $siteCollation
    ): array {
        $connection = self::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('getConfiguration')->willReturn(new Configuration());
        $reader = self::createStub(SiteCollationReaderInterface::class);
        $reader->method('read')->willReturn($siteCollation);

        $migration = new AddExtraLanguageTablesMigration($connection, $logger, $runContext, $reader);
        $migration->up(new Schema());

        return array_values(array_map(static fn ($query): string => $query->getStatement(), $migration->getSql()));
    }
}
