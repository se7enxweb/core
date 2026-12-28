<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Contracts\Core\Persistence\Content\Type\Handler as ContentTypeHandler;
use Ibexa\Core\Search\Legacy\Content\FullTextData;
use Ibexa\Core\Search\Legacy\Content\FullTextValue;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Gateway;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Gateway\DoctrineDatabase;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Gateway\MongoDb;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Repository\SearchIndex;
use Ibexa\Tests\Core\Persistence\Legacy\MongoDb\BaseGatewayComparisonTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class WordIndexerTest extends BaseGatewayComparisonTestCase
{
    /**
     * @param callable(Gateway): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testSameAsSql(callable $call): void
    {
        $sql = new DoctrineDatabase(
            $this->getDatabaseConnection(),
            self::createStub(ContentTypeHandler::class),
            $this->getDefinitionBasedTransformationProcessor(),
            new SearchIndex($this->getDatabaseConnection()),
            $this->getLanguageMaskGenerator(),
            $this->getFullTextSearchConfiguration()
        );
        $mongoDb = new MongoDb(
            $this->storage,
            $this->getDefinitionBasedTransformationProcessor(),
            $this->getLanguageMaskGenerator(),
            $this->getFullTextSearchConfiguration()
        );

        $this->assertSameBehavior(
            static fn (): mixed => $call($sql),
            static fn (): mixed => $call($mongoDb),
            [SearchIndex::SEARCH_WORD_TABLE, SearchIndex::SEARCH_OBJECT_WORD_LINK_TABLE]
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'one content' => [static function (Gateway $gateway): void {
            $gateway->index(self::createData(4, ['ünique words, unique words', 'www.example.com 42']));
        }];
        yield 'text that stays whole' => [static function (Gateway $gateway): void {
            $gateway->index(self::createData(4, ['www.Example.com', '42'], false));
        }];
        yield 'long word' => [static function (Gateway $gateway): void {
            $gateway->index(self::createData(4, [str_repeat('long', 60)]));
        }];
        yield 'content without words' => [static function (Gateway $gateway): void {
            $gateway->index(self::createData(4, ['  ', '...']));
        }];
        yield 'several contents share words' => [static function (Gateway $gateway): void {
            $gateway->bulkIndex([
                self::createData(4, ['red green']),
                self::createData(10, ['green blue']),
                self::createData(14, ['blue red yellow']),
            ]);
        }];
        yield 'indexed again with other words' => [static function (Gateway $gateway): void {
            $gateway->index(self::createData(4, ['red green']));
            $gateway->index(self::createData(10, ['green blue']));
            $gateway->index(self::createData(4, ['blue']));
        }];
        yield 'removed' => [static function (Gateway $gateway): bool {
            $gateway->index(self::createData(4, ['red green']));
            $gateway->index(self::createData(10, ['green blue']));

            return $gateway->remove(4) && $gateway->remove(999);
        }];
        yield 'everything removed' => [static function (Gateway $gateway): void {
            $gateway->index(self::createData(4, ['red green']));
            $gateway->purgeIndex();
        }];
    }

    /**
     * @param string[] $texts
     */
    private static function createData(
        int $contentId,
        array $texts,
        bool $splitFlag = true
    ): FullTextData {
        $values = [];
        foreach ($texts as $i => $text) {
            $values[] = new FullTextValue([
                'id' => 100 + $i,
                'fieldDefinitionId' => 200 + $i,
                'fieldDefinitionIdentifier' => 'field_' . $i,
                'languageCode' => $i % 2 === 0 ? 'eng-US' : 'eng-GB',
                'value' => $text,
                'isMainAndAlwaysAvailable' => $i === 0,
                'transformationRules' => [],
                'splitFlag' => $splitFlag,
            ]);
        }

        return new FullTextData([
            'id' => $contentId,
            'contentTypeId' => 3,
            'sectionId' => 2,
            'published' => 1033917596,
            'values' => $values,
        ]);
    }
}
