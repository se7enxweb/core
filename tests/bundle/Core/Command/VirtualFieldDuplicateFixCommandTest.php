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
        self::assertEquals([1, 4, 5], $connection->fetchFirstColumn('SELECT id FROM ibexa_content_field ORDER BY id'));
    }

    public function testACleanDatabaseIsLeftAlone(): void
    {
        $connection = $this->createDatabase([[1, 1], [2, 2]]);
        $tester = new CommandTester(new VirtualFieldDuplicateFixCommand($connection));

        self::assertSame(0, $tester->execute([], ['interactive' => false]));
        self::assertStringContainsString('Database is clean', $tester->getDisplay());
        self::assertEquals(2, $connection->fetchOne('SELECT COUNT(*) FROM ibexa_content_field'));
    }

    /**
     * @param array<array{int, int}> $rows id and content id
     */
    private function createDatabase(array $rows): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(
            'CREATE TABLE ibexa_content_field (id INTEGER, version INTEGER, content_type_field_definition_id INTEGER, '
            . 'contentobject_id INTEGER, language_id INTEGER)'
        );
        foreach ($rows as [$id, $contentId]) {
            $connection->insert('ibexa_content_field', [
                'id' => $id,
                'version' => 1,
                'content_type_field_definition_id' => 4,
                'contentobject_id' => $contentId,
                'language_id' => 2,
            ]);
        }

        return $connection;
    }
}
