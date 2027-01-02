<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository;

use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Core\FieldType\Keyword\KeywordStorage\Gateway\DoctrineStorage;
use Ibexa\Core\FieldType\Keyword\Value;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\LostKeywords;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Exponential links the keywords of a field to all its versions, with 0 as the version. The rows are written here as it
 * writes them.
 */
final class KeywordsOfOlderVersionsTest extends RepositoryTestCase
{
    private const string LINKS = DoctrineStorage::KEYWORD_ATTRIBUTE_LINK_TABLE;

    private int $contentId;

    private int $fieldId;

    protected function setUp(): void
    {
        parent::setUp();

        $core = $this->getIbexaTestCore();
        $contentTypeService = $core->getContentTypeService();
        $typeCreate = $contentTypeService->newContentTypeCreateStruct('tagged');
        $typeCreate->mainLanguageCode = 'eng-GB';
        $typeCreate->names = ['eng-GB' => 'Tagged'];
        $typeCreate->addFieldDefinition($contentTypeService->newFieldDefinitionCreateStruct('tags', 'ibexa_keyword'));
        $contentTypeService->publishContentTypeDraft($contentTypeService->createContentType(
            $typeCreate,
            [$contentTypeService->loadContentTypeGroupByIdentifier('Content')]
        ));

        $contentService = $core->getContentService();
        $create = $contentService->newContentCreateStruct($contentTypeService->loadContentTypeByIdentifier('tagged'), 'eng-GB');
        $create->setField('tags', new Value(['apple', 'plum']));
        $content = $contentService->publishVersion($contentService->createContent(
            $create,
            [$core->getLocationService()->newLocationCreateStruct(self::CONTENT_TREE_ROOT_ID)]
        )->getVersionInfo());
        $this->contentId = $content->id;
        $field = $content->getField('tags');
        self::assertNotNull($field);
        $this->fieldId = (int)$field->id;
        $this->save(['apple', 'plum']);
        $this->save(['apple', 'plum']);

        $rows = $this->getStoredRows();
        $keywordIds = array_unique(array_column($this->findLinks(), 'keyword_id'));
        self::assertCount(2, $keywordIds);
        $rows->delete(self::LINKS, ['objectattribute_id' => $this->fieldId]);
        foreach ($keywordIds as $keywordId) {
            $rows->insert(self::LINKS, ['keyword_id' => (int)$keywordId, 'objectattribute_id' => $this->fieldId, 'version' => 0]);
        }
        self::assertSame(['apple', 'plum'], $this->load(1));
    }

    public function testOlderVersionsKeepTheirKeywords(): void
    {
        $this->save(['cherry', 'plum']);

        self::assertSame(['cherry', 'plum'], $this->load(4));
        foreach ([1, 2, 3] as $versionNo) {
            self::assertSame(['apple', 'plum'], $this->load($versionNo), "Version $versionNo");
        }
        $this->assertNothingToRepair();
    }

    public function testTheNextSaveAddsOnlyItsOwnLinks(): void
    {
        $this->save(['cherry']);
        // Two for all versions, two for each of the versions 1 to 3, and one for the new version
        self::assertCount(9, $this->findLinks());

        $this->save(['fig']);
        self::assertCount(10, $this->findLinks());
        self::assertSame(['cherry'], $this->load(4));
        self::assertSame(['fig'], $this->load(5));
        $this->assertNothingToRepair();
    }

    public function testAVersionWithoutKeywordsLeavesThoseOfTheOthers(): void
    {
        $this->save(['cherry']);
        $this->save([]);

        self::assertSame([], $this->load(5));
        self::assertSame(['cherry'], $this->load(4));
        self::assertSame(['apple', 'plum'], $this->load(1));
        self::assertNotContains(0, array_map(intval(...), array_column($this->findLinks(), 'version')));
        $this->assertNothingToRepair();
    }

    /**
     * An Exponential that knows no keywords of single versions links nothing for a version it makes.
     */
    public function testAVersionWithoutLinksOfItsOwnStillHasKeywords(): void
    {
        $content = $this->save(['cherry']);
        $this->getStoredRows()->delete(self::LINKS, [
            'objectattribute_id' => $this->fieldId,
            'version' => $content->getVersionInfo()->versionNo,
        ]);
        $cache = self::getContainer()->get('ibexa.cache_pool');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->clear();

        self::assertSame(['apple', 'plum'], $this->load(4));
    }

    public function testNothingIsLeftOfASaveThatIsTakenBack(): void
    {
        $before = $this->findLinks();
        $repository = $this->getIbexaTestCore()->getServiceByClassName(Repository::class);
        $repository->beginTransaction();
        $this->save(['cherry']);
        $repository->rollback();

        self::assertEquals($before, $this->findLinks());
    }

    /**
     * @param string[] $keywords
     */
    private function save(array $keywords): Content
    {
        $contentService = $this->getIbexaTestCore()->getContentService();
        $draft = $contentService->createContentDraft($contentService->loadContentInfo($this->contentId));
        $update = $contentService->newContentUpdateStruct();
        $update->setField('tags', new Value($keywords));

        return $contentService->publishVersion(
            $contentService->updateContent($draft->getVersionInfo(), $update)->getVersionInfo()
        );
    }

    /**
     * @return string[]
     */
    private function load(int $versionNo): array
    {
        $value = $this->getIbexaTestCore()->getContentService()
            ->loadContent($this->contentId, null, $versionNo)
            ->getFieldValue('tags');
        self::assertInstanceOf(Value::class, $value);
        $keywords = $value->values;
        sort($keywords);

        return $keywords;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findLinks(): array
    {
        return $this->getStoredRows()->find(self::LINKS, ['objectattribute_id' => $this->fieldId]);
    }

    private function assertNothingToRepair(): void
    {
        $connection = $this->getRawDatabaseConnection();
        // The command repairs SQL databases only
        if (MongoDbDriver::getUrl($connection) !== null) {
            return;
        }
        self::assertSame([], iterator_to_array((new LostKeywords($connection))->find(), false));
    }
}
