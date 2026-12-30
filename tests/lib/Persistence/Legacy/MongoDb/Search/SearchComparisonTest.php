<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb\Search;

use ArrayObject;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Ibexa\Contracts\Core\Persistence\Content\Language;
use Ibexa\Contracts\Core\Persistence\Content\Language\Handler as LanguageHandler;
use Ibexa\Contracts\Core\Repository\Exceptions\NotImplementedException;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion\Operator;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Contracts\Core\Repository\Values\Filter\CriterionQueryBuilder;
use Ibexa\Contracts\Core\Repository\Values\Filter\FilteringCriterion;
use Ibexa\Contracts\Core\Repository\Values\Filter\FilteringSortClause;
use Ibexa\Contracts\Core\Repository\Values\Filter\SortClauseQueryBuilder;
use Ibexa\Core\Persistence\Doctrine\JoinedTablesTracker;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\ExtraLanguages;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway as ExtraLanguageGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway\DoctrineDatabase as SqlExtraLanguageGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway\MongoDb as MongoDbExtraLanguageGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway\DoctrineDatabase as SqlLocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway\MongoDb as MongoDbLocationGateway;
use Ibexa\Core\Persistence\Legacy\Filter\CriterionVisitor;
use Ibexa\Core\Persistence\Legacy\Filter\Gateway\Content\Doctrine\DoctrineGateway as SqlContentFilter;
use Ibexa\Core\Persistence\Legacy\Filter\Gateway\Content\MongoDb as MongoDbContentFilter;
use Ibexa\Core\Persistence\Legacy\Filter\Gateway\Gateway as FilterGateway;
use Ibexa\Core\Persistence\Legacy\Filter\Gateway\Location\Doctrine\DoctrineGateway as SqlLocationFilter;
use Ibexa\Core\Persistence\Legacy\Filter\Gateway\Location\MongoDb as MongoDbLocationFilter;
use Ibexa\Core\Persistence\Legacy\Filter\Query\LimitedCountQueryBuilder;
use Ibexa\Core\Persistence\Legacy\Filter\SortClauseVisitor;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriteriaConverter as MongoDbCriteriaConverter;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Finder;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\MissingHandlerException;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Order;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Target;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriteriaConverter;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler\FieldValue;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\SortClauseConverter;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\SortClauseHandler;
use Ibexa\Core\Search\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Search\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Tests\Core\Persistence\Legacy\Content\LanguageHandlerMock;
use Ibexa\Tests\Core\Search\Legacy\Content\AbstractTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;
use Throwable;

/**
 * Asks the search and the filters on SQL and on MongoDB the same questions about the same contents.
 */
#[CoversClass(Finder::class)]
#[CoversClass(MongoDbCriteriaConverter::class)]
#[CoversClass(Order::class)]
final class SearchComparisonTest extends AbstractTestCase
{
    use SearchOnMongoDb;

    private const array LANGUAGE_FILTERS = [
        'any language' => [],
        'two languages' => ['languages' => ['eng-GB', 'eng-US'], 'useAlwaysAvailable' => true],
        'one language' => ['languages' => ['eng-US'], 'useAlwaysAvailable' => false],
        'missing language' => ['languages' => ['ger-DE'], 'useAlwaysAvailable' => true],
        'language without a bit' => ['languages' => ['gsw-CH'], 'useAlwaysAvailable' => true],
        'only a language without a bit' => ['languages' => ['gsw-CH'], 'useAlwaysAvailable' => false],
        'language without a bit between others' => [
            'languages' => ['eng-GB', 'gsw-CH', 'eng-US'],
            'useAlwaysAvailable' => true,
        ],
    ];

    private const int LANGUAGE_WITHOUT_BIT = 1000000001;

    private const array KEYWORD_FIELDS = [900001, 900002];
    private const array PLACE_FIELDS = [900011, 900012, 900013];

    private ?LanguageHandler $handlerWithExtraLanguage = null;

    protected function getLanguageHandler(): LanguageHandler
    {
        return $this->handlerWithExtraLanguage ??= new class(self::LANGUAGE_WITHOUT_BIT) extends LanguageHandlerMock {
            public function __construct(int $id)
            {
                parent::__construct();
                $this->languages[] = new Language([
                    'id' => $id,
                    'languageCode' => 'gsw-CH',
                    'name' => 'Schwiizerdütsch',
                ]);
            }
        };
    }

