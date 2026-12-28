<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Adoption;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\RepositoryInstaller\Adoption\DatabaseContentInspector;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Bundle\RepositoryInstaller\Adoption\DatabaseContentInspector
 */
final class DatabaseContentInspectorTest extends TestCase
{
    private Connection $connection;

    private DatabaseContentInspector $inspector;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->inspector = new DatabaseContentInspector($this->connection);
    }

    public function testEmptyDatabase(): void
    {
        self::assertTrue($this->inspector->isEmpty());
        self::assertFalse($this->inspector->hasContentTable());
        self::assertSame(0, $this->inspector->countContentItems());
    }

    public function testMissingSqliteFileIsNotCreated(): void
    {
        $path = sys_get_temp_dir() . '/' . uniqid('missing', true) . '.db';
        $inspector = new DatabaseContentInspector(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path])
        );

        self::assertTrue($inspector->isEmpty());
        self::assertFileDoesNotExist($path);
    }

    /**
     * @dataProvider providerForContentTables
     */
    public function testCountsContentItemsUnderEitherTableName(
        string $table,
        bool $isRenamed
    ): void {
        $this->connection->executeStatement("CREATE TABLE $table (id INTEGER)");
        $this->connection->executeStatement("INSERT INTO $table VALUES (1), (2)");

        self::assertFalse($this->inspector->isEmpty());
        self::assertSame($isRenamed, $this->inspector->hasRenamedContentTable());
        self::assertSame(!$isRenamed, $this->inspector->hasContentTable());
        self::assertSame(2, $this->inspector->countContentItems());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public function providerForContentTables(): iterable
    {
        yield 'this version' => ['ezcontentobject', false];
        yield 'version 5.0' => ['ibexa_content', true];
    }

    /**
     * @dataProvider providerForSiteData
     *
     * @param list<string> $names
     */
    public function testTellsWhoseContentItIs(
        array $names,
        int $contentItems,
        bool $isExponential
    ): void {
        self::assertFalse($this->inspector->hasExponentialContent());

        $this->connection->executeStatement('CREATE TABLE ezcontentobject (id INTEGER)');
        for ($id = 1; $id <= $contentItems; ++$id) {
            $this->connection->insert('ezcontentobject', ['id' => $id]);
        }
        self::assertFalse($this->inspector->hasExponentialContent());

        $this->connection->executeStatement('CREATE TABLE ezsite_data (name TEXT, value TEXT)');
        foreach ($names as $name) {
            $this->connection->insert('ezsite_data', ['name' => $name, 'value' => '1']);
        }
        self::assertSame($isExponential, $this->inspector->hasExponentialContent());
    }

    /**
     * @return iterable<string, array{list<string>, int, bool}>
     */
    public function providerForSiteData(): iterable
    {
        yield 'Exponential' => [['ezpublish-release', 'ezpublish-version'], 2, true];
        yield 'Exponential without content' => [['ezpublish-release', 'ezpublish-version'], 0, false];
        yield 'platform' => [['ibexa-release'], 2, false];
        yield 'platform 3' => [['ezplatform-release'], 2, false];
        yield 'platform with the kernel of Exponential' => [['ezpublish-version', 'ibexa-release'], 2, false];
        yield 'unknown' => [[], 2, false];
    }

    public function testFindsRolesThatNeedAttention(): void
    {
        foreach ([
            'CREATE TABLE ezrole (id INTEGER, name TEXT, version INTEGER)',
            'CREATE TABLE ezpolicy (id INTEGER, role_id INTEGER, module_name TEXT, function_name TEXT)',
            'CREATE TABLE ezpolicy_limitation (id INTEGER, policy_id INTEGER, identifier TEXT)',
            "INSERT INTO ezrole VALUES (1, 'Both', 0), (2, 'State', 0), (3, 'Subtree only', 0)",
            "INSERT INTO ezpolicy VALUES (1, 1, 'content', 'read'), (2, 2, 'state', 'assign'), (3, 3, 'content', 'read')",
            "INSERT INTO ezpolicy_limitation VALUES (1, 1, 'Node'), (2, 1, 'Subtree'), (3, 2, 'Subtree'), (4, 3, 'Subtree')",
        ] as $sql) {
            $this->connection->executeStatement($sql);
        }

        self::assertSame(['Both'], $this->inspector->getRolesWithNodeAndSubtreeLimitations());
        self::assertSame(['State'], $this->inspector->getRolesWithStateAssignLocationLimitations());
    }
}
