<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository\ExtraLanguages;

use Ibexa\Contracts\Core\Persistence\Content\MetadataUpdateStruct;
use Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;

/**
 * Saves content, content types, object states and languages where Exponential keeps more than 62 languages, and compares the rows
 * with the form in which Exponential writes them.
 */
final class SavingTest extends ExtraLanguagesTestCase
{
    private const int GSW = 1000000001;
    private const int ITA = 1000000003;

    public function testDraftForAnExtraLanguage(): void
    {
        $service = $this->getRepository()->getContentService();
        $gsw = $this->getRepository()->getContentLanguageService()->loadLanguage('gsw-CH');
        $before = $this->getContentRows(700002);
        $draft = $service->createContentDraft($service->loadContentInfo(700002), null, null, $gsw);

        self::assertSame('gsw-CH', $draft->getVersionInfo()->initialLanguageCode);
        self::assertSame([[2, self::GSW, 1], [3, self::GSW, 1]], $this->getTranslationRows(700002, 2));
        self::assertEquals(
            [['initial_language_id' => 2, 'language_mask' => 3]],
            $this->fetch('SELECT initial_language_id, language_mask FROM ibexa_content_version WHERE contentobject_id = 700002 AND version = 3')
        );

        $update = $service->newContentUpdateStruct();
        $update->initialLanguageCode = 'ita-IT';
        $update->setField('name', 'Importazione', 'ita-IT');
        $draft = $service->updateContent($draft->getVersionInfo(), $update);
        self::assertSame('Importazione', (string)$draft->getFieldValue('name', 'ita-IT'));
        self::assertSame('Importiert', (string)$draft->getFieldValue('name', 'gsw-CH'));
        self::assertSame(
            [[2, self::GSW, 1], [3, self::GSW, 0], [3, self::ITA, 1]],
            $this->getTranslationRows(700002, 2)
        );
        self::assertEquals(
            [['initial_language_id' => 2, 'language_mask' => 3]],
            $this->fetch('SELECT initial_language_id, language_mask FROM ibexa_content_version WHERE contentobject_id = 700002 AND version = 3')
        );
        $this->assertLanguageIdsFitToCodes(700002);
        // The versions that were there before are the same
        self::assertEquals($before, $this->getContentRows(700002, 2));

        $draft = $service->deleteTranslationFromDraft($draft->getVersionInfo(), 'ita-IT');
        self::assertSame(['eng-GB', 'gsw-CH'], $this->sort($draft->getVersionInfo()->languageCodes));
        self::assertSame([[2, self::GSW, 1], [3, self::GSW, 0]], $this->getTranslationRows(700002, 2));
        $service->deleteVersion($draft->getVersionInfo());
        self::assertEquals($before, $this->getContentRows(700002));
    }

    public function testPublishAndRemoveTranslation(): void
    {
        // In the rows of the fixture, the first version is still a published one
        $this->getConnection()->update('ibexa_content_version', ['status' => 3], ['contentobject_id' => 700002, 'version' => 1]);
        $handler = $this->getContentHandler();
        $draft = $handler->createDraftFromVersion(700002, 2, 14, 'gsw-CH');
        $published = $handler->publish(700002, $draft->versionInfo->versionNo, new MetadataUpdateStruct([
            'modificationDate' => 1798700000,
            'publicationDate' => 1798700000,
        ]));
        self::assertSame(['eng-GB', 'gsw-CH'], $this->sort($published->versionInfo->languageCodes));
        self::assertSame(['eng-GB' => 'Import', 'gsw-CH' => 'Importiert'], $this->sortKeys($published->versionInfo->names));
        self::assertEquals(
            [['current_version' => 3, 'initial_language_id' => 2, 'language_mask' => 3, 'name' => 'Import']],
            $this->fetch('SELECT current_version, initial_language_id, language_mask, name FROM ibexa_content WHERE id = 700002')
        );

        foreach ([false, true] as $isAlwaysAvailable) {
            $handler->updateMetadata(700002, new MetadataUpdateStruct(['alwaysAvailable' => $isAlwaysAvailable]));
            self::assertSame($isAlwaysAvailable, $handler->loadContentInfo(700002)->alwaysAvailable);
            $this->assertLanguageIdsFitToCodes(700002);
        }

        $handler->deleteTranslationFromContent(700002, 'gsw-CH');
        self::assertSame(['eng-GB'], $handler->load(700002)->versionInfo->languageCodes);
        self::assertSame([], $this->getTranslationRows(700002));
        self::assertEquals([['number' => 0]], $this->fetch(
            "SELECT COUNT(*) AS number FROM ibexa_content_field WHERE contentobject_id = 700002 AND language_code = 'gsw-CH'"
        ));
        self::assertEquals([['number' => 0]], $this->fetch(
            "SELECT COUNT(*) AS number FROM ibexa_content_name WHERE contentobject_id = 700002 AND content_translation = 'gsw-CH'"
        ));
        self::assertEquals([['number' => 0]], $this->fetch(
            'SELECT COUNT(*) AS number FROM ibexa_content_version WHERE contentobject_id = 700002 AND initial_language_id <> 2'
        ));
        self::assertNotSame([], $this->getTranslationRows(700001));
    }

