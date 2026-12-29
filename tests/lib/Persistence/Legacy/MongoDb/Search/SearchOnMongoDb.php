<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Contracts\Core\Repository\FieldType;
use Ibexa\Contracts\Core\Repository\FieldTypeService;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Core\FieldType\FieldTypeAliasResolverInterface;
use Ibexa\Core\FieldType\TextLine\Value as TextLineValue;
use Ibexa\Core\Persistence\Legacy\Content\Location\Mapper as LocationMapper;
use Ibexa\Core\Persistence\Legacy\Content\Mapper as ContentMapper;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Repository\Values\User\UserReference;
use Ibexa\Core\Search\Common\FieldRegistry;
use Ibexa\Core\Search\Legacy\Content\Gateway\MongoDb as ContentGateway;
use Ibexa\Core\Search\Legacy\Content\Handler;
use Ibexa\Core\Search\Legacy\Content\Location\Gateway\MongoDb as LocationGateway;
use Ibexa\Core\Search\Legacy\Content\Mapper\FullTextMapper;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Gateway\MongoDb as WordIndexer;
use Ibexa\Tests\Core\Persistence\Legacy\Content\LanguageAwareTestCase;
use Ibexa\Tests\Core\Persistence\Legacy\MongoDb\MongoDbDatabase;

/**
 * Lets the tests of the search on SQL run on MongoDB. The tests only read, so the data is copied once per class.
 */
trait SearchOnMongoDb
{
    private static ?Storage $storage = null;

    public static function setUpBeforeClass(): void
    {
        self::$storage = null;
    }

    protected function setUp(): void
    {
        if (MongoDbDatabase::getUrl() === null) {
            self::markTestSkipped('The environment variable MONGODB_URL names no server');
        }
        if (self::$storage === null) {
            LanguageAwareTestCase::setUp();
            $this->insertDatabaseFixture(__DIR__ . '/../../../../Search/Legacy/_fixtures/full_dump.php');
            $this->addSqlRows();
            MongoDbDatabase::useSchemaOfExponential($this->getDatabaseConnection());
            self::$storage = MongoDbDatabase::fill($this->getDatabaseConnection());
        }
    }

    protected function getFieldTypeAliasResolver(): FieldTypeAliasResolverInterface
    {
        return MongoDbDatabase::createFieldTypeAliasResolver();
    }

    /**
     * More data for the tests of a class.
     */
    protected function addSqlRows(): void {}

    /**
     * How many items the search takes for few. Large results are searched in other ways.
     */
    protected function getFew(): int
    {
        return 2000;
    }

    protected function createServices(): SearchServices
    {
        self::assertNotNull(self::$storage);
        $fieldType = self::createStub(FieldType::class);
        $fieldType->method('getEmptyValue')->willReturn(new TextLineValue());
        $fieldTypeService = self::createStub(FieldTypeService::class);
        $fieldTypeService->method('getFieldType')->willReturn($fieldType);
        $permissionResolver = self::createStub(PermissionResolver::class);
        $permissionResolver->method('getCurrentUserReference')->willReturn(new UserReference(14));

        return new SearchServices(
            self::$storage,
            $this->getLanguageHandler(),
            $this->getLanguageMaskGenerator(),
            $this->getContentTypeHandler(),
            $this->getConverterRegistry(),
            $this->getDefinitionBasedTransformationProcessor(),
            $fieldTypeService,
            $permissionResolver,
            $this->getFullTextSearchConfiguration()
        );
    }

    /**
     * @param array<string, mixed> $fullTextSearchConfiguration
     */
    protected function createSearchHandler(
        ContentMapper $contentMapper,
        LocationMapper $locationMapper,
        array $fullTextSearchConfiguration
    ): Handler {
        $services = $this->createServices();
        $services = new SearchServices(
            $services->storage,
            $services->languageHandler,
            $services->languageMaskGenerator,
            $services->contentTypeHandler,
            $services->converterRegistry,
            $services->transformationProcessor,
            $services->fieldTypeService,
            $services->permissionResolver,
            $fullTextSearchConfiguration + $services->fullTextConfiguration
        );
        $finder = $services->createFinder($this->getFew());

        return new Handler(
            new ContentGateway($services->storage, $finder, $services->languageMaskGenerator),
            new LocationGateway($services->storage, $finder, $services->languageMaskGenerator),
            new WordIndexer(
                $services->storage,
                $services->transformationProcessor,
                $services->languageMaskGenerator,
                $services->fullTextConfiguration
            ),
            $contentMapper,
            $locationMapper,
            $services->languageHandler,
            new FullTextMapper(self::createStub(FieldRegistry::class), $services->contentTypeHandler)
        );
    }
}
