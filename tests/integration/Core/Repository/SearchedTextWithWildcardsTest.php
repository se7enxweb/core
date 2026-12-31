<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository;

use Closure;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion\Operator;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Contracts\Core\Repository\Values\Content\Search\SearchResult;
use Ibexa\Contracts\Core\Repository\Values\Filter\Filter;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * "%", "_" and a backslash in a searched text stand for themselves, on every database.
 */
final class SearchedTextWithWildcardsTest extends RepositoryTestCase
{
    /**
     * @param list<string> $expectedNames
     */
    #[DataProvider('provideDataForTestContent')]
    public function testContent(
        Criterion $criterion,
        array $expectedNames
    ): void {
        foreach (['100% cotton', '100x cotton', 'size_xl', 'sizexxl', 'C:\Temp', 'C:xTemp', '[draft] a', 'draft'] as $name) {
            $this->createFolder(['eng-GB' => $name]);
        }

        $query = new Query(['filter' => $criterion, 'sortClauses' => [new SortClause\ContentId()]]);
        $result = $this->getIbexaTestCore()->getSearchService()->findContentInfo($query);

        self::assertSame($expectedNames, self::getFound($result, static fn (ContentInfo $info): string => $info->getName()));
    }

    /**
     * @return iterable<string, array{Criterion, list<string>}>
     */
    public static function provideDataForTestContent(): iterable
    {
        yield 'name with a percent sign' => [new Criterion\ContentName('100%*'), ['100% cotton']];
        yield 'name with an underscore' => [new Criterion\ContentName('size_*'), ['size_xl']];
        yield 'name with a backslash' => [new Criterion\ContentName('c:\*'), ['C:\Temp']];

        yield 'name with a square bracket' => [new Criterion\ContentName('[draft]*'), ['[draft] a']];

        yield 'field with a percent sign' => [
            new Criterion\Field('name', Operator::LIKE, '100%*'),
            ['100% cotton'],
        ];
        yield 'field with an underscore' => [
            new Criterion\Field('name', Operator::LIKE, 'size_*'),
            ['size_xl'],
        ];
        yield 'field with a backslash' => [
            new Criterion\Field('name', Operator::LIKE, 'c:\*'),
            ['C:\Temp'],
        ];
        yield 'field that contains a percent sign' => [
            new Criterion\Field('name', Operator::CONTAINS, '0% c'),
            ['100% cotton'],
        ];
        yield 'field that contains an underscore' => [
            new Criterion\Field('name', Operator::CONTAINS, 'e_x'),
            ['size_xl'],
        ];
        yield 'field that contains a backslash' => [
            new Criterion\Field('name', Operator::CONTAINS, ':\t'),
            ['C:\Temp'],
        ];
        yield 'field that contains a square bracket' => [
            new Criterion\Field('name', Operator::CONTAINS, '[draft]'),
            ['[draft] a'],
        ];
    }

    #[DataProvider('provideDataForTestUsers')]
    public function testUsers(Criterion\UserLogin | Criterion\UserEmail $criterion): void
    {
        $user = $this->createUser('web_editor', 'Web', 'Editor');
        $this->createUser('webxeditor', 'Other', 'Editor');

        $users = $this->getIbexaTestCore()->getUserService()->findUsers(new Filter($criterion));
        self::assertSame(1, $users->getTotalCount());
        foreach ($users as $foundUser) {
            self::assertSame($user->getUserId(), $foundUser->getUserId());
        }

        $result = $this->getIbexaTestCore()->getSearchService()->findContentInfo(new Query(['filter' => $criterion]));
        self::assertSame([$user->getUserId()], self::getFound($result, static fn (ContentInfo $info): int => $info->getId()));
    }

    /**
     * @return iterable<string, array{Criterion\UserLogin|Criterion\UserEmail}>
     */
    public static function provideDataForTestUsers(): iterable
    {
        yield 'login' => [new Criterion\UserLogin('web_e*', Operator::LIKE)];
        yield 'email' => [new Criterion\UserEmail('web_e*', Operator::LIKE)];
    }

    /**
     * @template T
     *
     * @param SearchResult<ContentInfo> $result
     * @param Closure(ContentInfo): T $getter
     *
     * @return list<T>
     */
    private static function getFound(
        SearchResult $result,
        Closure $getter
    ): array {
        $found = [];
        foreach ($result->searchHits as $searchHit) {
            $contentInfo = $searchHit->valueObject;
            self::assertInstanceOf(ContentInfo::class, $contentInfo);
            $found[] = $getter($contentInfo);
        }

        return $found;
    }
}