    public function testCopyAndDeleteContent(): void
    {
        $handler = $this->getContentHandler();
        $before = $this->getContentRows(700001);
        $rows = $this->getTranslationRows(700001);
        self::assertContains([2, self::GSW, 1], $rows);

        $copy = $handler->copy(700001);
        $copyId = $copy->versionInfo->contentInfo->id;
        self::assertSame($rows, $this->getTranslationRows($copyId));
        self::assertEquals(
            $this->fetch('SELECT version, initial_language_id FROM ibexa_content_version WHERE contentobject_id = 700001 ORDER BY version'),
            $this->fetch('SELECT version, initial_language_id FROM ibexa_content_version WHERE contentobject_id = ' . $copyId . ' ORDER BY version')
        );
        $this->assertLanguageIdsFitToCodes($copyId);

        $handler->deleteContent($copyId);
        self::assertSame([], $this->getTranslationRows($copyId));
        self::assertEquals($before, $this->getContentRows(700001));
        self::assertSame($rows, $this->getTranslationRows(700001));
    }

    public function testAnExtraLanguageIsNotTheMainOneOfContent(): void
    {
        $service = $this->getRepository()->getContentService();
        $before = $this->fetch('SELECT * FROM ibexa_content ORDER BY id');
        $update = new MetadataUpdateStruct(['mainLanguageId' => self::GSW]);
        try {
            $this->getContentHandler()->updateMetadata(700002, $update);
            self::fail('Not refused');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('gsw-CH cannot be the main language of the content item', $e->getMessage());
        }

        $create = $service->newContentCreateStruct(
            $this->getRepository()->getContentTypeService()->loadContentTypeByIdentifier('folder'),
            'gsw-CH'
        );
        $create->setField('name', 'Hoi');
        try {
            $service->createContent($create);
            self::fail('Not refused');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('gsw-CH cannot be the main language of the content item', $e->getMessage());
        }
        self::assertEquals($before, $this->fetch('SELECT * FROM ibexa_content ORDER BY id'));
    }

