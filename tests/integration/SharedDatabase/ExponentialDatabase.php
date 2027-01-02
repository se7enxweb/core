<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\DoctrineSchema\MongoDb\Connection as MongoDbConnection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\Tests\Integration\Core\StoredRows;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Creates the database of a new Exponential 6 installation from the files the Exponential kernel ships.
 */
final class ExponentialDatabase
{
    private const array FILES = [
        'sqlite' => ['sqlite/schema.sql', 'sqlite/cleandata.sql'],
        'mysql' => ['mysql/kernel_schema.sql', 'common/cleandata.sql'],
        // common/cleandata.sql has the backslash escapes of MySQL, the file for SQLite is standard SQL
        'postgresql' => ['postgresql/kernel_schema.sql', 'sqlite/cleandata.sql', 'postgresql/setval.sql'],
        'sqlserver' => ['sqlserver/kernel_schema.sql', 'sqlite/cleandata.sql'],
    ];

    /** Tables by the statement that changes them. */
    private const array COLLATIONS = [
        'mysql' => [
            'ALTER TABLE %s CONVERT TO CHARACTER SET latin1 COLLATE latin1_swedish_ci' => ['ezsection', 'ezcobj_state'],
            'ALTER TABLE %s CONVERT TO CHARACTER SET latin1 COLLATE latin1_german1_ci' => ['ezcobj_state_group'],
            'ALTER TABLE %s CONVERT TO CHARACTER SET utf8 COLLATE utf8_general_ci' => ['ezrole', 'ezpolicy_limitation'],
            'ALTER TABLE %s CONVERT TO CHARACTER SET utf8 COLLATE utf8_unicode_ci' => ['ezcobj_state_language'],
            'ALTER TABLE %s CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' => ['ezcontentobject_tree'],
            'ALTER TABLE %s CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_bin' => ['ezcontent_language', 'ezpolicy'],
        ],
        'postgresql' => [
            'ALTER TABLE %s ALTER COLUMN name TYPE VARCHAR(255) COLLATE "C"' => ['ezsection'],
            'ALTER TABLE %s ALTER COLUMN name TYPE VARCHAR(255) COLLATE "POSIX"' => ['ezrole'],
        ],
    ];

    private Connection $connection;

    private string $directory;

    private string $sqlDirectory;

    public function __construct(
        Connection $connection,
        string $exponentialDirectory
    ) {
        $this->connection = $connection;
        $this->directory = $exponentialDirectory;
        $this->sqlDirectory = $exponentialDirectory . '/kernel/sql/';
    }

    public function create(): void
    {
        $this->checkServer();
        $this->drop();
        if ($this->getEngine() === 'mongodb') {
            (new ExponentialProcess($this->connection, $this->directory))->run(['install']);

            return;
        }
        foreach (self::FILES[$this->getEngine()] as $file) {
            $sql = file_get_contents($this->sqlDirectory . $file);
            if ($sql === false) {
                throw new RuntimeException("Cannot read $this->sqlDirectory$file");
            }
            $numberedTables = $this->getEngine() === 'sqlserver' ? $this->getNumberedTables() : [];
            foreach ($this->split($sql) as $statement) {
                if (preg_match('/^INSERT INTO (\w+)/', $statement, $matches) === 1 && in_array($matches[1], $numberedTables, true)) {
                    // SQL Server takes an id of ours only after this
                    $statement = "SET IDENTITY_INSERT $matches[1] ON; $statement; SET IDENTITY_INSERT $matches[1] OFF";
                }
                $this->connection->executeStatement($statement);
            }
        }
        if ($this->getEngine() === 'postgresql') {
            $this->setSequencesOfObjectStates();
        }
    }