    protected function addSqlRows(): void
    {
        $sql = $this->getDatabaseConnection();
        $folders = $sql->fetchFirstColumn(
            'SELECT id FROM ibexa_content WHERE content_type_id = 1 ORDER BY id LIMIT 3'
        );
        $versions = $sql->fetchAllKeyValue('SELECT id, current_version FROM ibexa_content');

        // Field 193 is the keywords of an article, field 301 the place of an article about a place
        foreach ([193 => self::KEYWORD_FIELDS, 301 => self::PLACE_FIELDS] as $definitionId => $fieldIds) {
            foreach ($fieldIds as $i => $fieldId) {
                $sql->insert('ibexa_content_field', [
                    'id' => $fieldId,
                    'version' => $versions[$folders[$i]],
                    'contentobject_id' => $folders[$i],
                    'content_type_field_definition_id' => $definitionId,
                    'data_type_string' => $definitionId === 193 ? 'ibexa_keyword' : 'ibexa_gmap_location',
                    'language_code' => 'eng-US',
                    'language_id' => 2,
                    'sort_key_int' => 0,
                    'sort_key_string' => '',
                ]);
            }
        }
        foreach (['music', 'music hall', 'films', 'Jazz'] as $i => $keyword) {
            $sql->insert('ibexa_keyword', ['id' => $i + 1, 'keyword' => $keyword, 'class_id' => 2]);
        }
        foreach ([[0, 1], [0, 3], [1, 2], [1, 4]] as [$field, $keywordId]) {
            $sql->insert('ibexa_keyword_field_link', [
                'keyword_id' => $keywordId,
                'objectattribute_id' => self::KEYWORD_FIELDS[$field],
                'version' => $versions[$folders[$field]],
            ]);
        }
        foreach ([[48.137, 11.575], [48.208, 16.373], [45.815, 15.982]] as $i => [$latitude, $longitude]) {
            $sql->insert('ibexa_map_location', [
                'contentobject_attribute_id' => self::PLACE_FIELDS[$i],
                'contentobject_version' => $versions[$folders[$i]],
                'latitude' => $latitude,
                'longitude' => $longitude,
                'address' => '',
            ]);
        }

        // The third item has a translation without a name
        $sql->insert(ExtraLanguageGateway::LANGUAGE_TABLE, [
            'id' => self::LANGUAGE_WITHOUT_BIT,
            'locale' => 'gsw-CH',
            'name' => 'Schwiizerdütsch',
        ]);
        foreach ($folders as $i => $folder) {
            $sql->insert(ExtraLanguageGateway::CONTENT_TABLE, [
                'contentobject_id' => $folder,
                'version' => $versions[$folder],
                'language_id' => self::LANGUAGE_WITHOUT_BIT,
                'is_edited' => $i === 1 ? 1 : 0,
            ]);
            $sql->insert('ibexa_content_field', [
                'id' => 900021 + $i,
                'version' => $versions[$folder],
                'contentobject_id' => $folder,
                'content_type_field_definition_id' => 4,
                'data_type_string' => 'ibexa_string',
                'data_text' => 'Ordner',
                'language_code' => 'gsw-CH',
                'language_id' => 0,
                'sort_key_int' => 0,
                'sort_key_string' => 'ordner',
            ]);
            if ($i < 2) {
                $sql->insert('ibexa_content_name', [
                    'contentobject_id' => $folder,
                    'content_version' => $versions[$folder],
                    'content_translation' => 'gsw-CH',
                    'real_translation' => 'gsw-CH',
                    'language_id' => 0,
                    'name' => 'Ordner ' . $i,
                ]);
            }
        }

        $sql->insert('ibexa_user', [
            'contentobject_id' => $folders[2],
            'login' => 'Editor',
            'email' => 'Editor@example.com',
            'password_hash' => 'unknown',
            'password_hash_type' => 7,
        ]);

        // The words of the fourth item have no language, as Exponential writes them; the ones of the third are German
        foreach (['ibexa', 'planet', 'content', 'training'] as $i => $word) {
            $sql->insert('ibexa_search_word', ['id' => 900001 + $i, 'word' => $word, 'object_count' => 1]);
        }
        foreach ([
            [$folders[0], 0, 3], [$folders[0], 2, 3], [$folders[1], 0, 4], [$folders[1], 3, 4],
            [$folders[2], 1, 8], [4, 1, 0], [4, 2, 0], [4, 3, 0],
        ] as [$contentId, $word, $languageMask]) {
            $sql->insert('ibexa_search_object_word_link', [
                'contentobject_id' => $contentId,
                'word_id' => 900001 + $word,
                'language_mask' => $languageMask,
            ]);
        }

        // Field 289 is the image of a gallery
        foreach ([[0, 4], [0, 10], [1, 4]] as [$folder, $target]) {
            $sql->insert('ibexa_content_relation', [
                'from_contentobject_id' => $folders[$folder],
                'from_contentobject_version' => $versions[$folders[$folder]],
                'to_contentobject_id' => $target,
                'content_type_field_definition_id' => 289,
                'relation_type' => 8,
            ]);
        }

        foreach ($sql->fetchAllAssociative(
            'SELECT * FROM ibexa_content_tree WHERE depth > 0 ORDER BY node_id LIMIT 12'
        ) as $i => $location) {
            if ($i < 4) {
                $sql->insert('ibexa_content_bookmark', [
                    'node_id' => $location['node_id'],
                    'user_id' => $i < 3 ? 14 : 10,
                    'name' => 'Bookmark',
                ]);
            }
            unset($location['contentobject_is_published']);
            $sql->insert('ibexa_content_trash', $location + ['trashed' => 1700000000 + 100 * ($i % 5)]);
        }
    }

    #[DataProvider('provideSizes')]
    public function testContentSearch(int $few): void
    {
        $services = $this->createServices();
        $mongoDb = new ContentGateway\MongoDb(
            $services->storage,
            $services->createFinder($few),
            $services->languageMaskGenerator
        );
        $handlers = 'src/lib/Search/Legacy/Content/';
        $tracker = new JoinedTablesTracker();
        $sql = new ContentGateway\DoctrineDatabase(
            $this->getDatabaseConnection(),
            new CriteriaConverter($this->createAll(CriterionHandler::class, [
                $handlers . 'Common/Gateway/CriterionHandler/*.php',
                $handlers . 'Gateway/CriterionHandler/*.php',
            ], [$tracker])),
            new SortClauseConverter($this->createAll(SortClauseHandler::class, [$handlers . 'Common/Gateway/SortClauseHandler/*.php'])),
            $this->getLanguageHandler()
        );

        $this->assertSameSearch($sql, $mongoDb, 'id', new SortClause\ContentId(), [
            ...self::getSortClauses(),
            ...self::getFieldSortClauses(),
        ]);
    }

