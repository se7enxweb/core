<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository;

use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Ibexa\Core\Base\Exceptions\DatabaseException;
use Ibexa\Core\Persistence\Legacy\Content\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A character that takes four bytes in UTF-8 is stored and read back on every database.
 */
final class FourByteCharactersTest extends RepositoryTestCase
{
    #[DataProvider('provideNames')]
    public function testAContentItemKeepsItsName(string $name): void
    {
        $contentId = $this->createFolder(['eng-GB' => $name])->getId();

        $content = $this->getIbexaTestCore()->getContentService()->loadContent($contentId);
        self::assertSame($name, $content->getName('eng-GB'));
        self::assertSame($name, (string)$content->getFieldValue('name', 'eng-GB'));

        // the values as the database returns them, without a cache in between
        $rows = $this->getStoredRows();
        self::assertSame(
            [$name],
            array_column($rows->find(Gateway::CONTENT_NAME_TABLE, ['contentobject_id' => $contentId]), 'name')
        );
        self::assertContains(
            $name,
            array_column($rows->find(Gateway::CONTENT_FIELD_TABLE, ['contentobject_id' => $contentId]), 'data_text')
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideNames(): iterable
    {
        yield 'short' => ["\u{1F600} \u{1D11E} \u{20BB7} \u{E4}"];
        yield '508 bytes in 127 characters' => [str_repeat("\u{1F600}", 127)];
    }

    /**
     * 150 characters are the longest name the platform gives a content item. The column takes 255 characters, and SQL Server
     * counts one of four bytes as two. It has to refuse the name as a whole, and not to cut it.
     */
    public function testTheLongestNameIsKeptOrRefusedAsAWhole(): void
    {
        $name = str_repeat("\u{1F600}", 150);
        if (!$this->isSqlServer()) {
            $this->testAContentItemKeepsItsName($name);

            return;
        }

        $before = $this->readContentTables();
        $refusal = null;
        try {
            $this->createFolder(['eng-GB' => $name]);
        } catch (\Exception $e) {
            $refusal = $e;
        }
        self::assertInstanceOf(DatabaseException::class, $refusal, 'The name is refused by the database');
        self::assertStringContainsString('would be truncated', (string)$refusal->getPrevious()?->getMessage());
        self::assertSame($before, $this->readContentTables(), 'Nothing is left of the refused content item');
    }

    private function isSqlServer(): bool
    {
        $connection = $this->getRawDatabaseConnection();

        // On MongoDB there is no SQL platform to ask for
        return MongoDbDriver::getUrl($connection) === null
            && $connection->getDatabasePlatform() instanceof SQLServerPlatform;
    }

    /**
     * @return array<string, list<string>> table => its rows
     */
    private function readContentTables(): array
    {
        $contents = [];
        foreach ([
            Gateway::CONTENT_ITEM_TABLE,
            Gateway::CONTENT_VERSION_TABLE,
            Gateway::CONTENT_FIELD_TABLE,
            Gateway::CONTENT_NAME_TABLE,
            LocationGateway::CONTENT_TREE_TABLE,
        ] as $table) {
            $rows = array_map('serialize', $this->getStoredRows()->find($table));
            sort($rows);
            $contents[$table] = $rows;
        }

        return $contents;
    }
}