    /**
     * Makes the platform ready to use the database too, with the command for it.
     */
    public function adopt(KernelInterface $kernel): void
    {
        $application = new Application($kernel);
        if ($this->getEngine() !== 'mongodb') {
            $tester = new CommandTester($application->find('exponential:database:adopt'));
            $tester->execute(['--apply' => true, '--backup-exists' => true], ['interactive' => false]);
            self::checkSuccess($tester);

            return;
        }

        // The installer asks for the directory "public" of a project
        // A listener adds the option when the console starts
        $application->getDefinition()->addOption(new InputOption('siteaccess', null, InputOption::VALUE_OPTIONAL));
        $tester = new CommandTester($application->find('exponential:install'));
        $directory = (string)getcwd();
        $project = sys_get_temp_dir() . '/' . uniqid('shared-database-project', true);
        (new Filesystem())->mkdir($project . '/public');
        chdir($project);
        try {
            $tester->execute(['type' => 'exponential-oss', '--skip-indexing' => true], ['interactive' => false]);
        } finally {
            chdir($directory);
            (new Filesystem())->remove($project);
        }
        self::checkSuccess($tester);
    }

    private static function checkSuccess(CommandTester $tester): void
    {
        if ($tester->getStatusCode() !== 0) {
            throw new RuntimeException($tester->getDisplay());
        }
    }

    /**
     * Rows with ids of their own leave the sequences of PostgreSQL behind. The next row would get an id that is taken.
     *
     * @param array<string, list<array<string, int|float|string|null>>> $tables rows by table, both with the names of
     *        Exponential
     * @param StoredRows|null $storedRows writes the rows on MongoDB
     */
    public function insert(
        array $tables,
        ?StoredRows $storedRows = null
    ): void {
        if ($this->getEngine() === 'mongodb') {
            if ($storedRows === null) {
                throw new RuntimeException('MongoDB needs the stored rows');
            }
            $this->insertDocuments($tables, $storedRows);

            return;
        }
        foreach ($tables as $table => $rows) {
            foreach ($rows as $row) {
                $this->connection->insert($table, $row);
            }
            if ($this->getEngine() !== 'postgresql' || !isset($rows[0]['id'])) {
                continue;
            }
            $sequence = $table . '_id_seq';
            if ($this->connection->fetchOne("SELECT 1 FROM pg_class WHERE relkind = 'S' AND relname = ?", [$sequence])) {
                $this->connection->executeStatement("SELECT setval('$sequence', (SELECT MAX(id) FROM $table))");
            }
        }
    }

    /**
     * @param array<string, list<array<string, int|float|string|null>>> $tables
     */
    private function insertDocuments(
        array $tables,
        StoredRows $storedRows
    ): void {
        $names = new ExponentialNames();
        foreach ($tables as $storedTable => $rows) {
            $table = $names->getPlatformTable($storedTable);
            foreach ($rows as $row) {
                $platformRow = [];
                foreach ($row as $column => $value) {
                    $platformRow[$names->getPlatformColumn($table, $column)] = $value;
                }
                $storedRows->insert($table, $platformRow);
            }
        }
    }

    /**
     * The files of Exponential insert object states with their ids and leave these two sequences at the start.
     */
    private function setSequencesOfObjectStates(): void
    {
        foreach (['ezcobj_state', 'ezcobj_state_group'] as $table) {
            $this->connection->executeStatement(
                "SELECT setval('{$table}_id_seq', (SELECT MAX(id) FROM $table))"
            );
        }
    }

    /**
     * @return list<string>
     */
    private function getNumberedTables(): array
    {
        return array_values(array_map(
            'strval',
            $this->connection->fetchFirstColumn('SELECT OBJECT_NAME(object_id) FROM sys.identity_columns')
        ));
    }

    /**
     * Gives the tables different character sets and collations, as in databases that were upgraded over the years.
     */
    public function mixCollations(): void
    {
        foreach (self::COLLATIONS[$this->getEngine()] ?? [] as $statement => $tables) {
            foreach ($tables as $table) {
                $this->connection->executeStatement(sprintf($statement, $table));
            }
        }
    }

