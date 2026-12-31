<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Contracts\Core\Repository\Values\Filter\Filter;
use Ibexa\Contracts\Test\Core\IbexaTestCore;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Reads what Exponential stores for languages from the 63rd on. The rows are written here as Exponential writes them,
 * because the platform refuses to save next to them.
 */
#[Group('sql')]
final class ExtraLanguagesReadingTest extends RepositoryTestCase
{
    private const int GSW = 1000000001;
    private const int NDS = 1000000003;

    private int $contentId;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->getIbexaTestCore()->getDoctrineConnection();
        $this->contentId = (int)$connection->fetchOne(
            'SELECT contentobject_id FROM ibexa_content_tree WHERE node_id = ?',
            [self::CONTENT_TREE_ROOT_ID]
        );
        $content = $connection->fetchAssociative(
            'SELECT current_version, content_type_id FROM ibexa_content WHERE id = ?',
            [$this->contentId]
        );
        self::assertIsArray($content);
        $version = (int)$content['current_version'];

        foreach ([[self::GSW, 'gsw-CH', 'Schwiizerdütsch'], [self::NDS, 'nds-DE', 'Plattdeutsch']] as [$id, $code, $name]) {
            $connection->insert(Gateway::LANGUAGE_TABLE, ['id' => $id, 'locale' => $code, 'name' => $name]);
            $connection->insert(Gateway::CONTENT_TABLE, [
                'contentobject_id' => $this->contentId,
                'version' => $version,
                'language_id' => $id,
                'is_edited' => $id === self::NDS ? 1 : 0,
            ]);
            $connection->insert(ContentGateway::CONTENT_NAME_TABLE, [
                'contentobject_id' => $this->contentId,
                'content_version' => $version,
                'content_translation' => $code,
                'real_translation' => $code,
                'language_id' => 0,
                'name' => 'Name ' . $code,
            ]);
            $connection->insert(Gateway::CONTENT_TYPE_TABLE, [
                'contentclass_id' => (int)$content['content_type_id'],
                'contentclass_version' => 0,
                'language_id' => $id,
                'name' => 'Type ' . $code,
            ]);
            foreach ([Gateway::OBJECT_STATE, Gateway::OBJECT_STATE_GROUP] as $ownerType) {
                $connection->insert(Gateway::OBJECT_STATE_TABLE, [
                    'owner_type' => $ownerType,
                    'owner_id' => $ownerType === Gateway::OBJECT_STATE ? 1 : 2,
                    'language_id' => $id,
                    'name' => 'State ' . $code,
                ]);
            }

            $fields = $connection->fetchAllAssociative(
                'SELECT * FROM ibexa_content_field WHERE contentobject_id = ? AND version = ? AND language_id > 0',
                [$this->contentId, $version]
            );
            foreach ($fields as $field) {
                // Far from the next numbers of the sequence on PostgreSQL
                $field['id'] = 1000 + (int)$connection->fetchOne('SELECT MAX(id) FROM ibexa_content_field');
                $field['language_id'] = 0;
                $field['language_code'] = $code;
                if ($field['data_type_string'] === 'ibexa_string') {
                    $field['data_text'] = 'Text ' . $code;
                }
                $connection->insert('ibexa_content_field', $field);
            }
        }
    }

    public function testLanguages(): void
    {
        $this->setState(ExtraLanguagesGuard::STATE_ENABLED);
        $languageService = $this->getIbexaTestCore()->getLanguageService();

        $languages = [];
        foreach ($languageService->loadLanguages() as $language) {
            $languages[$language->getLanguageCode()] = $language->getId();
        }
        self::assertGreaterThan(2, count($languages));
        self::assertSame(self::GSW, $languages['gsw-CH']);
        self::assertSame(self::NDS, $languages['nds-DE']);

        self::assertSame('Plattdeutsch', $languageService->loadLanguage('nds-DE')->getName());
        self::assertSame('gsw-CH', $languageService->loadLanguageById(self::GSW)->getLanguageCode());
        self::assertCount(2, [...$languageService->loadLanguageListByCode(['eng-GB', 'gsw-CH'])]);
        self::assertCount(2, [...$languageService->loadLanguageListById([$languages['eng-GB'], self::GSW])]);
    }

    public function testContent(): void
    {
        $this->setState(ExtraLanguagesGuard::STATE_ENABLED);
        $contentService = $this->getIbexaTestCore()->getContentService();

        $this->assertContent($contentService->loadContent($this->contentId));
        $contentInfo = $contentService->loadContentInfo($this->contentId);
        foreach ($contentService->loadContentListByContentInfo([$contentInfo]) as $contentId => $content) {
            self::assertSame($this->contentId, $contentId);
            $this->assertContent($content);
        }
        self::assertContains('gsw-CH', $contentService->loadVersionInfo($contentInfo)->languageCodes);
        $versions = [...$contentService->loadVersions($contentInfo)];
        self::assertNotEmpty($versions);
        self::assertContains('gsw-CH', $versions[array_key_last($versions)]->languageCodes);

        $inOneLanguage = $contentService->loadContent($this->contentId, ['gsw-CH'], null, false);
        self::assertSame(['gsw-CH'], array_values(array_unique(array_map(
            static fn ($field): string => $field->languageCode,
            [...$inOneLanguage->getFields()]
        ))));
        self::assertSame('Text gsw-CH', (string)$inOneLanguage->getFieldValue('name', 'gsw-CH'));
    }

    public function testFilter(): void
    {
        $this->setState(ExtraLanguagesGuard::STATE_ENABLED);

        $found = $this->getIbexaTestCore()->getContentService()->find(
            new Filter(new Criterion\ContentId($this->contentId))
        );
        $contents = [...$found];
        self::assertCount(1, $contents);
        $this->assertContent($contents[0]);
    }

    /**
     * As on a database that was upgraded over the years. The temporary table takes the place of the real one.
     */
    public function testTablesWithDifferentCollations(): void
    {
        $connection = $this->getIbexaTestCore()->getDoctrineConnection();
        if (!$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('Only MySQL and MariaDB refuse to compare texts with different collations.');
        }
        $this->setState(ExtraLanguagesGuard::STATE_ENABLED);
        $languages = $connection->fetchAllAssociative('SELECT * FROM ' . Gateway::LANGUAGE_TABLE);
        $collations = array_unique([
            'utf8mb4_general_ci',
            'utf8mb4_unicode_ci',
            'utf8mb4_unicode_520_ci',
            (string)$connection->fetchOne(
                "SELECT default_collate_name FROM information_schema.character_sets WHERE character_set_name = 'utf8mb4'"
            ),
        ]);

        foreach ($collations as $collation) {
            $connection->executeStatement(sprintf(
                'CREATE TEMPORARY TABLE %s (id BIGINT PRIMARY KEY, disabled INT, locale VARCHAR(20), name VARCHAR(255))'
                . ' DEFAULT CHARACTER SET utf8mb4 COLLATE %s',
                Gateway::LANGUAGE_TABLE,
                $collation
            ));
            try {
                foreach ($languages as $language) {
                    $connection->insert(Gateway::LANGUAGE_TABLE, $language);
                }
                $this->clearCache();
                $contentService = $this->getIbexaTestCore()->getContentService();
                $this->assertContent($contentService->loadContent($this->contentId));
                $contents = [...$contentService->find(new Filter(new Criterion\ContentId($this->contentId)))];
                self::assertCount(1, $contents, $collation);
                $this->assertContent($contents[0]);
            } finally {
                $connection->executeStatement('DROP TEMPORARY TABLE ' . Gateway::LANGUAGE_TABLE);
            }
        }
    }

    /**
     * A language without a bit has no place in the comparison: the languages next to it keep theirs.
     */
    public function testSearchKeepsTheOrderOfTheOtherLanguages(): void
    {
        $this->createFolder(['eng-US' => 'B', 'ger-DE' => 'X']);
        $this->createFolder(['eng-US' => 'A', 'ger-DE' => 'Y']);
        $this->setState(ExtraLanguagesGuard::STATE_ENABLED);
        // As in the next process: this one has the answer from before in its memory
        self::ensureKernelShutdown();
        $testCore = new IbexaTestCore(self::getContainer());
        $testCore->setAdministratorUser();
        $searchService = $testCore->getSearchService();

        $query = new Query([
            'filter' => new Criterion\Field('name', Criterion\Operator::IN, ['A', 'B', 'X', 'Y']),
            'sortClauses' => [new SortClause\Field('folder', 'name')],
        ]);
        $find = static fn (array $languages): array => array_map(
            static fn ($hit): ?string => $hit->valueObject instanceof Content ? $hit->valueObject->getName('eng-US') : null,
            $searchService->findContent($query, ['languages' => $languages, 'useAlwaysAvailable' => false])->searchHits
        );

        self::assertSame(['A', 'B'], $find(['eng-US', 'ger-DE']));
        self::assertSame(['B', 'A'], $find(['ger-DE', 'eng-US']));
        foreach ([['gsw-CH', 'ger-DE', 'eng-US'], ['ger-DE', 'gsw-CH', 'eng-US'], ['ger-DE', 'eng-US', 'gsw-CH']] as $languages) {
            self::assertSame(['B', 'A'], $find($languages), implode(', ', $languages));
        }
    }

    /**
     * Exponential does not add a code twice. Should a database have it all the same, the language with a bit counts.
     */
    public function testACodeInBothTablesIsOneLanguage(): void
    {
        $connection = $this->getIbexaTestCore()->getDoctrineConnection();
        $languageService = $this->getIbexaTestCore()->getLanguageService();
        $contentService = $this->getIbexaTestCore()->getContentService();
        $contentInfo = $contentService->loadContentInfo($this->contentId);
        $code = $contentInfo->mainLanguageCode;
        $id = $languageService->loadLanguage($code)->id;
        $connection->insert(Gateway::LANGUAGE_TABLE, ['id' => 1000000005, 'locale' => $code, 'name' => 'Twice']);
        $connection->insert(Gateway::CONTENT_TABLE, [
            'contentobject_id' => $this->contentId,
            'version' => $contentInfo->currentVersionNo,
            'language_id' => 1000000005,
        ]);
        $this->setState(ExtraLanguagesGuard::STATE_ENABLED);
        self::ensureKernelShutdown();
        $testCore = new IbexaTestCore(self::getContainer());
        $testCore->setAdministratorUser();
        $contentService = $testCore->getContentService();

        $ids = [];
        foreach ($testCore->getLanguageService()->loadLanguages() as $language) {
            $ids[$language->languageCode][] = $language->id;
        }
        self::assertSame([$id], $ids[$code]);

        $filter = (new Filter())->withCriterion(new Criterion\ContentId($this->contentId));
        $versions = [
            $contentService->loadVersionInfo($contentInfo),
            $contentService->loadContent($this->contentId)->getVersionInfo(),
        ];
        foreach ($contentService->find($filter) as $content) {
            $versions[] = $content->getVersionInfo();
        }
        self::assertCount(3, $versions);
        foreach ($versions as $version) {
            $codes = [...$version->languageCodes];
            self::assertContains('gsw-CH', $codes);
            self::assertSame(array_unique($codes), $codes);
        }
    }

    public function testContentTypeAndStates(): void
    {
        $this->setState(ExtraLanguagesGuard::STATE_ENABLED);
        $core = $this->getIbexaTestCore();

        $contentInfo = $core->getContentService()->loadContentInfo($this->contentId);
        $contentType = $core->getContentTypeService()->loadContentType($contentInfo->contentTypeId);
        self::assertContains('gsw-CH', $contentType->languageCodes);
        self::assertSame('Type gsw-CH', $contentType->getName('gsw-CH'));

        $objectStateService = $core->getObjectStateService();
        $group = $objectStateService->loadObjectStateGroup(2);
        self::assertContains('nds-DE', $group->languageCodes);
        self::assertSame('State nds-DE', $group->getName('nds-DE'));
        $states = [...$objectStateService->loadObjectStates($group)];
        self::assertContains('gsw-CH', $states[0]->languageCodes);
        self::assertSame('State gsw-CH', $states[0]->getName('gsw-CH'));
        self::assertSame('State gsw-CH', $objectStateService->loadObjectState(1)->getName('gsw-CH'));
    }

    /**
     * Without the state in the database nothing asks for the tables, whatever is in them.
     */
    #[TestWith([null])]
    #[TestWith(['disabled'])]
    public function testNothingChangesWithoutTheState(?string $state): void
    {
        $this->setState($state);
        $core = $this->getIbexaTestCore();

        foreach ($core->getLanguageService()->loadLanguages() as $language) {
            self::assertLessThan(self::GSW, $language->getId());
        }
        $content = $core->getContentService()->loadContent($this->contentId);
        self::assertNotContains('gsw-CH', $content->getVersionInfo()->languageCodes);
        foreach ($content->getFields() as $field) {
            self::assertNotSame('gsw-CH', $field->languageCode);
        }
    }

    private function assertContent(Content $content): void
    {
        $versionInfo = $content->getVersionInfo();
        self::assertSame(['gsw-CH', 'nds-DE'], array_slice([...$versionInfo->languageCodes], -2));
        self::assertSame('nds-DE', $versionInfo->initialLanguageCode);
        self::assertSame('Name gsw-CH', $versionInfo->getName('gsw-CH'));
        self::assertSame('Text nds-DE', (string)$content->getFieldValue('name', 'nds-DE'));
        self::assertNotContains($versionInfo->getContentInfo()->getMainLanguageCode(), ['gsw-CH', 'nds-DE']);
    }

    private function setState(?string $state): void
    {
        $connection = $this->getIbexaTestCore()->getDoctrineConnection();
        if ($state !== null) {
            $connection->insert('ibexa_site_data', ['name' => ExtraLanguagesGuard::STATE_NAME, 'value' => $state]);
        }

        // The kernel is new for every test, a cache on disk or in Redis is not
        $this->clearCache();
    }

    private function clearCache(): void
    {
        $cache = self::getContainer()->get('ibexa.cache_pool');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->clear();
    }
}
