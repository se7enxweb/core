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
     * Their language_id is always 0.
     */
    public function testLanguagesWithoutABitAreToldApart(): void
    {
        $connection = $this->createDatabase([[1, 1, 1, 0, 'gsw-CH'], [2, 1, 1, 0, 'nds-DE'], [3, 1, 1, 0, 'gsw-CH']]);
        $tester = new CommandTester(new VirtualFieldDuplicateFixCommand($connection));

        self::assertSame(0, $tester->execute([], ['interactive' => false]));
        self::assertStringContainsString('Found 1 of affected attributes', $tester->getDisplay());
        self::assertEquals([1, 2], $connection->fetchFirstColumn('SELECT id FROM ezcontentobject_attribute ORDER BY id'));
    }

    /**
     * Field 2 is a duplicate in version 2, and the only one in versions 1 and 3.
     */
    public function testTheSameFieldInAnotherVersionStays(): void
    {
        $connection = $this->createDatabase([[2, 1, 1], [1, 1, 2], [2, 1, 2], [2, 1, 3]]);
        $tester = new CommandTester(new VirtualFieldDuplicateFixCommand($connection));

        self::assertSame(0, $tester->execute([], ['interactive' => false]));
        self::assertStringContainsString('Removed total of 1 duplicate database rows', $tester->getDisplay());
        self::assertEquals(
            [[2, 1], [1, 2], [2, 3]],
            $connection->fetchAllNumeric('SELECT id, version FROM ezcontentobject_attribute ORDER BY version, id')
        );
    }

    /**
     * @param array<array{0: int, 1: int, 2?: int, 3?: int, 4?: string}> $rows id, content id, version, language id and
     *        language code
     */
    private function createDatabase(array $rows): Connection
    {
        $connection = DriverManager::getConnection(['url' => 'sqlite:///:memory:']);
        $connection->executeStatement(
            'CREATE TABLE ezcontentobject_attribute (id INTEGER, version INTEGER, contentclassattribute_id INTEGER, '
            . 'contentobject_id INTEGER, language_id INTEGER, language_code TEXT)'
        );
        foreach ($rows as $row) {
            [$id, $contentId, $version, $languageId, $languageCode] = $row + [2 => 1, 3 => 2, 4 => 'eng-US'];
            $connection->insert('ezcontentobject_attribute', [
                'id' => $id,
                'version' => $version,
                'contentclassattribute_id' => 4,
                'contentobject_id' => $contentId,
                'language_id' => $languageId,
                'language_code' => $languageCode,
            ]);
        }

        return $connection;
    }
}
