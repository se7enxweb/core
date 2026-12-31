<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository;

use Ibexa\Core\Persistence\Legacy\Content\Gateway;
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
        yield '600 bytes in 150 characters' => [str_repeat("\u{1F600}", 150)];
    }
}
