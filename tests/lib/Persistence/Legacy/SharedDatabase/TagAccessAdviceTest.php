<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\Core\Command\ShowExponentialSettingsCommand;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\TagAccessAdvice;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(TagAccessAdvice::class)]
final class TagAccessAdviceTest extends TestCase
{
    private const int ANONYMOUS_USER = 10;

    /** @var Connection */
    private $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'CREATE TABLE ezsite_data (name VARCHAR(60), value TEXT)',
            'CREATE TABLE ezrole (id INTEGER, name VARCHAR(255), version INTEGER)',
            'CREATE TABLE ezpolicy (id INTEGER PRIMARY KEY, role_id INTEGER, module_name VARCHAR(255), function_name VARCHAR(255))',
            'CREATE TABLE ezuser_role (contentobject_id INTEGER, role_id INTEGER)',
            'CREATE TABLE ezcontentobject_tree (node_id INTEGER, contentobject_id INTEGER, path_string VARCHAR(255))',
            "INSERT INTO ezsite_data VALUES ('ezpublish-version', '6.0')",
            "INSERT INTO ezcontentobject_tree VALUES (5, 4, '/1/5/'), (44, 42, '/1/5/44/'), (45, 10, '/1/5/44/45/')",
            "INSERT INTO ezrole VALUES (1, 'Anonymous', 0), (2, 'Administrator', 0), (3, 'Anonymous', 1)",
            'INSERT INTO ezuser_role VALUES (42, 1), (12, 2)',
        ] as $statement) {
            $this->connection->executeStatement($statement);
        }
        $this->addPolicy(1, 'tags', 'view');
        $this->addPolicy(1, 'content', '*');
        $this->addPolicy(2, '*', '*');
        // A role that is being edited is stored as a copy of its own
        $this->addPolicy(3, 'tags', 'read');
    }

    public function testNoAdviceWithoutTags(): void
    {
        self::assertSame([], $this->getAdvice());
    }

    public function testAdviceNamesRoleAndPolicy(): void
    {
        $this->createTags();

        $advice = implode("\n", $this->getAdvice());
        self::assertStringContainsString('(Anonymous)', $advice);
        self::assertStringContainsString('module "tags" with the function "read"', $advice);
        self::assertStringContainsString('"Roles and policies"', $advice);
    }

    #[DataProvider('providerForPolicies')]
    public function testNoAdviceWhenTagsMayBeRead(
        string $module,
        string $function
    ): void {
        $this->createTags();
        $this->addPolicy(1, $module, $function);

        self::assertSame([], $this->getAdvice());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerForPolicies(): iterable
    {
        yield 'the policy' => ['tags', 'read'];
        yield 'all functions' => ['tags', '*'];
        yield 'all modules' => ['*', '*'];
    }

    public function testRoleOfTheUserItselfCounts(): void
    {
        $this->createTags();
        $this->connection->executeStatement("INSERT INTO ezrole VALUES (4, 'Topics', 0)");
        $this->connection->executeStatement('INSERT INTO ezuser_role VALUES (10, 4)');
        self::assertStringContainsString('(Anonymous, Topics)', $this->getAdvice()[0]);

        $this->addPolicy(4, 'tags', 'read');
        self::assertSame([], $this->getAdvice());
    }

    public function testNoAdviceForADatabaseOfThePlatform(): void
    {
        $this->createTags();
        $this->connection->executeStatement("INSERT INTO ezsite_data VALUES ('ibexa-release', '4.6')");

        self::assertSame([], $this->getAdvice());
    }

    public function testCommandShowsTheAdvice(): void
    {
        $this->createTags();
        $tester = new CommandTester(new ShowExponentialSettingsCommand(null, [], $this->connection, self::ANONYMOUS_USER));
        $tester->execute([]);

        self::assertStringContainsString('This command never changes roles.', preg_replace('/\s+!?\s*/', ' ', $tester->getDisplay()) ?? '');
    }

    /**
     * @return string[]
     */
    private function getAdvice(): array
    {
        return TagAccessAdvice::get($this->connection, self::ANONYMOUS_USER);
    }

    private function createTags(): void
    {
        $this->connection->executeStatement('CREATE TABLE eztags (id INTEGER)');
    }

    private function addPolicy(
        int $roleId,
        string $module,
        string $function
    ): void {
        $this->connection->insert('ezpolicy', ['role_id' => $roleId, 'module_name' => $module, 'function_name' => $function]);
    }
}
