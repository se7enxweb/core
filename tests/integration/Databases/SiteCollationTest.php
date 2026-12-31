<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Databases;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Adoption\SchemaAdopter;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddExtraLanguageTablesMigration;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\Tests\Integration\SharedDatabase\ExponentialDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * New tables of a site whose tables have another collation than a new installation has. MySQL and MariaDB refuse to
 * compare the texts of two collations.
 *
 * Every case is also made without the reader of the site's collation, as in versions up to 6.0.0.8. The comparison has
 * to fail there, or it would prove nothing.
 */
final class SiteCollationTest extends TestCase
{
    private const string COLLATION = 'utf8mb4_general_ci';

    /** "Illegal mix of collations" */
    private const int ILLEGAL_MIX = 1267;

    private const string PLATFORM_CONTENT_TABLE = 'ibexa_content';

    private const string EXPONENTIAL_CONTENT_TABLE = 'ezcontentobject';

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($_ENV[TestKernel::NAMES]);
    }

    #[DataProvider('provideEngines')]
    public function testAdoptedDatabaseOfExponential(string $engine): void
    {
        if ($this->hasNoCollations($engine)) {
            return;
        }

        $connection = $this->useDatabaseOfExponential($engine);
        $platformConnection = self::getContainer()->get('ibexa.persistence.connection');
        $schemaBuilder = self::getContainer()->get(SchemaBuilderInterface::class);
        self::assertInstanceOf(Connection::class, $platformConnection);
        self::assertInstanceOf(SchemaBuilderInterface::class, $schemaBuilder);
        $adopter = new SchemaAdopter($platformConnection, $schemaBuilder, new ExponentialNames());
        $adopter->apply($adopter->plan());
        $this->assertCannotBeCompared($connection, self::EXPONENTIAL_CONTENT_TABLE);
        $connection->close();

        $connection = $this->useDatabaseOfExponential($engine);
        $tester = $this->executeCommandWithErrorOutput(
            'exponential:database:adopt',
            ['--apply' => true, '--backup-exists' => true]
        );
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString(self::COLLATION, $tester->getErrorOutput());
        self::assertStringNotContainsString(self::COLLATION, $tester->getDisplay());
        $this->assertCanBeCompared($connection, self::EXPONENTIAL_CONTENT_TABLE);
        $connection->close();
    }

    #[DataProvider('provideEngines')]
    public function testMigratedDatabaseOfThePlatform(string $engine): void
    {
        if ($this->hasNoCollations($engine)) {
            return;
        }

        $database = $this->createDatabase($engine, 'collation');
        $this->useDatabase($database->url);
        $this->install();
        $connection = $database->connect();
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($connection->fetchFirstColumn('SHOW TABLES') as $table) {
            $connection->executeStatement(
                "ALTER TABLE `$table` CONVERT TO CHARACTER SET utf8mb4 COLLATE " . self::COLLATION
            );
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');

        $this->dropExtraLanguageTables($connection);
        $migration = new AddExtraLanguageTablesMigration($connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
        $this->assertCannotBeCompared($connection, self::PLATFORM_CONTENT_TABLE);

        $this->dropExtraLanguageTables($connection);
        self::assertSame(1, (int)$connection->delete(
            'ibexa_doctrine_migration_versions',
            ['version' => AddExtraLanguageTablesMigration::class]
        ));
        // As a command of its own: after the installation, the messages would not go to the console
        $this->useDatabase($database->url);
        $tester = $this->executeCommand('ibexa:doctrine:migrations:migrate');
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('The new tables get the collation ' . self::COLLATION, $tester->getDisplay());
        $this->assertCanBeCompared($connection, self::PLATFORM_CONTENT_TABLE);

        // The database converts texts of another character set, so exponential:database:check does not name them
        $connection->executeStatement('ALTER TABLE ' . Gateway::LANGUAGE_TABLE . ' CONVERT TO CHARACTER SET latin1');
        self::assertGreaterThan(0, $this->countNamesInBoth($connection, self::PLATFORM_CONTENT_TABLE));
        $connection->close();
    }

    private function hasNoCollations(string $engine): bool
    {
        if (TestDatabase::get($engine, 'collation')->isMySql()) {
            return false;
        }
        $this->expectNotToPerformAssertions();

        return true;
    }

    /**
     * Exponential names no collation, so its tables get the one of the database.
     */
    private function useDatabaseOfExponential(string $engine): Connection
    {
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory === '') {
            self::markTestSkipped('EXPONENTIAL_DIR is the path of a checkout of Exponential.');
        }

        $database = $this->createDatabase($engine, 'collation');
        $connection = $database->connect();
        $connection->executeStatement(
            "ALTER DATABASE $database->name CHARACTER SET utf8mb4 COLLATE " . self::COLLATION
        );
        putenv('EXPECTED_DATABASE=' . str_replace('-', ' ', $engine));
        (new ExponentialDatabase($connection, $directory))->create();
        // Newer versions of Exponential have them already
        $this->dropExtraLanguageTables($connection);

        $_ENV[TestKernel::NAMES] = '1';
        $this->useDatabase($database->url);

        return $connection;
    }

    private function dropExtraLanguageTables(Connection $connection): void
    {
        foreach (Gateway::TABLES as $table) {
            $connection->executeStatement("DROP TABLE IF EXISTS $table");
        }
    }

    private function assertCannotBeCompared(
        Connection $connection,
        string $contentTable
    ): void {
        try {
            $this->countNamesInBoth($connection, $contentTable);
        } catch (DriverException $e) {
            self::assertSame(self::ILLEGAL_MIX, $e->getCode(), $e->getMessage());

            return;
        }
        self::fail('The texts of the new table can be compared without the change too.');
    }

    private function assertCanBeCompared(
        Connection $connection,
        string $contentTable
    ): void {
        $connection->insert(Gateway::LANGUAGE_TABLE, [
            'id' => 1000000001,
            'locale' => 'gsw-CH',
            'name' => $connection->fetchOne("SELECT name FROM $contentTable WHERE name <> '' ORDER BY id"),
        ]);

        self::assertGreaterThan(0, $this->countNamesInBoth($connection, $contentTable));
    }

    /**
     * Joins a new table with an old one.
     */
    private function countNamesInBoth(
        Connection $connection,
        string $contentTable
    ): int {
        return (int)$connection->fetchOne(
            'SELECT COUNT(*) FROM ' . Gateway::LANGUAGE_TABLE . " l INNER JOIN $contentTable c ON c.name = l.name"
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private function executeCommandWithErrorOutput(
        string $command,
        array $input
    ): ApplicationTester {
        self::assertNotNull(self::$kernel);
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(
            ['command' => $command] + $input,
            ['interactive' => false, 'capture_stderr_separately' => true]
        );

        return $tester;
    }
}
