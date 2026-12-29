<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Query\QueryBuilder;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard\Query\Criterion\DestinationUrl;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard\Query\Criterion\SourceUrl;
use Ibexa\Contracts\Core\Repository\Values\URL\Query\Criterion\Pattern;
use Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Query\CriteriaConverter as UrlWildcardCriteriaConverter;
use Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Query\CriterionHandler\DestinationUrl as DestinationUrlHandler;
use Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Query\CriterionHandler\SourceUrl as SourceUrlHandler;
use Ibexa\Core\Persistence\Legacy\URL\Query\CriteriaConverter as UrlCriteriaConverter;
use Ibexa\Core\Persistence\Legacy\URL\Query\CriterionHandler\Pattern as PatternHandler;
use PHPUnit\Framework\TestCase;

/**
 * The lists of URLs and URL wildcards find what contains the typed text: "%", "_", "*" and a backslash stand for
 * themselves.
 *
 * Runs on SQLite, which knows no escape character unless the condition names one.
 *
 * @covers \Ibexa\Core\Persistence\Legacy\URL\Query\CriterionHandler\Pattern
 * @covers \Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Query\CriterionHandler\SourceUrl
 * @covers \Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Query\CriterionHandler\DestinationUrl
 */
final class UrlSearchWithWildcardsTest extends TestCase
{
    private const URLS = ['/50%25/sale', '/50125/sale', '/my_page', '/my-page', '/blog/*', '/blog/old', '/a\b'];

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE test_url (url VARCHAR(255), source_url VARCHAR(255), destination_url VARCHAR(255))'
        );
        foreach (self::URLS as $url) {
            $this->connection->insert('test_url', ['url' => $url, 'source_url' => $url, 'destination_url' => $url]);
        }
    }

    /**
     * @dataProvider provideTypedTexts
     *
     * @param list<string> $expectedUrls
     */
    public function testUrlPattern(
        string $text,
        array $expectedUrls
    ): void {
        $query = $this->connection->createQueryBuilder();
        $query->select('url')->from('test_url')->orderBy('rowid')->where(
            (new PatternHandler())->handle(new UrlCriteriaConverter(), $query, new Pattern($text))
        );

        self::assertSame($expectedUrls, $this->fetchFirstColumn($query));
    }

    /**
     * @dataProvider provideTypedTexts
     *
     * @param list<string> $expectedUrls
     */
    public function testSourceUrl(
        string $text,
        array $expectedUrls
    ): void {
        $query = $this->connection->createQueryBuilder();
        $query->select('url')->from('test_url')->orderBy('rowid')->where(
            (new SourceUrlHandler())->handle(new UrlWildcardCriteriaConverter(), $query, new SourceUrl($text))
        );

        self::assertSame($expectedUrls, $this->fetchFirstColumn($query));
    }

    /**
     * @dataProvider provideTypedTexts
     *
     * @param list<string> $expectedUrls
     */
    public function testDestinationUrl(
        string $text,
        array $expectedUrls
    ): void {
        $query = $this->connection->createQueryBuilder();
        $query->select('url')->from('test_url')->orderBy('rowid')->where(
            (new DestinationUrlHandler())->handle(new UrlWildcardCriteriaConverter(), $query, new DestinationUrl($text))
        );

        self::assertSame($expectedUrls, $this->fetchFirstColumn($query));
    }

    /**
     * @return list<mixed>
     */
    private function fetchFirstColumn(QueryBuilder $query): array
    {
        return array_values(
            $this->connection->fetchFirstColumn(
                $query->getSQL(),
                $query->getParameters(),
                $query->getParameterTypes()
            )
        );
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideTypedTexts(): iterable
    {
        yield 'percent sign' => ['50%25', ['/50%25/sale']];
        yield 'underscore' => ['my_page', ['/my_page']];
        yield 'asterisk' => ['blog/*', ['/blog/*']];
        yield 'backslash' => ['a\b', ['/a\b']];
        yield 'nothing to escape' => ['blog', ['/blog/*', '/blog/old']];
    }
}
