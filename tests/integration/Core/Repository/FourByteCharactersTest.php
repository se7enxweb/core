<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository;

use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Exception;
use Ibexa\Core\Base\Exceptions\DatabaseException;
use Ibexa\Core\Persistence\Legacy\Content\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway\DoctrineDatabase as LocationDoctrineDatabase;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;

/**
 * A character that takes four bytes in UTF-8 is stored and read back on every database.
 */
final class FourByteCharactersTest extends RepositoryTestCase
{
    /**
     * @dataProvider provideNames
     */
    public function testAContentItemKeepsItsName(string $name): void
    {
        $this->assertContentItemKeepsItsName($name);
    }

    /**
     * SQL Server counts a character of four bytes twice, so these are 300 for a column that takes 255.
     */
    public function testALongNameIsKeptOrRefusedWithNothingSaved(): void
    {
        $name = str_repeat("\u{1F600}", 150);
        if (!$this->getRawDatabaseConnection()->getDatabasePlatform() instanceof SQLServerPlatform) {
            $this->assertContentItemKeepsItsName($name);

            return;
        }

        $numberOfRows = $this->getNumberOfRows();
        $exception = null;
        try {
            $this->createFolder(['eng-GB' => $name]);
        } catch (Exception $exception) {
        }

        self::assertInstanceOf(
            DatabaseException::class,
            $exception,
            'SQL Server has to refuse a name that is too long.'
        );
        self::assertSame($numberOfRows, $this->getNumberOfRows());
    }

    private function assertContentItemKeepsItsName(string $name): void
    {
        $contentId = $this->createFolder(['eng-GB' => $name])->getId();

        $content = $this->getIbexaTestCore()->getContentService()->loadContent($contentId);
        self::assertSame($name, $content->getName('eng-GB'));
        self::assertSame($name, (string)$content->getFieldValue('name', 'eng-GB'));

        // the values as the database returns them, without a cache in between
        $connection = $this->getRawDatabaseConnection();
        self::assertSame($name, $connection->fetchOne(
            'SELECT name FROM ' . Gateway::CONTENT_NAME_TABLE . ' WHERE contentobject_id = ?',
            [$contentId]
        ));
        self::assertContains($name, $connection->fetchFirstColumn(
            'SELECT data_text FROM ' . Gateway::CONTENT_FIELD_TABLE . ' WHERE contentobject_id = ?',
            [$contentId]
        ));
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
     * @return array<string, int>
     */
    private function getNumberOfRows(): array
    {
        $numbers = [];
        $tables = [
            Gateway::CONTENT_ITEM_TABLE,
            Gateway::CONTENT_VERSION_TABLE,
            Gateway::CONTENT_NAME_TABLE,
            Gateway::CONTENT_FIELD_TABLE,
            // the location of a draft, and that of a published content item
            LocationDoctrineDatabase::NODE_ASSIGNMENT_TABLE,
            LocationGateway::CONTENT_TREE_TABLE,
        ];
        foreach ($tables as $table) {
            $numbers[$table] = (int)$this->getRawDatabaseConnection()->fetchOne("SELECT COUNT(*) FROM $table");
        }

        return $numbers;
    }
}
