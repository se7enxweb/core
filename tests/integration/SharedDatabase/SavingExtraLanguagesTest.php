<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Core\Repository\Values\User\UserReference;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Saves content types, object states and languages where Exponential keeps more than 62 languages, and compares the rows
 * with the form in which Exponential writes them.
 */
final class SavingExtraLanguagesTest extends KernelTestCase
{
    private const int GSW = 1000000001;
    private const int ITA = 1000000003;

    protected static function getKernelClass(): string
    {
        return SavingTestKernel::class;
    }

    protected function setUp(): void
    {
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory === '') {
            self::markTestSkipped('Set EXPONENTIAL_DIR to a checkout of se7enxweb/exponential.');
        }

        self::bootKernel();
        (new ExponentialDatabase($this->getConnection(), $directory))->create();
        /** @var array<string, list<array<string, int|float|string|null>>> $tables */
        $tables = require __DIR__ . '/_fixtures/extra_languages.php';
        foreach ($tables as $table => $rows) {
            foreach ($rows as $row) {
                $this->getConnection()->insert($table, $row);
            }
        }
        self::assertNotNull(self::$kernel);
        $command = new CommandTester((new Application(self::$kernel))->find('exponential:database:adopt'));
        $command->execute(['--apply' => true, '--backup-exists' => true], ['interactive' => false]);
        self::assertSame(0, $command->getStatusCode(), $command->getDisplay());
        self::ensureKernelShutdown();
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory !== '') {
            (new ExponentialDatabase($this->getConnection(), $directory))->drop();
        }
        parent::tearDown();
    }

    public function testContentType(): void
    {
        $service = $this->getRepository()->getContentTypeService();
        $folder = $service->loadContentTypeByIdentifier('folder');
        $before = $this->fetch('SELECT language_mask, initial_language_id FROM ezcontentclass WHERE id = 1 AND version = 0');
        $namesBefore = $this->fetch('SELECT * FROM ezcontentclass_name WHERE contentclass_id = 1');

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
            $this->fetch('SELECT language_mask, initial_language_id FROM ezcontentclass WHERE id = 1 AND version = 0')
        );
        self::assertEquals($namesBefore, $this->fetch('SELECT * FROM ezcontentclass_name WHERE contentclass_id = 1'));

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
            $this->fetch('SELECT * FROM ezcontentclass_attribute_ml WHERE language_id NOT IN (SELECT id FROM ezcontent_language)')
        );
    }

    public function testObjectStates(): void
    {
        $service = $this->getRepository()->getObjectStateService();
        $create = $service->newObjectStateGroupCreateStruct('stage');
        $create->defaultLanguageCode = 'eng-US';
        $create->names = ['eng-US' => 'Stage', 'gsw-CH' => 'Stand'];
        $create->descriptions = ['gsw-CH' => 'Text'];
        $group = $service->createObjectStateGroup($create);
        self::assertSame('Stand', $service->loadObjectStateGroup($group->id)->getName('gsw-CH'));
        self::assertSame([[self::GSW, 'Stand', 'Text']], $this->getStateRows(2, $group->id));
        self::assertEquals(
            [['language_mask' => 3]],
            $this->fetch('SELECT language_mask FROM ezcobj_state_group WHERE id = ' . $group->id)
        );
        self::assertCount(
            1,
            $this->fetch('SELECT * FROM ezcobj_state_group_language WHERE contentobject_state_group_id = ' . $group->id)
        );

        $create = $service->newObjectStateCreateStruct('new');
        $create->defaultLanguageCode = 'eng-US';
        $create->names = ['eng-US' => 'New', 'gsw-CH' => 'Nöi', 'ita-IT' => 'Nuovo'];
        $state = $service->createObjectState($group, $create);
        self::assertSame([[self::GSW, 'Nöi', ''], [self::ITA, 'Nuovo', '']], $this->getStateRows(1, $state->id));

        $update = $service->newObjectStateUpdateStruct();
        $update->names = ['eng-US' => 'New', 'gsw-CH' => 'Frisch'];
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
        $groups = $this->fetch('SELECT id FROM ezcobj_state_group');

        try {
            $service->createObjectStateGroup($create);
            self::fail('Not refused');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('gsw-CH cannot be the main language', $e->getMessage());
        }
        self::assertEquals($groups, $this->fetch('SELECT id FROM ezcobj_state_group'));
    }

    public function testLanguages(): void
    {
        $service = $this->getRepository()->getContentLanguageService();
        $existing = array_map('intval', $this->getConnection()->fetchFirstColumn('SELECT id FROM ezcontent_language'));
        for ($bit = 1; $bit <= 62; ++$bit) {
            if (!in_array(1 << $bit, $existing, true)) {
                $this->getConnection()->insert(
                    'ezcontent_language',
                    ['id' => 1 << $bit, 'locale' => sprintf('l%02d-XX', $bit), 'name' => 'Language ' . $bit, 'disabled' => 0]
                );
            }
        }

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

    /**
     * @return list<array<string, mixed>>
     */
    private function fetch(string $sql): array
    {
        return $this->getConnection()->fetchAllAssociative($sql);
    }

    private function getRepository(): Repository
    {
        $repository = self::getContainer()->get('test.' . Repository::class);
        self::assertInstanceOf(Repository::class, $repository);
        $repository->getPermissionResolver()->setCurrentUserReference(new UserReference(14));

        return $repository;
    }

    private function getConnection(): Connection
    {
        $connection = self::getContainer()->get('test.' . Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
