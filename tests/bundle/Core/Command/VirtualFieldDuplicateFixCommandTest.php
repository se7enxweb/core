<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\Core\Command\VirtualFieldDuplicateFixCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Runs on a real database: SQLite does not report how many rows a SELECT found.
 */
final class VirtualFieldDuplicateFixCommandTest extends TestCase
{
    public function testDuplicatesAreFoundAndRemoved(): void
    {
        $connection = $this->createDatabase([[1, 1], [2, 1], [3, 1], [4, 2], [5, 3], [6, 3]]);
        $tester = new CommandTester(new VirtualFieldDuplicateFixCommand($connection));

        self::assertSame(0, $tester->execute([], ['interactive' => false]));
        self::assertStringContainsString('Found 2 of affected attributes', $tester->getDisplay());
        self::assertStringContainsString('Removed total of 3 duplicate database rows', $tester->getDisplay());
        self::assertEquals([1, 4, 5], $connection->fetchFirstColumn('SELECT id FROM ezcontentobject_attribute ORDER BY id'));
    }

    public function testACleanDatabaseIsLeftAlone(): void
    {
        $connection = $this->createDatabase([[1, 1], [2, 2]]);
        $tester = new CommandTester(new VirtualFieldDuplicateFixCommand($connection));

        self::assertSame(0, $tester->execute([], ['interactive' => false]));
        self::assertStringContainsString('Database is clean', $tester->getDisplay());
        self::assertEquals(2, $connection->fetchOne('SELECT COUNT(*) FROM ezcontentobject_attribute'));
    }

    /**
     * @param array<array{int, int}> $rows id and content id
     */
    private function createDatabase(array $rows): Connection
    {
        $connection = DriverManager::getConnection(['url' => 'sqlite:///:memory:']);
        $connection->executeStatement(
            'CREATE TABLE ezcontentobject_attribute (id INTEGER, version INTEGER, contentclassattribute_id INTEGER, '
            . 'contentobject_id INTEGER, language_id INTEGER)'
        );
        foreach ($rows as [$id, $contentId]) {
            $connection->insert('ezcontentobject_attribute', [
                'id' => $id,
                'version' => 1,
                'contentclassattribute_id' => 4,
                'contentobject_id' => $contentId,
                'language_id' => 2,
            ]);
        }

        return $connection;
    }
}