    public function testContentType(): void
    {
        $service = $this->getRepository()->getContentTypeService();
        $folder = $service->loadContentTypeByIdentifier('folder');
        $before = $this->fetch('SELECT language_mask, initial_language_id FROM ibexa_content_type WHERE id = 1 AND status = 0');
        $namesBefore = $this->fetch('SELECT * FROM ibexa_content_type_name WHERE content_type_id = 1');

        $draft = $service->createContentTypeDraft($folder);
        self::assertSame([[0, self::GSW], [1, self::GSW]], $this->getTypeRows(1));
        $update = $service->newContentTypeUpdateStruct();
        $update->names = $draft->getNames();
        $update->names['ita-IT'] = 'Cartella';
        $service->updateContentTypeDraft($draft, $update);
        self::assertSame([[0, self::GSW], [1, self::GSW], [1, self::ITA]], $this->getTypeRows(1));

        $service->publishContentTypeDraft($service->loadContentTypeDraft(1));
        $folder = $service->loadContentTypeByIdentifier('folder');
        self::assertSame('Cartella', $folder->getName('ita-IT'));
        self::assertSame('Ordner uf Schwiizerdütsch', $folder->getName('gsw-CH'));
        self::assertSame([[0, self::GSW], [0, self::ITA]], $this->getTypeRows(1));
        self::assertEquals(
            $before,
            $this->fetch('SELECT language_mask, initial_language_id FROM ibexa_content_type WHERE id = 1 AND status = 0')
        );
        self::assertEquals($namesBefore, $this->fetch('SELECT * FROM ibexa_content_type_name WHERE content_type_id = 1'));

        $copy = $service->copyContentType($folder);
        self::assertSame('Cartella', $copy->getName('ita-IT'));
        self::assertSame([[0, self::GSW], [0, self::ITA]], $this->getTypeRows($copy->id));

        $draft = $service->createContentTypeDraft($copy);
        $draft = $service->removeContentTypeTranslation($draft, 'ita-IT');
        self::assertNull($draft->getNames()['ita-IT'] ?? null);
        $service->publishContentTypeDraft($draft);
        self::assertSame([[0, self::GSW]], $this->getTypeRows($copy->id));

        $service->deleteContentType($service->loadContentType($copy->id));
        self::assertSame([], $this->getTypeRows($copy->id));
        self::assertSame([[0, self::GSW], [0, self::ITA]], $this->getTypeRows(1));
    }

    public function testNamesOfFieldsAreKept(): void
    {
        $service = $this->getRepository()->getContentTypeService();
        $draft = $service->createContentTypeDraft($service->loadContentTypeByIdentifier('folder'));
        $field = $draft->getFieldDefinition('name');
        self::assertNotNull($field);
        $update = $service->newFieldDefinitionUpdateStruct();
        $update->names = $field->getNames() + ['gsw-CH' => 'Name uf Schwiizerdütsch'];
        $service->updateFieldDefinition($draft, $field, $update);
        $service->publishContentTypeDraft($service->loadContentTypeDraft(1));

        $field = $service->loadContentTypeByIdentifier('folder')->getFieldDefinition('name');
        self::assertSame('Name uf Schwiizerdütsch', $field?->getName('gsw-CH'));
        self::assertSame(
            [],
            $this->fetch('SELECT * FROM ibexa_content_type_field_definition_ml WHERE language_id NOT IN (SELECT id FROM ibexa_content_language)')
        );
    }

    public function testObjectStates(): void
    {
        $service = $this->getRepository()->getObjectStateService();
        $create = $service->newObjectStateGroupCreateStruct('stage');
        $create->defaultLanguageCode = 'eng-GB';
        $create->names = ['eng-GB' => 'Stage', 'gsw-CH' => 'Stand'];
        $create->descriptions = ['gsw-CH' => 'Text'];
        $group = $service->createObjectStateGroup($create);
        self::assertSame('Stand', $service->loadObjectStateGroup($group->id)->getName('gsw-CH'));
        self::assertSame([[self::GSW, 'Stand', 'Text']], $this->getStateRows(2, $group->id));
        self::assertEquals(
            [['language_mask' => 3]],
            $this->fetch('SELECT language_mask FROM ibexa_object_state_group WHERE id = ' . $group->id)
        );
        self::assertCount(
            1,
            $this->fetch('SELECT * FROM ibexa_object_state_group_language WHERE contentobject_state_group_id = ' . $group->id)
        );

        $create = $service->newObjectStateCreateStruct('new');
        $create->defaultLanguageCode = 'eng-GB';
        $create->names = ['eng-GB' => 'New', 'gsw-CH' => 'Nöi', 'ita-IT' => 'Nuovo'];
        $state = $service->createObjectState($group, $create);
        self::assertSame([[self::GSW, 'Nöi', ''], [self::ITA, 'Nuovo', '']], $this->getStateRows(1, $state->id));

        $update = $service->newObjectStateUpdateStruct();
        $update->names = ['eng-GB' => 'New', 'gsw-CH' => 'Frisch'];
        $state = $service->updateObjectState($service->loadObjectState($state->id), $update);
        self::assertSame('Frisch', $state->getName('gsw-CH'));
        self::assertSame([[self::GSW, 'Frisch', '']], $this->getStateRows(1, $state->id));

        $service->deleteObjectState($state);
        self::assertSame([], $this->getStateRows(1, $state->id));
        $service->deleteObjectStateGroup($service->loadObjectStateGroup($group->id));
        self::assertSame([], $this->getStateRows(2, $group->id));
        self::assertCount(1, $this->getStateRows(2, 700001));
    }