    #[DataProvider('provideSizes')]
    public function testLocationSearch(int $few): void
    {
        $services = $this->createServices();
        $mongoDb = new LocationGateway\MongoDb(
            $services->storage,
            $services->createFinder($few),
            $services->languageMaskGenerator
        );
        $handlers = 'src/lib/Search/Legacy/Content/';
        $tracker = new JoinedTablesTracker();
        $sql = new LocationGateway\DoctrineDatabase(
            $this->getDatabaseConnection(),
            new CriteriaConverter($this->createAll(CriterionHandler::class, [
                $handlers . 'Common/Gateway/CriterionHandler/*.php',
                $handlers . 'Location/Gateway/CriterionHandler/*.php',
                $handlers . 'Location/Gateway/CriterionHandler/Location/*.php',
            ], [$tracker])),
            new SortClauseConverter($this->createAll(SortClauseHandler::class, [
                $handlers . 'Common/Gateway/SortClauseHandler/*.php',
                $handlers . 'Location/Gateway/SortClauseHandler/Location/*.php',
            ])),
            $this->getLanguageHandler()
        );

        $this->assertSameSearch($sql, $mongoDb, 'node_id', new SortClause\Location\Id(), [
            ...self::getSortClauses(),
            ...self::getFieldSortClauses(),
            ...self::getLocationSortClauses(),
            'is main' => new SortClause\Location\IsMainLocation(),
        ], self::getLocationCriteria());
    }

    #[DataProvider('provideSizes')]
    public function testContentFilter(int $few): void
    {
        $services = $this->createServices();
        [$criteria, $sorting] = $this->createFilterVisitors();
        $sql = new SqlContentFilter(
            $this->getDatabaseConnection(),
            $criteria,
            $sorting,
            new LimitedCountQueryBuilder($this->getDatabaseConnection()),
            $this->createExtraLanguages(new SqlExtraLanguageGateway($this->getDatabaseConnection()))
        );
        $mongoDb = new MongoDbContentFilter(
            $services->storage,
            $services->createFinder($few),
            $this->createExtraLanguages(new MongoDbExtraLanguageGateway($services->storage))
        );

        $this->assertSameFilter($sql, $mongoDb, 'content_id', new SortClause\ContentId());

        $names = array_column(
            iterator_to_array($mongoDb->find(new Criterion\MatchAll(), [], 1000, 0), false),
            'content_version_extra_languages'
        );
        self::assertCount(3, $names);
    }

    private function createExtraLanguages(ExtraLanguageGateway $gateway): ExtraLanguages
    {
        $siteData = self::createStub(SiteData::class);
        $siteData->method('getValue')->willReturn(ExtraLanguagesGuard::STATE_ENABLED);

        return new ExtraLanguages(new ExtraLanguagesGuard($siteData), $gateway);
    }

    #[DataProvider('provideSizes')]
    public function testLocationFilter(int $few): void
    {
        $services = $this->createServices();
        [$criteria, $sorting] = $this->createFilterVisitors();
        $sql = new SqlLocationFilter(
            $this->getDatabaseConnection(),
            $criteria,
            $sorting,
            new LimitedCountQueryBuilder($this->getDatabaseConnection())
        );
        $mongoDb = new MongoDbLocationFilter($services->storage, $services->createFinder($few));

        $this->assertSameFilter($sql, $mongoDb, 'location_node_id', new SortClause\Location\Id());
    }

    #[DataProvider('provideSizes')]
    public function testTrash(int $few): void
    {
        $services = $this->createServices();
        $sql = new SqlLocationGateway(
            $this->getDatabaseConnection(),
            $this->getLanguageMaskGenerator(),
            $this->getTrashCriteriaConverterDependency(),
            $this->getTrashSortClauseConverterDependency(),
            $this->getLimitedCountQueryBuilderDependency()
        );
        $mongoDb = new MongoDbLocationGateway(
            $services->storage,
            $services->languageMaskGenerator,
            $services->createFinder($few)
        );
        $criteria = [
            'everything' => null,
            'section' => new Criterion\SectionId([2, 3]),
            'type' => new Criterion\ContentTypeId([1, 3]),
            'trashed' => new Criterion\DateMetadata(Criterion\DateMetadata::TRASHED, Operator::GTE, 1700000200),
            'owner' => new Criterion\UserMetadata(Criterion\UserMetadata::OWNER, Operator::EQ, 14),
            'name' => new Criterion\ContentName('*e*'),
            'not for the trash' => new Criterion\LogicalNot(new Criterion\RemoteId('unknown')),
            'several' => new Criterion\LogicalAnd([
                new Criterion\SectionId([1, 2, 3]),
                new Criterion\DateMetadata(
                    Criterion\DateMetadata::TRASHED,
                    Operator::BETWEEN,
                    [1700000100, 1700000300]
                ),
            ]),
        ];
        $differences = [];
        foreach ($criteria as $name => $criterion) {
            $this->compare(
                $differences,
                $name . ', count',
                static fn (): mixed => $sql->countTrashed($criterion),
                static fn (): mixed => $mongoDb->countTrashed($criterion)
            );
            foreach (self::bothDirections([
                'section' => new SortClause\SectionName(),
                'name' => new SortClause\ContentName(),
                'type' => new SortClause\Trash\ContentTypeName(),
                'login' => new SortClause\Trash\UserLogin(),
                'date' => new SortClause\Trash\DateTrashed(),
                'path' => new SortClause\Location\Path(),
                'depth' => new SortClause\Location\Depth(),
                'priority' => new SortClause\Location\Priority(),
                'not for the trash' => new SortClause\ContentId(),
            ]) as $sortName => $sortClause) {
                foreach ([[0, null], [2, 5]] as [$offset, $limit]) {
                    $sort = [$sortClause, new SortClause\Location\Path()];
                    $this->compare(
                        $differences,
                        sprintf('%s, %s, from %d', $name, $sortName, $offset),
                        fn (): mixed => $this->toLines($sql->listTrashed($offset, $limit, $sort, $criterion)),
                        fn (): mixed => $this->toLines($mongoDb->listTrashed($offset, $limit, $sort, $criterion))
                    );
                }
            }
        }

        self::assertSame([], $differences);
    }

