<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Column;
use Ibexa\Bundle\RepositoryInstaller\Adoption\DatabaseContentInspector;
use Ibexa\Contracts\DoctrineSchema\Database\DefaultTableOptions;
use Ibexa\DoctrineSchema\Database\Collation\SiteCollationReader;
use PHPUnit\Framework\Attributes\Depends;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The platform and an Exponential 6 kernel use one database. The tests build on each other, in this order.
 *
 * Exponential itself does not run here: its SQL files create the database. What both do with the content afterwards is in
 * {@see ContentOfExponentialTest}.
 */
final class AdoptExponentialDatabaseTest extends KernelTestCase
{
    private Connection $connection;

    private ExponentialDatabase $database;

    public static function setUpBeforeClass(): void
    {
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory === '') {
            self::markTestSkipped('Set EXPONENTIAL_DIR to a checkout of se7enxweb/exponential.');
        }

        self::bootKernel();
        (new ExponentialDatabase(self::getConnection(), $directory))->create();
        self::ensureKernelShutdown();
    }

    public static function tearDownAfterClass(): void
    {
        self::bootKernel();
        (new ExponentialDatabase(self::getConnection(), (string)getenv('EXPONENTIAL_DIR')))->drop();
        self::ensureKernelShutdown();

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getConnection();
        $this->database = new ExponentialDatabase($this->connection, (string)getenv('EXPONENTIAL_DIR'));
    }

    public function testPlanChangesNothing(): void
    {
        $rows = $this->database->countRows();
        self::assertGreaterThan(0, $rows['ibexa_content']);

        $tester = $this->executeCommand('exponential:database:adopt', ['--dump-sql' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('ezuser.password_updated_at', $tester->getDisplay());
        self::assertStringContainsString('ALTER TABLE', $tester->getDisplay());
        self::assertStringNotContainsString('DROP ', $tester->getDisplay());
        // Exponential does not know the names of the platform
        self::assertStringNotContainsString('ibexa_user.', $tester->getDisplay());
        self::assertDoesNotMatchRegularExpression('/ALTER TABLE \W?ibexa_user\W/', $tester->getDisplay());
        self::assertStringContainsString('"ibexa.shared_database.exponential_root"', $tester->getDisplay());
        self::assertSame($rows, $this->database->countRows());
        self::assertFalse($this->hasColumn('ibexa_user', 'password_updated_at'));
    }

    public function testApplyAsksForABackup(): void
    {
        $rows = $this->database->countRows();

        $tester = $this->executeCommand('exponential:database:adopt', ['--apply' => true]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('--backup-exists', $tester->getDisplay());
        self::assertSame($rows, $this->database->countRows());
        self::assertFalse($this->hasColumn('ibexa_user', 'password_updated_at'));
    }

    public function testApplyAddsWhatIsMissingAndKeepsEveryRow(): void
    {
        $rows = $this->database->countRows();

        $tester = $this->executeCommand('exponential:database:adopt', ['--apply' => true, '--backup-exists' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertTrue($this->hasColumn('ibexa_user', 'password_updated_at'));
        // The note for Exponential that the platform can save in more than 62 languages
        ++$rows['ibexa_site_data'];
        self::assertSame($rows, array_intersect_key($this->database->countRows(), $rows));
    }

    /**
     * MySQL and MariaDB refuse to compare texts of two collations.
     */
    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testNewTablesHaveTheCollationOfTheContent(): void
    {
        $siteCollation = (new SiteCollationReader())->read($this->connection);
        if (!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::assertNull($siteCollation);

            return;
        }

        $collation = $siteCollation->collation ?? DefaultTableOptions::COLLATION;
        self::assertSame($collation, $this->connection->fetchOne(
            'SELECT table_collation FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            ['ibexa_token']
        ));
    }

    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testSecondRunHasNothingToDo(): void
    {
        self::assertTrue((new DatabaseContentInspector($this->connection))->hasExponentialContent());

        $rows = $this->database->countRows();

        $tester = $this->executeCommand('exponential:database:adopt', ['--apply' => true, '--backup-exists' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Nothing to do', $tester->getDisplay());
        self::assertSame($rows, $this->database->countRows());
    }

    /**
     * A column that is too short is only widened on request, and keeps its values.
     */
    #[Depends('testSecondRunHasNothingToDo')]
    public function testShortColumnIsWidenedOnRequest(): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        $column = 'ezcontentclass_attribute.data_text1';
        $set = 'UPDATE ezcontentclass_attribute SET data_text1 = ? WHERE identifier = ? AND contentclass_id = 1';
        $this->connection->executeStatement($set, ['kept', 'name']);
        $before = $this->getTextColumn();

        $display = $this->executeCommand('exponential:database:adopt', [])->getDisplay();
        if ($isSqlite || $before->getLength() === 255) {
            self::assertStringNotContainsString($column, $display);
            self::assertStringNotContainsString(
                'ALTER TABLE',
                $this->executeCommand('exponential:database:adopt', ['--widen-columns' => true])->getDisplay()
            );

            return;
        }
        self::assertStringContainsString($column, $display);
        self::assertStringContainsString('--widen-columns', $display);

        $display = $this->executeCommand('exponential:database:adopt', ['--widen-columns' => true])->getDisplay();
        self::assertSame(1, substr_count($display, 'ALTER TABLE'), $display);
        self::assertSame(50, $this->getTextColumn()->getLength());

        $arguments = ['--widen-columns' => true, '--apply' => true];
        self::assertSame(
            Command::INVALID,
            $this->executeCommand('exponential:database:adopt', $arguments)->getStatusCode()
        );
        $tester = $this->executeCommand('exponential:database:adopt', $arguments + ['--backup-exists' => true]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $after = $this->getTextColumn();
        self::assertSame(255, $after->getLength());
        self::assertSame(
            [$before->getNotnull(), $before->getDefault(), $before->getCollation()],
            [$after->getNotnull(), $after->getDefault(), $after->getCollation()]
        );
        self::assertSame('kept', $this->connection->fetchOne(
            'SELECT data_text1 FROM ezcontentclass_attribute WHERE identifier = ? AND contentclass_id = 1 AND version = 0',
            ['name']
        ));
        $this->connection->executeStatement($set, [str_repeat('x', 255), 'name']);
        $this->connection->executeStatement($set, ['', 'name']);

        $display = $this->executeCommand('exponential:database:adopt', $arguments + ['--backup-exists' => true])->getDisplay();
        self::assertStringContainsString('Nothing to do', $display);
        self::assertStringNotContainsString($column, $display);
    }

    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testTheClusterTableHasNumbersForDefaults(): void
    {
        $table = $this->connection->createSchemaManager()->introspectTableByUnquotedName('ibexa_dfs_file');

        self::assertSame('0', $table->getColumn('expired')->getDefault());
        self::assertSame('0', $table->getColumn('status')->getDefault());
    }

    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testMigrationsRunAfterwards(): void
    {
        $tester = $this->executeCommand('ibexa:doctrine:migrations:migrate', []);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $tester = $this->executeCommand('exponential:database:adopt', []);
        self::assertStringContainsString('Nothing to do', $tester->getDisplay());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function executeCommand(
        string $name,
        array $input
    ): CommandTester {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find($name));
        $tester->execute($input, ['interactive' => false]);

        return $tester;
    }

    private static function getConnection(): Connection
    {
        $connection = self::getContainer()->get('ibexa.persistence.connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    /**
     * @param non-empty-string $table
     */
    private function hasColumn(
        string $table,
        string $column
    ): bool {
        return $this->connection->createSchemaManager()->introspectTableByUnquotedName($table)->hasColumn($column);
    }

    private function getTextColumn(): Column
    {
        foreach ($this->connection->createSchemaManager()->introspectTable('ezcontentclass_attribute')->getColumns() as $column) {
            if (strtolower($column->getObjectName()->getIdentifier()->getValue()) === 'data_text1') {
                return $column;
            }
        }
        self::fail('The column is missing');
    }

}