    public function testAnExtraLanguageIsNotTheMainOne(): void
    {
        $service = $this->getRepository()->getObjectStateService();
        $create = $service->newObjectStateGroupCreateStruct('stage');
        $create->defaultLanguageCode = 'gsw-CH';
        $create->names = ['gsw-CH' => 'Stand'];
        $groups = $this->fetch('SELECT id FROM ibexa_object_state_group');

        try {
            $service->createObjectStateGroup($create);
            self::fail('Not refused');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('gsw-CH cannot be the main language', $e->getMessage());
        }
        self::assertEquals($groups, $this->fetch('SELECT id FROM ibexa_object_state_group'));
    }

    public function testLanguages(): void
    {
        $service = $this->getRepository()->getContentLanguageService();
        $this->fillPlaces();

        $create = $service->newLanguageCreateStruct();
        $create->languageCode = 'nds-DE';
        $create->name = 'Plattdeutsch';
        $language = $service->createLanguage($create);
        self::assertSame(1000000005, $language->id);
        self::assertSame(1000000005, $service->loadLanguage('nds-DE')->id);
        self::assertSame('Platt', $service->updateLanguageName($language, 'Platt')->name);
        self::assertFalse($service->disableLanguage($language)->enabled);
        $service->deleteLanguage($language);

        // The id is not given again, and a language in use stays
        self::assertSame(1000000007, $service->createLanguage($create)->id);
        $this->expectException(InvalidArgumentException::class);
        $service->deleteLanguage($service->loadLanguage('gsw-CH'));
    }

    /**
     * The list of languages has been read before each change, as in a process that runs long.
     */
    public function testAChangedLanguageIsKnownAtOnce(): void
    {
        $this->fillPlaces();
        $languages = $this->getRepository()->getContentLanguageService();
        $types = $this->getRepository()->getContentTypeService();
        self::assertSame([[0, self::GSW]], $this->getTypeRows(1));
        self::assertNull($types->loadContentTypeByIdentifier('folder')->getName('nds-DE'));

        $create = $languages->newLanguageCreateStruct();
        $create->languageCode = 'nds-DE';
        $create->name = 'Plattdeutsch';
        $language = $languages->createLanguage($create);
        self::assertContains('nds-DE', $this->getLanguageCodes());

        $draft = $types->createContentTypeDraft($types->loadContentTypeByIdentifier('folder'));
        $update = $types->newContentTypeUpdateStruct();
        $update->names = ['nds-DE' => 'Mapp'] + $draft->getNames();
        $types->updateContentTypeDraft($draft, $update);
        self::assertContains([1, $language->id], $this->getTypeRows(1));
        self::assertSame('Mapp', $types->loadContentTypeDraft(1)->getName('nds-DE'));
        $types->deleteContentType($types->loadContentTypeDraft(1));

        $languages->updateLanguageName($language, 'Platt');
        self::assertSame('Platt', $languages->loadLanguage('nds-DE')->name);
        self::assertSame('Platt', $languages->loadLanguageById($language->id)->name);

        $languages->deleteLanguage($language);
        self::assertNotContains('nds-DE', $this->getLanguageCodes());
        $this->expectException(NotFoundException::class);
        $languages->loadLanguage('nds-DE');
    }

    /**
     * @return string[]
     */
    private function getLanguageCodes(): array
    {
        $codes = [];
        foreach ($this->getRepository()->getContentLanguageService()->loadLanguages() as $language) {
            $codes[] = $language->languageCode;
        }

        return $codes;
    }

