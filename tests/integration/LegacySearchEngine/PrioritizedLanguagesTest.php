<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\LegacySearchEngine;

use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion\Operator;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A field is searched and sorted in the first of the languages the content has, on every database.
 */
final class PrioritizedLanguagesTest extends RepositoryTestCase
{
    private const array LANGUAGES = ['eng-GB', 'ger-DE', 'eng-US'];

    protected function setUp(): void
    {
        parent::setUp();

        // the text of each language: b, a, c / a, c, b / c, b, and no third one
        foreach ([1 => ['b', 'a', 'c'], 2 => ['a', 'c', 'b'], 3 => ['c', 'b']] as $number => $letters) {
            $names = [];
            foreach ($letters as $index => $letter) {
                $names[self::LANGUAGES[$index]] = sprintf('priority %s %d', $letter, $number);
            }
            $this->createFolder($names);
        }
    }

    /**
     * @param list<string> $languages
     * @param list<int> $expectedOrder
     * @param list<int> $expectedWithA
     */
    #[DataProvider('provideLanguages')]
    public function testFieldInTheFirstLanguage(
        array $languages,
        array $expectedOrder,
        array $expectedWithA
    ): void {
        self::assertSame($expectedOrder, $this->find('priority *', $languages));
        self::assertSame($expectedWithA, $this->find('priority a*', $languages));
    }

    /**
     * @return iterable<string, array{list<string>, list<int>, list<int>}>
     */
    public static function provideLanguages(): iterable
    {
        yield 'eng-GB, ger-DE' => [['eng-GB', 'ger-DE'], [2, 1, 3], [2]];
        yield 'ger-DE, eng-GB' => [['ger-DE', 'eng-GB'], [1, 3, 2], [1]];
        yield 'eng-GB, eng-US' => [['eng-GB', 'eng-US'], [2, 1, 3], [2]];
        yield 'eng-US, eng-GB' => [['eng-US', 'eng-GB'], [2, 1, 3], []];
        yield 'eng-US, ger-DE, eng-GB' => [['eng-US', 'ger-DE', 'eng-GB'], [2, 3, 1], []];
        yield 'ger-DE, eng-US, eng-GB' => [['ger-DE', 'eng-US', 'eng-GB'], [1, 3, 2], [1]];
    }

    /**
     * @param list<string> $languages
     *
     * @return list<int> the numbers at the end of the names
     */
    private function find(
        string $pattern,
        array $languages
    ): array {
        $result = $this->getIbexaTestCore()->getSearchService()->findContent(
            new Query([
                'filter' => new Criterion\Field('name', Operator::LIKE, $pattern),
                'sortClauses' => [new SortClause\Field('folder', 'name')],
            ]),
            ['languages' => $languages, 'useAlwaysAvailable' => false]
        );

        $numbers = [];
        foreach ($result->searchHits as $searchHit) {
            $content = $searchHit->valueObject;
            self::assertInstanceOf(Content::class, $content);
            $numbers[] = (int)substr((string)$content->getName('eng-GB'), -1);
        }

        return $numbers;
    }
}