    /**
     * The sequences of Exponential belong to no table on PostgreSQL. Left behind, they take the names that the
     * sequences of the next test suite should get.
     */
    public function drop(): void
    {
        switch ($this->getEngine()) {
            case 'mongodb':
                $this->getMongoDb()?->runOutsideTransaction(['dropDatabase' => 1]);

                return;
            case 'postgresql':
                $this->connection->executeStatement('DROP SCHEMA public CASCADE');
                $this->connection->executeStatement('CREATE SCHEMA public');

                return;
            case 'mysql':
                $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
                break;
            case 'sqlserver':
                break;
            default:
                $this->connection->executeStatement('PRAGMA foreign_keys = OFF');
                $this->connection->executeStatement('PRAGMA synchronous = OFF');
        }

        foreach ($this->getTableNames() as $table) {
            // SQLite drops the tables of a full-text index with the index
            $this->connection->executeStatement('DROP TABLE IF EXISTS ' . $table);
        }
        if ($this->getEngine() === 'mysql') {
            $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * @return array<string, int> the number of rows by table
     */
    public function countRows(): array
    {
        $rows = [];
        foreach ($this->getTableNames() as $table) {
            $rows[$table] = (int)$this->connection->fetchOne('SELECT COUNT(*) FROM ' . $table);
        }
        ksort($rows);

        return $rows;
    }

    /**
     * A job that tests another database than its name says would be green and prove nothing.
     */
    private function checkServer(): void
    {
        $expected = (string)getenv('EXPECTED_DATABASE');
        if ($expected === '') {
            if ((string)getenv('CI') === '') {
                return;
            }
            throw new RuntimeException('Set EXPECTED_DATABASE to the database of the job, for example "MariaDB 11.4".');
        }

        $server = $this->getServer();
        if (!str_starts_with($server . '.', $expected . '.') && !str_starts_with($server, $expected . ' ')) {
            throw new RuntimeException("The job is for $expected, and the connection leads to $server.");
        }
        fwrite(STDERR, "The connection leads to $server.\n");
    }

    /**
     * What the server itself answers, not what the address of the connection says.
     */
    private function getServer(): string
    {
        if ($this->getEngine() === 'mongodb') {
            return 'MongoDB ' . $this->getMongoDb()?->getServerVersion();
        }

        $version = (string)$this->connection->fetchOne(match ($this->getEngine()) {
            'sqlite' => 'SELECT sqlite_version()',
            'postgresql' => 'SHOW server_version',
            'sqlserver' => "SELECT REPLACE(@@VERSION, 'Microsoft SQL Server ', '')",
            default => 'SELECT VERSION()',
        });
        $name = match ($this->getEngine()) {
            'sqlite' => 'SQLite',
            'postgresql' => 'PostgreSQL',
            'sqlserver' => 'SQL_Server',
            'mysql' => str_contains($version, 'MariaDB') ? 'MariaDB' : 'MySQL',
            default => $this->getEngine(),
        };

        return $name . ' ' . (preg_match('/^\d+(\.\d+)*/', $version, $matches) === 1 ? $matches[0] : $version);
    }

    /**
     * @return MongoDbConnection|null null when the database is an SQL one
     */
    public function getMongoDb(): ?MongoDbConnection
    {
        $url = MongoDbDriver::getUrl($this->connection);

        return $url === null ? null : new MongoDbConnection(ConnectionSettings::fromUrl($url));
    }

    private function getEngine(): string
    {
        return MongoDbDriver::getUrl($this->connection) !== null
            ? 'mongodb'
            : DatabaseCapabilitiesResolver::resolve($this->connection->getDatabasePlatform())->getName()->value;
    }

    /**
     * @return list<string> the names of the platform, as the connection translates them
     */
    private function getTableNames(): array
    {
        return array_values(array_map(
            static fn (OptionallyQualifiedName $name): string => $name->getUnqualifiedName()->getValue(),
            $this->connection->createSchemaManager()->introspectTableNames()
        ));
    }

    /**
     * @return list<string>
     */
    private function split(string $sql): array
    {
        $sql = (string)preg_replace('/^--.*$/m', '', $sql);
        $string = $this->getEngine() === 'mysql' ? "'(?:[^'\\\\]++|\\\\.|'')*+'" : "'(?:[^']++|'')*+'";
        if (preg_match_all("/(?:[^;']++|$string)++/s", $sql, $matches) === false) {
            throw new RuntimeException('Cannot split the SQL file into statements');
        }

        return array_values(array_filter(array_map('trim', $matches[0])));
    }
}