    /**
     * Gives every place of the mask to a language, so that the next one gets a number of its own.
     */
    private function fillPlaces(): void
    {
        $existing = array_map('intval', $this->getConnection()->fetchFirstColumn('SELECT id FROM ibexa_content_language'));
        for ($bit = 1; $bit <= 62; ++$bit) {
            if (!in_array(1 << $bit, $existing, true)) {
                $this->getConnection()->insert(
                    'ibexa_content_language',
                    ['id' => 1 << $bit, 'locale' => sprintf('l%02d-XX', $bit), 'name' => 'Language ' . $bit, 'disabled' => 0]
                );
            }
        }
    }

    /**
     * @return list<array{int, int, int}> version, language and whether the version was made for it
     */
    private function getTranslationRows(
        int $contentId,
        int $fromVersion = 1
    ): array {
        return array_map(
            static fn (array $row): array => [(int)$row['version'], (int)$row['language_id'], (int)$row['is_edited']],
            $this->fetch(sprintf(
                'SELECT version, language_id, is_edited FROM exp_content_translation WHERE contentobject_id = %d'
                . ' AND version >= %d ORDER BY version, language_id',
                $contentId,
                $fromVersion
            ))
        );
    }

    /**
     * @return array<string, list<array<string, mixed>>> the rows of a content item in all its versions up to the given one
     */
    private function getContentRows(
        int $contentId,
        int $toVersion = 1000
    ): array {
        $rows = [];
        foreach ([
            'ibexa_content_version' => ['version', 'version'],
            'ibexa_content_field' => ['version', 'version, id'],
            'ibexa_content_name' => ['content_version', 'content_version, content_translation'],
            'exp_content_translation' => ['version', 'version, language_id'],
        ] as $table => [$column, $order]) {
            $rows[$table] = $this->fetch(sprintf(
                'SELECT * FROM %s WHERE contentobject_id = %d AND %s <= %d ORDER BY %s',
                $table,
                $contentId,
                $column,
                $toVersion,
                $order
            ));
        }

        return $rows;
    }

    /**
     * The rows in an extra language have 0, whatever else was saved, and the others the bit of their language.
     */
    private function assertLanguageIdsFitToCodes(int $contentId): void
    {
        foreach (['ibexa_content_field' => 'language_code', 'ibexa_content_name' => 'content_translation'] as $table => $column) {
            $rows = $this->fetch(sprintf(
                'SELECT DISTINCT %s AS code, language_id FROM %s WHERE contentobject_id = %d',
                $column,
                $table,
                $contentId
            ));
            self::assertNotSame([], $rows);
            foreach ($rows as $row) {
                $expected = $row['code'] === 'eng-GB' ? 2 : 0;
                self::assertSame($expected, (int)$row['language_id'] & ($expected === 0 ? -1 : ~1), $table . ' ' . $row['code']);
            }
        }
    }

    /**
     * @param string[] $values
     *
     * @return list<string>
     */
    private function sort(array $values): array
    {
        sort($values);

        return $values;
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    private function sortKeys(array $values): array
    {
        ksort($values);

        return $values;
    }

    /**
     * @return list<array{int, int}> version and language of each name
     */
    private function getTypeRows(int $contentTypeId): array
    {
        return array_map(
            static fn (array $row): array => [(int)$row['contentclass_version'], (int)$row['language_id']],
            $this->fetch(
                'SELECT contentclass_version, language_id FROM exp_class_translation WHERE contentclass_id = '
                . $contentTypeId . ' ORDER BY contentclass_version, language_id'
            )
        );
    }

    /**
     * @return list<array{int, string, string}> language, name and description
     */
    private function getStateRows(
        int $ownerType,
        int $ownerId
    ): array {
        return array_map(
            static fn (array $row): array => [(int)$row['language_id'], (string)$row['name'], (string)$row['description']],
            $this->fetch(sprintf(
                'SELECT language_id, name, description FROM exp_state_translation WHERE owner_type = %d AND owner_id = %d'
                . ' ORDER BY language_id',
                $ownerType,
                $ownerId
            ))
        );
    }
}
