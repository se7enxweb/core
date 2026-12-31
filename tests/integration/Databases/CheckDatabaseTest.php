<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Databases;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * exponential:database:check on real servers.
 */
final class CheckDatabaseTest extends TestCase
{
    private const string USER = 'exponential_test';
    private const string PASSWORD = 'secret+/word';

    #[DataProvider('provideEngines')]
    public function testFromAMissingDatabaseToACompleteOne(string $engine): void
    {
        $database = TestDatabase::get($engine, 'missing');
        $this->useDatabase($database->url);
        if ($database->isOracle()) {
            // An administrator has to create the user
            $this->assertProblem('connection', $this->check(false));
            $this->assertProblem('connection', $this->check(true));
        } else {
            $this->assertProblem('missing database', $this->check(false));
            self::assertTrue($this->check(true)['ready']);
        }

        $database = $this->createDatabase($engine, 'check');
        $this->useDatabase($database->url);
        if (!$database->isSqlite()) {
            $this->assertProblem('schema', $this->check(false));
        }
        self::assertTrue($this->check(true)['ready']);

        $this->install();
        $report = $this->check(false);
        $isTestVersion = $database->isSqlServer() || $database->isOracle();
        self::assertSame($isTestVersion ? ['level'] : [], $this->getProblems($report), $this->describe($report));
        self::assertSame(str_replace('_', ' ', (string)strstr($engine . '-', '-', true)), $report['database']['product']);
        self::assertSame($isTestVersion ? 'test version' : 'supported', $report['database']['level']);

        $connection = $database->connect();
        $connection->executeStatement('DROP TABLE ibexa_user_preference');
        $connection->close();
        $report = $this->check(false);
        $this->assertProblem('schema', $report);
        self::assertStringContainsString('ibexa_user_preference', $this->describe($report));
    }

    /**
     * The platform must not take this for a database without the table, or it would lose languages from the 63rd on.
     */
    #[DataProvider('provideEngines')]
    public function testMissingRightToReadTheDataOfTheSite(string $engine): void
    {
        $database = $this->createDatabase($engine, 'check');
        if ($database->isSqlite() || $database->isOracle()) {
            // A user can read the whole file or nothing. On Oracle the tables belong to the user of the platform
            $this->expectNotToPerformAssertions();

            return;
        }

        $this->useDatabase($database->url);
        $this->install();
        $administrator = $database->connectAsAdministrator();
        $connection = $database->connect();
        $password = $administrator->quote(self::PASSWORD);
        $isMySql = !$database->isPostgreSql() && !$database->isSqlServer();
        $user = $isMySql ? self::USER . '@' . $administrator->quote('%') : self::USER;
        try {
            if ($database->isSqlServer()) {
                $administrator->executeStatement("CREATE LOGIN $user WITH PASSWORD = $password, CHECK_POLICY = OFF");
                $connection->executeStatement("CREATE USER $user FOR LOGIN $user");
            } else {
                $administrator->executeStatement(
                    "CREATE USER $user " . ($isMySql ? 'IDENTIFIED BY ' : 'PASSWORD ') . $password
                );
            }
            foreach ($connection->createSchemaManager()->introspectTableNames() as $name) {
                $table = $name->getUnqualifiedName()->getValue();
                if ($table !== 'ibexa_site_data') {
                    $connection->executeStatement("GRANT SELECT ON $table TO $user");
                }
            }

            $this->useDatabase($database->withUser(self::USER, self::PASSWORD));
            $this->assertProblem('right to read ibexa_site_data', $this->check(false));
        } finally {
            self::ensureKernelShutdown();
            if ($database->isPostgreSql()) {
                $connection->executeStatement('DROP OWNED BY ' . $user);
            }
            $connection->close();
            if ($database->isSqlServer()) {
                // It keeps a login that is still connected
                foreach ($administrator->fetchFirstColumn(
                    'SELECT session_id FROM sys.dm_exec_sessions WHERE login_name = ?',
                    [self::USER]
                ) as $session) {
                    $administrator->executeStatement('KILL ' . (int)$session);
                }
            }
            $administrator->executeStatement(($database->isSqlServer() ? 'DROP LOGIN ' : 'DROP USER ') . $user);
            $administrator->close();
        }
    }

