<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Database;

use Doctrine\DBAL\Connection;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckPurpose;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckResult;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckStatus;
use Ibexa\Bundle\RepositoryInstaller\Database\MySqlCheck;
use Ibexa\Bundle\RepositoryInstaller\Database\SupportLevel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(MySqlCheck::class)]
final class MySqlCheckTest extends TestCase
{
    private const string EVERY_RIGHT = 'SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, REFERENCES, INDEX, ALTER';

    /**
     * @param list<string> $grants
     */
    #[DataProvider('provideGrants')]
    public function testRights(
        array $grants,
        CheckStatus $forInstallation,
        CheckStatus $forUse
    ): void {
        self::assertSame($forInstallation, $this->check($grants, CheckPurpose::Installation)['rights']->status);
        self::assertSame($forUse, $this->check($grants, CheckPurpose::Use)['rights']->status);
    }

    /**
     * @return iterable<string, array{list<string>, CheckStatus, CheckStatus}>
     */
    public static function provideGrants(): iterable
    {
        $usage = 'GRANT USAGE ON *.* TO `site`@`%`';
        yield 'all' => [['GRANT ALL PRIVILEGES ON *.* TO `root`@`%` WITH GRANT OPTION'], CheckStatus::Ok, CheckStatus::Ok];
        yield 'all on the database' => [[$usage, 'GRANT ALL PRIVILEGES ON `my_site`.* TO `site`@`%`'], CheckStatus::Ok, CheckStatus::Ok];
        yield 'one by one' => [[$usage, 'GRANT ' . self::EVERY_RIGHT . ' ON `my\_site`.* TO `site`@`%`'], CheckStatus::Ok, CheckStatus::Ok];
        yield 'pattern' => [[$usage, 'GRANT ALL PRIVILEGES ON `my%`.* TO `site`@`%`'], CheckStatus::Ok, CheckStatus::Ok];
        yield 'another database' => [[$usage, 'GRANT ALL PRIVILEGES ON `other`.* TO `site`@`%`'], CheckStatus::Error, CheckStatus::Error];
        yield 'escaped character' => [['GRANT ALL PRIVILEGES ON `m\_\_site`.* TO `site`@`%`'], CheckStatus::Error, CheckStatus::Error];
        yield 'only content' => [
            [$usage, 'GRANT SELECT, INSERT, UPDATE, DELETE ON `my_site`.* TO `site`@`%`'],
            CheckStatus::Error,
            CheckStatus::Warning,
        ];
        yield 'only reading' => [[$usage, 'GRANT SELECT ON `my_site`.* TO `site`@`%`'], CheckStatus::Error, CheckStatus::Error];
        yield 'one table' => [['GRANT ALL PRIVILEGES ON `my_site`.`news` TO `site`@`%`'], CheckStatus::Error, CheckStatus::Error];
        yield 'role' => [[$usage, 'GRANT `editors`@`%` TO `site`@`%`'], CheckStatus::Warning, CheckStatus::Warning];
    }

    public function testNothingOfTheGrantsIsShown(): void
    {
        $results = $this->check(
            ["GRANT USAGE ON *.* TO `site`@`%` IDENTIFIED BY PASSWORD '*ABCDEF'"],
            CheckPurpose::Installation
        );

        self::assertStringNotContainsString('ABCDEF', $results['rights']->message . $results['rights']->remedy);
    }

    public function testReplica(): void
    {
        $grant = 'GRANT %s ON *.* TO `site`@`%%`';
        $variables = ['read_only' => 'ON'];

        self::assertSame(
            CheckStatus::Error,
            $this->check([sprintf($grant, self::EVERY_RIGHT)], CheckPurpose::Use, $variables)['read only']->status
        );
        self::assertSame(
            CheckStatus::Warning,
            $this->check([sprintf($grant, 'ALL PRIVILEGES')], CheckPurpose::Use, $variables)['read only']->status
        );
        self::assertSame(
            CheckStatus::Error,
            $this->check(
                [sprintf($grant, 'ALL PRIVILEGES')],
                CheckPurpose::Use,
                $variables + ['super_read_only' => 'ON']
            )['read only']->status
        );
    }

    public function testStorageEngine(): void
    {
        $variables = ['default_storage_engine' => 'MyISAM'];
        $grants = ['GRANT ALL PRIVILEGES ON *.* TO `root`@`%`'];

        self::assertSame(
            CheckStatus::Error,
            $this->check($grants, CheckPurpose::Installation, $variables)['transactions']->status
        );
        self::assertSame(CheckStatus::Ok, $this->check($grants, CheckPurpose::Use, $variables)['transactions']->status);

        $result = $this->check($grants, CheckPurpose::Use, [], ['old_table'])['transactions'];
        self::assertSame(CheckStatus::Warning, $result->status);
        self::assertSame(['old_table'], $result->details);
    }

    #[DataProvider('provideVersions')]
    public function testProduct(
        string $version,
        string $comment,
        string $product,
        string $number,
        SupportLevel $level
    ): void {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchNumeric')->willReturnOnConsecutiveCalls([$version, $comment], false);

        $database = (new MySqlCheck())->describe($connection);

        self::assertSame([$product, $number, $level], [$database->product, $database->version, $database->level]);
    }

    /**
     * @return iterable<array{string, string, string, string, SupportLevel}>
     */
    public static function provideVersions(): iterable
    {
        yield ['8.4.3', 'MySQL Community Server - GPL', 'MySQL', '8.4.3', SupportLevel::Supported];
        yield ['11.4.4-MariaDB-ubu2404', 'mariadb.org binary distribution', 'MariaDB', '11.4.4', SupportLevel::Supported];
        yield ['8.0.36-28', 'Percona Server (GPL), Release 28', 'Percona Server', '8.0.36', SupportLevel::Untested];
        yield ['8.0.35-27.1', 'Percona XtraDB Cluster (GPL)', 'Percona XtraDB Cluster', '8.0.35', SupportLevel::Untested];
        yield ['8.0.11-TiDB-v8.5.0', 'TiDB Server (Apache License 2.0)', 'TiDB', '8.0.11', SupportLevel::Untested];
    }

    /**
     * @param list<string> $grants
     * @param array<string, string> $variables
     * @param list<string> $tables of another storage engine
     *
     * @return array<string, CheckResult> by name
     */
    private function check(
        array $grants,
        CheckPurpose $purpose,
        array $variables = [],
        array $tables = []
    ): array {
        $variables += ['default_storage_engine' => 'InnoDB'];
        $connection = $this->createMock(Connection::class);
        $connection->method('quote')->willReturnArgument(0);
        $connection->method('fetchOne')->willReturn('my_site');
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static fn (string $sql): array => $sql === 'SHOW GRANTS' ? $grants : $tables
        );
        $connection->method('fetchNumeric')->willReturnCallback(
            static function (string $sql) use ($variables): array | false {
                $name = substr($sql, strlen('SHOW VARIABLES LIKE '));

                return isset($variables[$name]) ? [$name, $variables[$name]] : false;
            }
        );

        $results = [];
        foreach ((new MySqlCheck())->checkRights($connection, $purpose) as $result) {
            $results[$result->name] = $result;
        }

        return $results;
    }
}