    /**
     * The SQL databases do not agree about upper and lower case. MongoDB finds what all of them find, and otherwise
     * what Exponential finds on MongoDB: logins and addresses in any case, keywords as they were written.
     *
     * @param array{int, int, int} $expectedInSql on MySQL, PostgreSQL and SQLite
     */
    #[DataProvider('provideSpellings')]
    public function testUpperAndLowerCase(
        Criterion $criterion,
        array $expectedInSql,
        int $expected
    ): void {
        $services = $this->createServices();
        $mongoDb = new ContentGateway\MongoDb(
            $services->storage,
            $services->createFinder(),
            $services->languageMaskGenerator
        );
        $handlers = 'src/lib/Search/Legacy/Content/';
        $sql = new ContentGateway\DoctrineDatabase(
            $this->getDatabaseConnection(),
            new CriteriaConverter($this->createAll(CriterionHandler::class, [
                $handlers . 'Common/Gateway/CriterionHandler/*.php',
                $handlers . 'Gateway/CriterionHandler/*.php',
            ], [new JoinedTablesTracker()])),
            new SortClauseConverter($this->createAll(SortClauseHandler::class, [$handlers . 'Common/Gateway/SortClauseHandler/*.php'])),
            $this->getLanguageHandler()
        );
        $platform = $this->getDatabaseConnection()->getDatabasePlatform();
        $expectedInSql = $expectedInSql[match (true) {
            $platform instanceof AbstractMySQLPlatform => 0,
            $platform instanceof PostgreSQLPlatform => 1,
            default => 2,
        }];

        $sort = [new SortClause\ContentId()];
        self::assertSame(
            ['SQL' => $expectedInSql, 'MongoDB' => $expected],
            [
                'SQL' => $sql->find($criterion, 0, 10, $sort, [])['count'],
                'MongoDB' => $mongoDb->find($criterion, 0, 10, $sort, [])['count'],
            ]
        );
    }

    /**
     * @return iterable<string, array{Criterion, array{int, int, int}, int}>
     */
    public static function provideSpellings(): iterable
    {
        yield 'login' => [new Criterion\UserLogin('Editor'), [1, 1, 1], 1];
        yield 'login, other case' => [new Criterion\UserLogin('EDITOR'), [1, 0, 0], 1];
        yield 'login with wildcard' => [new Criterion\UserLogin('Edit*', Operator::LIKE), [1, 0, 1], 1];
        yield 'address' => [new Criterion\UserEmail('Editor@example.com'), [1, 1, 1], 1];
        yield 'address, other case' => [new Criterion\UserEmail('editor@example.com'), [1, 0, 0], 1];
        yield 'keyword' => [new Criterion\Field('tags', Operator::EQ, 'Jazz'), [1, 1, 1], 1];
        yield 'keyword, other case' => [new Criterion\Field('tags', Operator::EQ, 'jazz'), [1, 0, 0], 0];
        yield 'keyword in capitals' => [new Criterion\Field('tags', Operator::EQ, 'MUSIC'), [1, 0, 0], 0];
        yield 'keywords in a list' => [new Criterion\Field('tags', Operator::IN, ['Jazz']), [1, 0, 0], 1];
        yield 'keywords in a list, in capitals' => [
            new Criterion\Field('tags', Operator::IN, ['MUSIC']),
            [1, 1, 1],
            1,
        ];
        yield 'keyword with wildcard' => [new Criterion\Field('tags', Operator::LIKE, 'Ja*'), [1, 0, 1], 1];
        yield 'keyword with wildcard, other case' => [
            new Criterion\Field('tags', Operator::LIKE, 'ja*'),
            [1, 0, 1],
            0,
        ];
    }

    #[DataProvider('provideSizes')]
    public function testTheOppositeOfEverythingIsNothing(int $few): void
    {
        $finder = $this->createServices()->createFinder($few);
        $everything = new Criterion\MatchAll();
        $nothing = [
            'not everything' => new Criterion\LogicalNot($everything),
            'not (everything or a location)' => new Criterion\LogicalNot(
                new Criterion\LogicalOr([$everything, new Criterion\ParentLocationId(2)])
            ),
            'not (everything and everything)' => new Criterion\LogicalNot(
                new Criterion\LogicalAnd([$everything, $everything])
            ),
        ];
        $targets = [
            'content' => Target::content(),
            'content filter' => Target::content(true),
            'location' => Target::location(),
            'location filter' => Target::location(true),
        ];
        foreach ($targets as $targetName => $target) {
            self::assertGreaterThan(0, $finder->count($target, $everything, new Condition()), $targetName);
            foreach ($nothing as $name => $criterion) {
                self::assertSame(
                    ['count' => 0, 'rows' => []],
                    $finder->find($target, $criterion, new Condition(), [], 0, 10),
                    "$targetName: $name"
                );
            }
        }
    }