    #[DataProvider('provideEngines')]
    public function testMissingRights(string $engine): void
    {
        $database = $this->createDatabase($engine, 'check');
        if ($database->isSqlite()) {
            // The rights are those of files there, and the tests may run as root
            $this->expectNotToPerformAssertions();

            return;
        }

        $this->useDatabase($database->url);
        $this->install();
        $administrator = $database->connectAsAdministrator();
        $connection = $database->connect();
        $user = $database->isPostgreSql() || $database->isSqlServer() || $database->isOracle()
            ? self::USER
            : self::USER . '@' . $administrator->quote('%');
        try {
            if ($database->isPostgreSql()) {
                $administrator->executeStatement('CREATE USER ' . $user . ' PASSWORD ' . $administrator->quote(self::PASSWORD));
                $connection->executeStatement('GRANT SELECT ON ALL TABLES IN SCHEMA public TO ' . $user);
            } elseif ($database->isSqlServer()) {
                $administrator->executeStatement(sprintf(
                    'CREATE LOGIN %s WITH PASSWORD = %s, CHECK_POLICY = OFF',
                    $user,
                    $administrator->quote(self::PASSWORD)
                ));
                $connection->executeStatement("CREATE USER $user FOR LOGIN $user");
                $connection->executeStatement("ALTER ROLE db_datareader ADD MEMBER $user");
            } elseif ($database->isOracle()) {
                // The driver would write the password in capitals otherwise
                $administrator->executeStatement(sprintf(
                    'BEGIN EXECUTE IMMEDIATE \'CREATE USER %s IDENTIFIED BY "%s"\'; END;',
                    $user,
                    self::PASSWORD
                ));
                $administrator->executeStatement("GRANT CREATE SESSION TO $user");
            } else {
                $administrator->executeStatement("CREATE USER $user IDENTIFIED BY " . $administrator->quote(self::PASSWORD));
                $administrator->executeStatement("GRANT SELECT ON `$database->name`.* TO $user");
            }

            $this->useDatabase($database->withUser(self::USER, self::PASSWORD));
            $this->assertProblem(
                $database->isPostgreSql() || $database->isSqlServer() ? 'rights on tables' : 'rights',
                $this->check(false)
            );
            $this->assertProblem('rights', $this->check(true));

            $this->useDatabase($database->withUser(self::USER, 'wrong' . self::PASSWORD));
            $report = $this->check(false);
            $this->assertProblem('connection', $report);
            self::assertStringNotContainsString(self::PASSWORD, $this->describe($report));
        } finally {
            self::ensureKernelShutdown();
            if ($database->isPostgreSql()) {
                $connection->executeStatement('DROP OWNED BY ' . $user);
            }
            $connection->close();
            if ($database->isSqlServer()) {
                // It keeps a login that is still connected
                foreach ($administrator->fetchFirstColumn(
                    'SELECT session_id FROM sys.dm_exec_sessions WHERE login_name = ?',
                    [self::USER]
                ) as $session) {
                    $administrator->executeStatement('KILL ' . (int)$session);
                }
            }
            if ($database->isOracle()) {
                TestDatabase::dropOracleUser($administrator, $user);
            } else {
                $administrator->executeStatement(($database->isSqlServer() ? 'DROP LOGIN ' : 'DROP USER ') . $user);
            }
            $administrator->close();
        }
    }

    #[DataProvider('provideEngines')]
    public function testOldCharacterSet(string $engine): void
    {
        $database = $this->createDatabase($engine, 'check');
        if ($database->isSqlite() || $database->isPostgreSql() || $database->isSqlServer() || $database->isOracle()) {
            $this->expectNotToPerformAssertions();

            return;
        }

        $this->useDatabase($database->url);
        $this->install();
        $connection = $database->connect();
        $connection->executeStatement('ALTER TABLE ibexa_section CONVERT TO CHARACTER SET latin1');
        $connection->executeStatement('CREATE TABLE of_the_project (id INTEGER) ENGINE = MyISAM');
        $connection->close();

        $report = $this->check(false);

        self::assertTrue($report['ready']);
        self::assertSame(['character set of the tables', 'transactions'], $this->getProblems($report));
    }

    /**
     * @return array<string, mixed>
     */
    private function check(bool $isForInstallation): array
    {
        $tester = $this->executeCommand(
            'exponential:database:check',
            ['--format' => 'json'] + ($isForInstallation ? ['--for-installation' => true] : [])
        );
        $report = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($report['ready'] ? 0 : 1, $tester->getStatusCode());

        return $report;
    }

    /**
     * @param array<string, mixed> $report
     */
    private function assertProblem(
        string $name,
        array $report
    ): void {
        self::assertFalse($report['ready']);
        self::assertContains($name, $this->getProblems($report), $this->describe($report));
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return list<string>
     */
    private function getProblems(array $report): array
    {
        return array_values(array_unique(array_column(
            array_filter($report['checks'], static fn (array $check): bool => $check['status'] !== 'ok'),
            'name'
        )));
    }

    /**
     * @param array<string, mixed> $report
     */
    private function describe(array $report): string
    {
        return json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
