<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Command;

use Ibexa\Bundle\RepositoryInstaller\Command\CheckDatabaseCommand;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckPurpose;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckResult;
use Ibexa\Bundle\RepositoryInstaller\Database\DatabaseCheck;
use Ibexa\Bundle\RepositoryInstaller\Database\DatabaseDescription;
use Ibexa\Bundle\RepositoryInstaller\Database\DatabaseReadiness;
use Ibexa\Bundle\RepositoryInstaller\Database\SupportLevel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(CheckDatabaseCommand::class)]
final class CheckDatabaseCommandTest extends TestCase
{
    private const array TABLES = ['t1', 't2', 't3', 't4', 't5', 't6'];

    public function testWarningsAreASuccess(): void
    {
        $tester = $this->runCheck([CheckResult::warning('level', 'Not tested.', 'Try a copy.')]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Try a copy.', $tester->getDisplay());
        self::assertStringContainsString('Warnings: 1', $tester->getDisplay());
    }

    public function testErrorsAreAFailure(): void
    {
        $result = CheckResult::error('schema', '6 tables are missing.', null, self::TABLES);

        $tester = $this->runCheck([$result]);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('and 1 more', $tester->getDisplay());
        self::assertStringNotContainsString('t6', $tester->getDisplay());

        $tester = $this->runCheck([$result], [], OutputInterface::VERBOSITY_VERBOSE);
        self::assertStringContainsString('t6', $tester->getDisplay());
    }

    public function testJson(): void
    {
        $tester = $this->runCheck([CheckResult::ok('schema', 'Complete.', self::TABLES)], ['--format' => 'json']);

        self::assertSame(
            [
                'ready' => true,
                'database' => ['product' => 'MariaDB', 'version' => '11.4', 'level' => 'supported'],
                'checks' => [[
                    'name' => 'schema',
                    'status' => 'ok',
                    'message' => 'Complete.',
                    'remedy' => null,
                    'details' => self::TABLES,
                ]],
            ],
            json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function testUnknownFormat(): void
    {
        self::assertSame(Command::INVALID, $this->runCheck([], ['--format' => 'xml'])->getStatusCode());
    }

    public function testPurpose(): void
    {
        $this->runCheck([], [], OutputInterface::VERBOSITY_NORMAL, CheckPurpose::Use);
        $this->runCheck([], ['--for-installation' => true], OutputInterface::VERBOSITY_NORMAL, CheckPurpose::Installation);
    }

    /**
     * @param list<CheckResult> $results
     * @param array<string, mixed> $input
     */
    private function runCheck(
        array $results,
        array $input = [],
        int $verbosity = OutputInterface::VERBOSITY_NORMAL,
        ?CheckPurpose $purpose = null
    ): CommandTester {
        $check = $this->createMock(DatabaseCheck::class);
        $check->method('supports')->willReturn(true);
        $check->method('getDatabase')->willReturn(new DatabaseDescription('MariaDB', '11.4', SupportLevel::Supported));
        $check->expects($purpose === null ? $this->any() : $this->once())
            ->method('check')
            ->with($purpose ?? $this->anything())
            ->willReturn($results);

        $tester = new CommandTester(new CheckDatabaseCommand(new DatabaseReadiness([$check])));
        $tester->execute($input, ['verbosity' => $verbosity]);

        return $tester;
    }
}
