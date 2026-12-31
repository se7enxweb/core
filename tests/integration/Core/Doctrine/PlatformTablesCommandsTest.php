<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\Persistence\ManagerRegistry;
use Ibexa\Contracts\Core\Test\IbexaKernelTestCase;
use Ibexa\Tests\Integration\Core\Doctrine\Stub\QueueSchemaListener;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * What the commands of Doctrine do with the tables of the platform, in a project with entities of its own.
 *
 * @covers \Ibexa\Bundle\Core\Doctrine\HiddenTablesSchemaListener
 * @covers \Ibexa\Bundle\Core\Doctrine\PlatformTablesFilter
 * @covers \Ibexa\Bundle\Core\EventListener\PlatformTablesCommandListener
 */
final class PlatformTablesCommandsTest extends IbexaKernelTestCase
{
    private const string DIFF = 'doctrine:migrations:diff';
    private const string UPDATE = 'doctrine:schema:update';
    private const string PLATFORM_DIFF = 'ibexa:doctrine:migrations:diff';
    private const string PLATFORM_SQL = 'ibexa:doctrine:schema:dump-sql';

    private const array SHOW_UPDATE = ['command' => self::UPDATE, '--dump-sql' => true, '--complete' => true];

    private const string UNKNOWN_TABLE = 'project_table_without_entity';

    /** Is in no schema */
    private const string MIGRATIONS_TABLE = 'ibexa_doctrine_migration_versions';

    private const string PROJECT_MIGRATIONS_TABLE = 'doctrine_migration_versions';

    private const string RENAMED_TABLE = 'project_renamed_table';

    private ApplicationTester $tester;

    private string $migrationsDirectory;

    protected static function getKernelClass(): string
    {
        return PlatformTablesTestKernel::class;
    }

    /**
     * @dataProvider provideComparingCommands
     *
     * @param array<string, mixed> $input
     */
    public function testOnlyTheTablesOfTheProjectAreInTheResult(array $input): void
    {
        $this->boot(true);

        $sql = $this->runComparison($input);

        self::assertStringContainsString('CREATE TABLE project_note ', $sql);
        self::assertStringContainsString('CREATE TABLE project_note_link ', $sql);
        self::assertSame([], $this->findPlatformNames($sql), $sql);
        self::assertStringNotContainsString('DROP ', $this->getStatementsForUp($sql), $sql);
        self::assertSame('', $this->tester->getErrorOutput());
    }

    /**
     * @dataProvider provideComparingCommands
     *
     * @param array<string, mixed> $input
     */
    public function testWithoutTheSettingOnlyAWarningIsAdded(array $input): void
    {
        $this->boot(false);

        $sql = $this->runComparison($input);

        self::assertStringContainsString('CREATE TABLE project_note ', $sql);
        self::assertMatchesRegularExpression('/DROP TABLE (IF EXISTS )?ibexa_content\b/', $sql);
        $this->assertWarning('The setting "ibexa.orm.hide_platform_tables: true" leaves them out');
        self::assertStringNotContainsString('hide_platform_tables', $this->tester->getDisplay());
    }