    /**
     * SQL ignores the group here, so this is not compared.
     */
    public function testStatesOfAnotherGroupAreNotFound(): void
    {
        $services = $this->createServices();
        $gateway = new MongoDbContentFilter($services->storage, $services->createFinder());

        self::assertSame(185, $gateway->count(new Criterion\ObjectStateIdentifier('not_locked', 'ibexa_lock')));
        self::assertSame(0, $gateway->count(new Criterion\ObjectStateIdentifier('not_locked', 'another_group')));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideSizes(): iterable
    {
        yield 'everything is little' => [2000];
        yield 'some results are large' => [60];
        yield 'every result is large' => [4];
    }

    /**
     * @return array<string, CriterionInterface>
     */
    private static function getCriteria(): array
    {
        $criteria = [
            'everything' => new Criterion\MatchAll(),
            'nothing' => new Criterion\MatchNone(),
            'id' => new Criterion\ContentId([4, 10, 14, 226, 99999]),
            'type' => new Criterion\ContentTypeId([1, 4]),
            'type identifier' => new Criterion\ContentTypeIdentifier(['folder', 'article']),
            'type group' => new Criterion\ContentTypeGroupId([2]),
            'container' => new Criterion\IsContainer(),
            'no container' => new Criterion\IsContainer(false),
            'section' => new Criterion\SectionId([2, 6]),
            'section identifier' => new Criterion\SectionIdentifier(['users', 'media']),
            'state' => new Criterion\ObjectStateId([1]),
            'missing state' => new Criterion\ObjectStateId([2]),
            'state identifier' => new Criterion\ObjectStateIdentifier('not_locked'),
            'language' => new Criterion\LanguageCode(['eng-US'], false),
            'missing language' => new Criterion\LanguageCode(['ger-DE'], false),
            'always available' => new Criterion\LanguageCode(['ger-DE'], true),
            'remote id' => new Criterion\RemoteId(['f5c88a2209584891056f987fd965b0ba', 'unknown']),
            'modified' => new Criterion\DateMetadata(
                Criterion\DateMetadata::MODIFIED,
                Operator::GT,
                1343140540
            ),
            'created' => new Criterion\DateMetadata(
                Criterion\DateMetadata::CREATED,
                Operator::BETWEEN,
                [1033917596, 1343140541]
            ),
            'owner' => new Criterion\UserMetadata(Criterion\UserMetadata::OWNER, Operator::EQ, 226),
            'modifier' => new Criterion\UserMetadata(Criterion\UserMetadata::MODIFIER, Operator::IN, [226, 10]),
            'group of the owner' => new Criterion\UserMetadata(Criterion\UserMetadata::GROUP, Operator::EQ, 12),
            'user' => new Criterion\UserId([10, 14, 4]),
            'login' => new Criterion\UserLogin('admin'),
            'login with wildcard' => new Criterion\UserLogin('a*m*', Operator::LIKE),
            'email' => new Criterion\UserEmail(['admin@link.invalid', 'nobody']),
            'enabled user' => new Criterion\IsUserEnabled(),
            'disabled user' => new Criterion\IsUserEnabled(false),
            'location' => new Criterion\LocationId([2, 5, 43]),
            'location remote id' => new Criterion\LocationRemoteId(['f3e90596361e31d496d4026eb624c983']),
            'parent' => new Criterion\ParentLocationId([2, 5]),
            'sibling' => new Criterion\Sibling(5, 1),
            'subtree' => new Criterion\Subtree(['/1/5/', '/1/43/']),
            'ancestors' => new Criterion\Ancestor(['/1/5/12/', '/1/2/']),
            'visible' => new Criterion\Visibility(Criterion\Visibility::VISIBLE),
            'hidden' => new Criterion\Visibility(Criterion\Visibility::HIDDEN),
        ];
        $type = $criteria['type'];
        $section = $criteria['section'];
        $subtree = $criteria['subtree'];

        return $criteria + [
            'and' => new Criterion\LogicalAnd([$type, $section, $criteria['always available']]),
            'and with a location' => new Criterion\LogicalAnd([$type, $subtree]),
            'or' => new Criterion\LogicalOr([$type, $section]),
            'or with a location' => new Criterion\LogicalOr([$type, $subtree]),
            'not' => new Criterion\LogicalNot($type),
            'not everything' => new Criterion\LogicalNot($criteria['everything']),
            'not nothing' => new Criterion\LogicalNot($criteria['nothing']),
            'not everything or a location' => new Criterion\LogicalNot(
                new Criterion\LogicalOr([$criteria['everything'], $subtree])
            ),
            'not everything, or a type' => new Criterion\LogicalOr([
                new Criterion\LogicalNot($criteria['everything']),
                $type,
            ]),
            'not in a large list' => new Criterion\LogicalNot($criteria['state']),
            'nested' => new Criterion\LogicalAnd([
                new Criterion\LogicalOr([$section, $criteria['remote id']]),
                new Criterion\LogicalNot(new Criterion\LogicalOr([$type, $criteria['owner']])),
            ]),
        ];
    }

    /**
     * Criteria that the filters do not have.
     *
     * @return array<string, CriterionInterface>
     */
    private static function getSearchCriteria(): array
    {
        $munich = [48.137, 11.575];
        $is = new Criterion\Field('name', Operator::EQ, 'Users');
        $contains = new Criterion\Field('name', Operator::CONTAINS, 'Er');
        $criteria = [
            'name of the content' => new Criterion\ContentName('*er*'),
            'full text' => new Criterion\FullText('ibexa planet'),
            'full text with wildcard' => new Criterion\FullText('con*'),
            'full text, end of the word' => new Criterion\FullText('*ing'),
            'keyword' => new Criterion\Field('tags', Operator::EQ, 'Music'),
            'keywords' => new Criterion\Field('tags', Operator::IN, ['Films', 'music hall']),
            'keyword with wildcard' => new Criterion\Field('tags', Operator::LIKE, 'mus*'),
            'keyword contains' => new Criterion\Field('tags', Operator::CONTAINS, 'Films'),
            'empty field' => new Criterion\IsFieldEmpty('short_name'),
            'filled field' => new Criterion\IsFieldEmpty('name', false),
            'one of the relations' => new Criterion\FieldRelation('image', Operator::IN, [4, 10]),
            'all relations' => new Criterion\FieldRelation('image', Operator::CONTAINS, [4, 10]),
            'date' => new Criterion\Field('publish_date', Operator::GT, 0),
            'yes' => new Criterion\Field('enable_comments', Operator::EQ, true),
            'unknown field' => new Criterion\Field('no_such_field', Operator::EQ, 1),
            'field is' => $is,
            'field contains' => $contains,
        ];
        foreach ([
            'in' => [Operator::IN, ['Users', 'media', 'Setup']],
            'between' => [Operator::BETWEEN, ['a', 'm']],
            'greater' => [Operator::GT, 'm'],
            'greater or same' => [Operator::GTE, 'users'],
            'less' => [Operator::LT, 'm'],
            'less or same' => [Operator::LTE, 'media'],
            'like' => [Operator::LIKE, 'a*s'],
            'special characters' => [Operator::LIKE, '*.(%_*'],
        ] as $name => [$operator, $value]) {
            $criteria['field ' . $name] = new Criterion\Field('name', $operator, $value);
        }
        foreach ([
            'near' => [Operator::LTE, 400.0],
            'far' => [Operator::GT, 300.0],
            'between' => [Operator::BETWEEN, [300.0, 400.0]],
        ] as $name => [$operator, $distance]) {
            $criteria['place ' . $name] = new Criterion\MapLocationDistance(
                'location',
                $operator,
                $distance,
                ...$munich
            );
        }

        return $criteria + [
            'field and type' => new Criterion\LogicalAnd([
                $contains,
                new Criterion\ContentTypeId([1, 3]),
            ]),
            'field or location' => new Criterion\LogicalOr([
                $is,
                new Criterion\ParentLocationId(2),
            ]),
            'not a field' => new Criterion\LogicalNot($contains),
        ];
    }

    /**
     * @return array<string, CriterionInterface>
     */
    private static function getLocationCriteria(): array
    {
        return [
            'depth' => new Criterion\Location\Depth(Operator::BETWEEN, [2, 3]),
            'priority' => new Criterion\Location\Priority(Operator::GT, 0),
            'main location' => new Criterion\Location\IsMainLocation(Criterion\Location\IsMainLocation::MAIN),
            'other location' => new Criterion\Location\IsMainLocation(Criterion\Location\IsMainLocation::NOT_MAIN),
            'bookmarked' => new Criterion\Location\IsBookmarked(),
            'not bookmarked' => new Criterion\Location\IsBookmarked(false),
        ];
    }

    /**
     * @return array<string, SortClause>
     */
    private static function getSortClauses(): array
    {
        return [
            'id' => new SortClause\ContentId(),
            'name' => new SortClause\ContentName(),
            'modified' => new SortClause\DateModified(),
            'published' => new SortClause\DatePublished(),
            'section identifier' => new SortClause\SectionIdentifier(),
            'section name' => new SortClause\SectionName(),
        ];
    }

    /**
     * @return array<string, SortClause>
     */
    private static function getFieldSortClauses(): array
    {
        return [
            'field' => new SortClause\Field('folder', 'name'),
            'distance' => new SortClause\MapLocationDistance('geo_article', 'location', 48.137, 11.575),
        ];
    }

    /**
     * @return array<string, SortClause>
     */
    private static function getLocationSortClauses(): array
    {
        return [
            'depth' => new SortClause\Location\Depth(),
            'path' => new SortClause\Location\Path(),
            'priority' => new SortClause\Location\Priority(),
            'visibility' => new SortClause\Location\Visibility(),
        ];
    }

    /**
     * @param array<string, SortClause> $sortClauses
     *
     * @return array<string, SortClause>
     */
    private static function bothDirections(array $sortClauses): array
    {
        foreach ($sortClauses as $name => $sortClause) {
            $sortClause = clone $sortClause;
            $sortClause->direction = Query::SORT_DESC;
            $sortClauses[$name . ' backwards'] = $sortClause;
        }

        return $sortClauses;
    }

    /**
     * @param array<string, SortClause> $sortClauses
     * @param array<string, CriterionInterface> $criteria
     */
    private function assertSameSearch(
        ContentGateway | LocationGateway $sql,
        ContentGateway | LocationGateway $mongoDb,
        string $key,
        SortClause $last,
        array $sortClauses,
        array $criteria = []
    ): void {
        $criteria += self::getCriteria() + self::getSearchCriteria();
        $differences = [];
        $ask = function (
            string $name,
            CriterionInterface $criterion,
            array $sort,
            int $offset,
            int $limit,
            array $languageFilter
        ) use (&$differences, $sql, $mongoDb, $key): void {
            $answers = [];
            foreach ([$sql, $mongoDb] as $gateway) {
                $answers[] = function () use ($gateway, $criterion, $sort, $offset, $limit, $languageFilter, $key): array {
                    $found = $gateway->find($criterion, $offset, $limit, $sort, $languageFilter);
                    $page = $gateway->find($criterion, $offset, $limit ?: 1, $sort, $languageFilter, false);
                    self::assertNull($page['count']);

                    return [
                        'count' => $found['count'],
                        'page' => array_column($page['rows'], $key),
                        ...$this->toLines($found['rows']),
                    ];
                };
            }
            $this->compare($differences, $name, ...$answers);
        };

        foreach ($criteria as $name => $criterion) {
            foreach (self::LANGUAGE_FILTERS as $filterName => $languageFilter) {
                $ask($name . ', ' . $filterName, $criterion, [$last], 0, 1000, $languageFilter);
            }
            $ask($name . ', second page', $criterion, [$last], 3, 7, []);
            $ask($name . ', count only', $criterion, [$last], 0, 0, []);
        }
        foreach (self::bothDirections($sortClauses) as $name => $sortClause) {
            foreach (['everything', 'type', 'or with a location', 'field contains', 'nothing'] as $criterion) {
                $sort = [$sortClause, $last];
                $ask("$criterion by $name", $criteria[$criterion], $sort, 0, 1000, []);
                $ask("$criterion by $name, page", $criteria[$criterion], $sort, 2, 5, []);
                $ask("$criterion by $name, languages", $criteria[$criterion], $sort, 0, 5, self::LANGUAGE_FILTERS['two languages']);
            }
        }

        self::assertSame([], $differences);
    }

    private function assertSameFilter(
        FilterGateway $sql,
        FilterGateway $mongoDb,
        string $key,
        FilteringSortClause $last
    ): void {
        $criteria = self::getCriteria() + self::getLocationCriteria();
        $differences = [];
        foreach ($criteria as $name => $criterion) {
            self::assertInstanceOf(FilteringCriterion::class, $criterion);
            foreach ([null, 3] as $limit) {
                $this->compare(
                    $differences,
                    $name . ', count',
                    static fn (): mixed => $sql->count($criterion, $limit),
                    static fn (): mixed => $mongoDb->count($criterion, $limit)
                );
            }
            foreach ([[1000, 0], [7, 3]] as [$limit, $offset]) {
                $this->compare(
                    $differences,
                    sprintf('%s, from %d', $name, $offset),
                    fn (): mixed => $this->toLines($sql->find($criterion, [$last], $limit, $offset)),
                    fn (): mixed => $this->toLines($mongoDb->find($criterion, [$last], $limit, $offset))
                );
            }
        }
        $sortClauses = self::getSortClauses() + self::getLocationSortClauses() + [
            'bookmark' => new SortClause\Location\Bookmark\Id(),
        ];
        foreach (self::bothDirections($sortClauses) as $name => $sortClause) {
            self::assertInstanceOf(FilteringSortClause::class, $sortClause);
            foreach (['everything', 'type', 'or with a location'] as $criterionName) {
                $criterion = $criteria[$criterionName];
                self::assertInstanceOf(FilteringCriterion::class, $criterion);
                foreach ([[1000, 0], [5, 2]] as [$limit, $offset]) {
                    $sort = [$sortClause, $last];
                    $ids = static fn (FilterGateway $gateway): array => array_map(
                        static fn (array $row): string => (string)$row[$key],
                        iterator_to_array($gateway->find($criterion, $sort, $limit, $offset), false)
                    );
                    $this->compare(
                        $differences,
                        sprintf('%s by %s, from %d', $criterionName, $name, $offset),
                        static fn (): mixed => $ids($sql),
                        static fn (): mixed => $ids($mongoDb)
                    );
                }
            }
        }

        self::assertSame([], $differences);
    }

    /**
     * Collects all differences, so one run shows them together.
     *
     * @param array<string, mixed> $differences
     * @param callable(): mixed $sql
     * @param callable(): mixed $mongoDb
     */
    private function compare(
        array &$differences,
        string $name,
        callable $sql,
        callable $mongoDb
    ): void {
        $answers = [];
        foreach ([$sql, $mongoDb] as $ask) {
            try {
                $answers[] = $ask();
            } catch (MissingHandlerException $e) {
                // SQL has a general error for a criterion and another one for a sort clause
                $answers[] = (str_ends_with(is_string($answers[0] ?? null) ? $answers[0] : '', 'RuntimeException')
                    ? RuntimeException::class
                    : NotImplementedException::class) . ': ' . $e->getMessage();
            } catch (Throwable $e) {
                $answers[] = get_class($e) . ($answers === [] ? '' : ': ' . $e->getMessage());
            }
        }
        [$expected, $actual] = $answers;
        if (is_string($expected) && is_string($actual) && str_starts_with($actual, $expected . ':')) {
            return;
        }
        if (!is_array($expected) || !is_array($actual)) {
            if ($expected !== $actual) {
                $differences[$name] = ['sql' => $expected, 'mongodb' => $actual];
            }

            return;
        }
        foreach ($expected + $actual as $i => $line) {
            if (($expected[$i] ?? null) !== ($actual[$i] ?? null)) {
                $differences[$name] = [
                    'at' => $i,
                    'sql' => $expected[$i] ?? null,
                    'mongodb' => $actual[$i] ?? null,
                ];

                return;
            }
        }
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     *
     * @return string[]
     */
    private function toLines(iterable $rows): array
    {
        $lines = [];
        foreach ($rows as $row) {
            foreach ($row as $column => $value) {
                if (preg_match('/^(sort_column_|ibexa_filter_sort_)/', $column) === 1) {
                    // Help columns of SQL
                    unset($row[$column]);
                } elseif (is_array($value)) {
                    $row[$column] = $this->toSortedText($value);
                }
            }
            ksort($row);
            $lines[] = json_encode($row, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
        }

        return $lines;
    }

    /**
     * @param array<mixed> $values names or fields, in any order
     */
    private function toSortedText(array $values): string
    {
        $lines = [];
        foreach ($values as $key => $value) {
            is_array($value) ? ksort($value) : $value = [$key => $value];
            $lines[] = json_encode($value, JSON_THROW_ON_ERROR);
        }
        sort($lines);

        return implode("\n", $lines);
    }

    /**
     * @return array{CriterionVisitor, SortClauseVisitor}
     */
    private function createFilterVisitors(): array
    {
        $builders = 'src/lib/Persistence/Legacy/Filter/';
        $criterionBuilders = new ArrayObject();
        $visitor = new CriterionVisitor($criterionBuilders);
        $criterionBuilders->exchangeArray($this->createAll(CriterionQueryBuilder::class, [
            $builders . 'CriterionQueryBuilder/*.php',
            $builders . 'CriterionQueryBuilder/*/*.php',
            $builders . 'CriterionQueryBuilder/*/*/*.php',
        ], [$visitor]));

        return [$visitor, new SortClauseVisitor($this->createAll(SortClauseQueryBuilder::class, [
            $builders . 'SortClauseQueryBuilder/*/*.php',
            $builders . 'SortClauseQueryBuilder/*/*/*.php',
        ]))];
    }

    /**
     * Creates every class in these files, as the container does.
     *
     * @template T of object
     *
     * @param class-string<T> $type
     * @param string[] $patterns
     * @param object[] $services
     *
     * @return T[]
     */
    private function createAll(
        string $type,
        array $patterns,
        array $services = []
    ): array {
        $common = $this->createServices();
        $sql = $this->getDatabaseConnection();
        $text = $common->transformationProcessor;
        $single = new FieldValue\Handler\Simple($sql, $text);
        $list = new FieldValue\Handler\Collection($sql, $text, ',');
        array_push(
            $services,
            $sql,
            $text,
            $common->languageHandler,
            $common->languageMaskGenerator,
            $common->contentTypeHandler,
            $common->converterRegistry,
            $common->fieldTypeService,
            $common->permissionResolver,
            new FieldValue\Converter(
                new FieldValue\HandlerRegistry([
                    'ibexa_author' => $list,
                    'ibexa_country' => $list,
                    'ibexa_object_relation_list' => $list,
                    'ibexa_selection' => new FieldValue\Handler\Collection($sql, $text, '-'),
                    'ibexa_keyword' => new FieldValue\Handler\Keyword($sql, $text, ','),
                    'ibexa_boolean' => $single,
                    'ibexa_date' => $single,
                    'ibexa_datetime' => $single,
                    'ibexa_email' => $single,
                    'ibexa_integer' => $single,
                    'ibexa_object_relation' => $single,
                    'ibexa_time' => $single,
                ]),
                new FieldValue\Handler\Composite($sql, $text)
            )
        );

        $objects = [];
        foreach ($patterns as $pattern) {
            $files = glob(self::getInstallationDir() . '/' . $pattern);
            self::assertNotEmpty($files, $pattern);
            foreach ($files as $file) {
                $path = substr($file, strlen(self::getInstallationDir() . '/src/lib/'), -strlen('.php'));
                /** @var class-string $class */
                $class = 'Ibexa\\Core\\' . strtr($path, '/', '\\');
                $reflection = new ReflectionClass($class);
                if (!$reflection->isInstantiable()) {
                    continue;
                }
                $object = $this->createObject($reflection, $services);
                self::assertInstanceOf($type, $object);
                $objects[] = $object;
            }
        }

        return $objects;
    }

    /**
     * @param ReflectionClass<object> $class
     * @param object[] $services
     */
    private function createObject(
        ReflectionClass $class,
        array $services
    ): object {
        $arguments = [];
        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(ReflectionNamedType::class, $type);
            $found = null;
            foreach ($services as $service) {
                if (is_a($service, $type->getName())) {
                    $found = $service;
                    break;
                }
            }
            if ($found === null && $parameter->isDefaultValueAvailable()) {
                break;
            }
            if ($found === null) {
                /** @var class-string $needed */
                $needed = $type->getName();
                $found = $this->createObject(new ReflectionClass($needed), $services);
            }
            $arguments[] = $found;
        }

        return $class->newInstanceArgs($arguments);
    }
}