    /**
     * @dataProvider provideSettings
     */
    public function testUpdateThatDropsNothingNeedsNoWarning(bool $isHidden): void
    {
        $this->boot($isHidden);

        $sql = $this->runComparison(['command' => self::UPDATE, '--dump-sql' => true]);

        self::assertStringContainsString('CREATE TABLE project_note ', $sql);
        self::assertSame([], $this->findPlatformNames($sql), $sql);
        self::assertStringNotContainsString('hide_platform_tables', $this->tester->getErrorOutput());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideComparingCommands(): iterable
    {
        yield 'migration' => [['command' => self::DIFF]];
        yield 'update' => [self::SHOW_UPDATE];
    }

    /**
     * Doctrine drops a table that no entity describes. That it is one of the project is nothing the platform can know.
     *
     * @dataProvider provideComparingCommands
     *
     * @param array<string, mixed> $input
     */
    public function testATableOfTheProjectWithoutAnEntityIsTreatedAsBefore(array $input): void
    {
        $this->boot(true);
        $this->withTable($this->getConnection('default'), self::UNKNOWN_TABLE, function () use ($input): void {
            $sql = $this->runComparison($input);

            self::assertMatchesRegularExpression('/DROP TABLE (IF EXISTS )?' . self::UNKNOWN_TABLE . '\b/', $sql);
            self::assertSame([], $this->findPlatformNames($sql), $sql);
        });
    }

    /**
     * Otherwise Doctrine would not see what is different.
     *
     * @dataProvider provideComparingCommands
     *
     * @param array<string, mixed> $input
     */
    public function testATableAnEntityDescribesStaysVisible(array $input): void
    {
        $this->boot(true);

        $sql = $this->runComparison($input + ['--em' => 'bookmark']);

        $names = $this->findPlatformNames($sql);
        self::assertNotSame([], $names);
        foreach ($names as $name) {
            self::assertStringStartsWith('ibexa_content_bookmark', $name, $sql);
        }
    }

    /**
     * Symfony adds the table of the queue to those of the entities.
     *
     * @dataProvider provideComparingCommands
     *
     * @param array<string, mixed> $input
     */
    public function testATableOfThePlatformAnotherListenerAddsIsNotInTheResult(array $input): void
    {
        $this->boot(true);
        QueueSchemaListener::$isActive = true;
        try {
            $sql = $this->runComparison($input);
        } finally {
            QueueSchemaListener::$isActive = false;
        }

        self::assertStringContainsString('CREATE TABLE project_note ', $sql);
        self::assertSame([], $this->findPlatformNames($sql), $sql);
    }

    /**
     * PostgreSQL has a sequence for each id. Doctrine takes one the table does not use for one of its own.
     *
     * @dataProvider provideComparingCommands
     *
     * @param array<string, mixed> $input
     */
    public function testSequencesOfThePlatformAreNotInTheResult(array $input): void
    {
        $this->boot(true);
        $connection = $this->getConnection('default');
        $isPostgreSql = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
        $connection->beginTransaction();
        try {
            if ($isPostgreSql) {
                $connection->executeStatement('ALTER TABLE ibexa_content_tree ALTER node_id DROP DEFAULT');
                $connection->executeStatement('ALTER SEQUENCE ibexa_content_tree_node_id_seq OWNED BY NONE');
            }
            $sql = $this->runComparison($input);
        } finally {
            $connection->rollBack();
        }

        self::assertSame([], $this->findPlatformNames($sql), $sql);
    }

    public function testValidationNamesOnlyTheTablesOfTheProject(): void
    {
        $this->boot(true);

        $this->runWithEvents(['command' => 'doctrine:schema:validate', '-v' => true]);

        $result = $this->tester->getDisplay() . $this->tester->getErrorOutput();
        self::assertSame(2, $this->tester->getStatusCode(), $result);
        self::assertStringContainsString('CREATE TABLE project_note ', $result);
        self::assertSame([], $this->findPlatformNames($result), $result);
    }

    public function testValidationOfTheEntitiesAloneNeedsNoWarning(): void
    {
        $this->boot(false);

        $this->runWithEvents(['command' => 'doctrine:schema:validate', '--skip-sync' => true]);

        self::assertSame(0, $this->tester->getStatusCode(), $this->tester->getErrorOutput());
        self::assertStringNotContainsString('hide_platform_tables', $this->tester->getErrorOutput());
    }

    /**
     * @dataProvider provideSettings
     */
    public function testADatabaseOfTheProjectIsTreatedAsBefore(bool $isHidden): void
    {
        $this->boot($isHidden);
        $this->getConnection('project')->executeStatement('CREATE TABLE ' . self::UNKNOWN_TABLE . ' (id INTEGER)');

        $sql = $this->runComparison(self::SHOW_UPDATE + ['--em' => 'project']);

        self::assertStringContainsString('CREATE TABLE project_note ', $sql);
        self::assertStringContainsString('DROP TABLE ' . self::UNKNOWN_TABLE, $sql);
        self::assertSame('', $this->tester->getErrorOutput());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideSettings(): iterable
    {
        yield 'hidden' => [true];
        yield 'not hidden' => [false];
    }

    /**
     * @dataProvider provideSettings
     */
    public function testTheDatabaseOfASecondRepository(bool $isHidden): void
    {
        $this->boot($isHidden);
        $connection = $this->getConnection('second');
        // Not the one of the content, which has to have a table with the version next to it
        $connection->executeStatement('CREATE TABLE ibexa_binary_file (id INTEGER)');
        $connection->executeStatement('CREATE TABLE ' . self::MIGRATIONS_TABLE . ' (version VARCHAR(191))');

        $sql = $this->runComparison(['command' => self::DIFF, '--em' => 'second']);

        self::assertStringContainsString('CREATE TABLE project_note ', $sql);
        if ($isHidden) {
            self::assertSame([], $this->findPlatformNames($sql), $sql);
            self::assertSame('', $this->tester->getErrorOutput());
        } else {
            self::assertStringContainsString('DROP TABLE ibexa_binary_file', $sql);
            $this->assertWarning('Read it before you run it');
        }
    }

    public function testAnExpressionForTheTablesOfTheProjectNeedsNoWarning(): void
    {
        $this->boot(false);

        $sql = $this->runComparison(['command' => self::DIFF, '--filter-expression' => '/^project_/']);

        self::assertStringContainsString('CREATE TABLE project_note ', $sql);
        self::assertSame([], $this->findPlatformNames($sql), $sql);
        self::assertSame('', $this->tester->getErrorOutput());
    }

    public function testAnExpressionReplacesTheSetting(): void
    {
        $this->boot(true);

        $this->runComparison(['command' => self::DIFF, '--filter-expression' => '/^(project_|ibexa_content$)/']);

        $this->assertWarning('The option --filter-expression replaces the setting');
    }

    /**
     * @dataProvider providePlatformCommands
     *
     * @param array<string, mixed> $input
     */
    public function testTheCommandsOfThePlatformCompareNoOtherTables(
        bool $isHidden,
        array $input
    ): void {
        $this->boot($isHidden);
        $this->withOtherTables(function () use ($input): void {
            $sql = $this->runComparison($input);

            self::assertSame(['ibexa_content_bookmark'], $this->findNewTables($sql), $sql);
            foreach ([self::UNKNOWN_TABLE, self::RENAMED_TABLE, self::PROJECT_MIGRATIONS_TABLE] as $table) {
                self::assertStringNotContainsString($table, $sql);
            }
            self::assertStringNotContainsString('--filter-expression', $this->tester->getErrorOutput());
            self::assertTrue($this->getConnection('default')->createSchemaManager()->tablesExist([self::UNKNOWN_TABLE]));
        });
    }

    /**
     * @return iterable<string, array{bool, array<string, mixed>}>
     */
    public static function providePlatformCommands(): iterable
    {
        foreach (self::provideSettings() as $name => [$isHidden]) {
            yield 'migration, ' . $name => [$isHidden, ['command' => self::PLATFORM_DIFF]];
            yield 'statements, ' . $name => [$isHidden, ['command' => self::PLATFORM_SQL, '--compare' => true]];
        }
    }

    public function testAnExpressionReplacesTheTablesOfThePlatform(): void
    {
        $this->boot(false);
        $this->withOtherTables(function (): void {
            $sql = $this->runComparison(['command' => self::PLATFORM_DIFF, '--filter-expression' => '/^project_table/']);

            self::assertMatchesRegularExpression('/DROP TABLE (IF EXISTS )?' . self::UNKNOWN_TABLE . '\b/', $sql);
            self::assertStringContainsString('--filter-expression matches', $this->tester->getErrorOutput());

            $this->runComparison(['command' => self::PLATFORM_DIFF, '--filter-expression' => '/^ibexa_content_bookmark$/']);

            self::assertStringNotContainsString('--filter-expression matches', $this->tester->getErrorOutput());
        });
    }

    public function testTheTablesOfAFileAreCompared(): void
    {
        $this->boot(false);
        $file = $this->migrationsDirectory . '/tables.yaml';
        file_put_contents($file, sprintf(
            'tables: { %s: { id: { id: { type: integer } }, fields: { added_column: { type: integer, nullable: true } } } }',
            self::UNKNOWN_TABLE
        ));
        $this->withTable($this->getConnection('default'), self::UNKNOWN_TABLE, function () use ($file): void {
            $sql = $this->runComparison(['command' => self::PLATFORM_SQL, '--compare' => true, 'file' => $file]);

            self::assertStringContainsString('added_column', $sql);
            self::assertMatchesRegularExpression('/DROP TABLE (IF EXISTS )?ibexa_content\b/', $sql);
            self::assertSame([], $this->findNewTables($sql), $sql);
        });
        unlink($file);
    }

    public function testTheCommandReportsAFileItCannotRead(): void
    {
        $this->boot(false);

        $this->runWithEvents(['command' => self::PLATFORM_SQL, '--compare' => true, 'file' => 'missing-tables.yaml']);

        self::assertNotSame(0, $this->tester->getStatusCode());
        self::assertStringContainsString('missing-tables.yaml', $this->tester->getErrorOutput());
        self::assertStringNotContainsString('TABLE', $this->tester->getDisplay());
    }

    /**
     * The commands of the platform and its installer need all tables.
     */
    public function testAfterTheCommandAllTablesAreVisible(): void
    {
        $this->boot(true);

        $this->runComparison(self::SHOW_UPDATE);

        self::assertTrue($this->getConnection('default')->createSchemaManager()->tablesExist(['ibexa_content']));
    }

    private function boot(bool $isHidden): void
    {
        $kernel = $isHidden ? new HiddenPlatformTablesTestKernel('test', true) : new PlatformTablesTestKernel('test', true);
        $kernel->boot();
        static::$kernel = $kernel;
        static::$booted = true;

        $directory = $kernel->getContainer()->getParameter(PlatformTablesTestKernel::MIGRATIONS_DIRECTORY);
        self::assertIsString($directory);
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        $this->migrationsDirectory = $directory;
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $this->tester = new ApplicationTester($application);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return string the statements the command shows or writes into a migration
     */
    private function runComparison(array $input): string
    {
        $this->runWithEvents($input);
        $display = $this->tester->getDisplay();
        self::assertSame(0, $this->tester->getStatusCode(), $display . $this->tester->getErrorOutput());
        if (!in_array($input['command'], [self::DIFF, self::PLATFORM_DIFF], true)) {
            return $display;
        }

        $files = (array)glob($this->migrationsDirectory . '/Version*.php');
        self::assertCount(1, $files, $display);
        $migration = (string)file_get_contents((string)$files[0]);
        unlink((string)$files[0]);

        return $this->getStatementsForUp($migration);
    }

    /**
     * Unlike CommandTester, this sends the events of the console.
     *
     * @param array<string, mixed> $input
     */
    private function runWithEvents(array $input): void
    {
        $this->tester->run($input, ['interactive' => false, 'capture_stderr_separately' => true]);
    }

    /**
     * The method "down" of a migration takes everything back.
     */
    private function getStatementsForUp(string $migration): string
    {
        return explode('function down(', $migration)[0];
    }

    /**
     * @return string[]
     */
    private function findPlatformNames(string $sql): array
    {
        preg_match_all('/\b(?:ibexa|ez)[a-z]*_\w+|\bezcontent\w+/i', $sql, $matches);

        return array_values(array_unique($matches[0]));
    }

    private function assertWarning(string $text): void
    {
        $warning = (string)preg_replace('/\s+/', ' ', $this->tester->getErrorOutput());
        self::assertStringContainsString('Doctrine compares tables of the platform too', $warning);
        self::assertStringContainsString($text, $warning);
    }

    /**
     * SQLite changes a table by creating it again, and keeps its rows in a temporary one until then.
     *
     * @return string[]
     */
    private function findNewTables(string $sql): array
    {
        preg_match_all('/CREATE TABLE \W?(\w+)/', $sql, $created);
        preg_match_all('/DROP TABLE \W?__temp__(\w+)/', $sql, $rebuilt);

        return array_values(array_diff($created[1], $rebuilt[1]));
    }

    /**
     * One of the project, those that record the migrations, and one of the platform has another name, so that it is missing.
     */
    private function withOtherTables(callable $test): void
    {
        $connection = $this->getConnection('default');
        $createdTables = [];
        foreach ([self::MIGRATIONS_TABLE => 'ibexa:', self::PROJECT_MIGRATIONS_TABLE => ''] as $table => $prefix) {
            if (!$connection->createSchemaManager()->tablesExist([$table])) {
                $this->runWithEvents(['command' => $prefix . 'doctrine:migrations:sync-metadata-storage']);
                self::assertSame(0, $this->tester->getStatusCode(), $this->tester->getDisplay());
                $createdTables[] = $table;
            }
        }
        $this->renameTable($connection, 'ibexa_content_bookmark', self::RENAMED_TABLE);
        try {
            $this->withTable($connection, self::UNKNOWN_TABLE, $test);
        } finally {
            $this->renameTable($connection, self::RENAMED_TABLE, 'ibexa_content_bookmark');
            foreach ($createdTables as $table) {
                $connection->executeStatement('DROP TABLE ' . $table);
            }
        }
    }

    private function renameTable(
        Connection $connection,
        string $from,
        string $to
    ): void {
        foreach ($connection->getDatabasePlatform()->getRenameTableSQL($from, $to) as $sql) {
            $connection->executeStatement($sql);
        }
    }

    /**
     * No transaction takes the table back: these kernels have a connection of their own.
     */
    private function withTable(
        Connection $connection,
        string $table,
        callable $test
    ): void {
        $connection->executeStatement(sprintf('CREATE TABLE %s (id INTEGER NOT NULL)', $table));
        try {
            $test();
        } finally {
            $connection->executeStatement('DROP TABLE ' . $table);
        }
    }

    private function getConnection(string $name): Connection
    {
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $connection = $doctrine->getConnection($name);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
