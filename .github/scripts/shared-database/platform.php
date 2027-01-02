<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

// The part of the platform, in the directory of the project. STEP: tables, work, last or rename. Ends at the first failure.
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Core\Repository\Values\User\UserReference;
use Symfony\Component\Dotenv\Dotenv;

const HIGHEST = 4611686018427387904;

require 'vendor/autoload.php';
(new Dotenv())->bootEnv('.env');
$kernel = new App\Kernel($_SERVER['APP_ENV'], (bool)$_SERVER['APP_DEBUG']);
$kernel->boot();
$connection = $kernel->getContainer()->get('doctrine')->getConnection();

if (getenv('STEP') === 'tables') {
    $names = [];
    foreach ($connection->createSchemaManager()->introspectTableNames() as $name) {
        $names[] = $name->getUnqualifiedName()->getValue();
    }
    sort($names);
    foreach ($names as $name) {
        echo strtolower($name), ' ', $connection->fetchOne('SELECT COUNT(*) FROM ' . $connection->quoteSingleIdentifier($name)), "\n";
    }
    exit;
}

$file = getenv('RESULTS') . '/state.json';
$state = json_decode((string)file_get_contents($file), true);
$high = $state['language'];
$checks = 0;
$check = static function (bool $isTrue, string $what) use (&$checks): void {
    if (!$isTrue) {
        throw new RuntimeException("Not true: $what");
    }
    echo "ok     $what\n";
    ++$checks;
};

$repository = $kernel->getContainer()->get('ibexa.api.repository');
$repository->getPermissionResolver()->setCurrentUserReference(new UserReference(14));
$contents = $repository->getContentService();
$name = static fn (int $id, string $language): string => (string)$contents->loadContent($id, [$language])->getFieldValue('name', $language);
$edit = static function (int $id, string $language, string $text) use ($contents): void {
    $draft = $contents->createContentDraft($contents->loadContentInfo($id));
    $update = $contents->newContentUpdateStruct();
    $update->initialLanguageCode = $language;
    $update->setField('name', $text, $language);
    $contents->publishVersion($contents->updateContent($draft->getVersionInfo(), $update)->getVersionInfo(), [$language]);
};
$search = static fn (string $text, string $language): array => array_map(
    static fn ($hit): int => $hit->valueObject->id,
    $repository->getSearchService()->findContentInfo(
        new Query(['query' => new Criterion\FullText($text), 'filter' => new Criterion\LanguageCode([$language], false)]),
        ['languages' => [$language], 'useAlwaysAvailable' => false]
    )->searchHits
);
$notice = static fn (): string => (string)$connection->fetchOne("SELECT value FROM ezsite_data WHERE name = 'exp-platform-changes'");

switch (getenv('STEP')) {
    case 'work':
        $check($name($state['content'], 'eng-GB') === 'Von Exponential, Größe Å', 'reads the content of Exponential');
        $check($repository->getContentLanguageService()->loadLanguage($high)->id === HIGHEST, "the language $high has the highest id");
        $check($name($state['high'], $high) === 'Hoechste Sprache eins', 'reads content in it');

        $before = $notice();
        $edit($state['content'], 'eng-GB', 'Edited by the platform');
        $check($name($state['content'], 'eng-GB') === 'Edited by the platform', 'edits the content');
        $check($notice() !== $before, 'and tells Exponential');
        $edit($state['high'], $high, 'Hoechste Sprache zwei');
        $check(
            $name($state['high'], $high) === 'Hoechste Sprache zwei' && $name($state['high'], 'eng-GB') === 'Highest language one',
            'edits content in the highest language, the other text stays'
        );

        $struct = $contents->newContentCreateStruct($repository->getContentTypeService()->loadContentTypeByIdentifier('folder'), $high);
        $struct->setField('name', 'Von der Plattform', $high);
        $location = $repository->getLocationService()->newLocationCreateStruct(2);
        $content = $contents->publishVersion($contents->createContent($struct, [$location])->getVersionInfo());
        $state['platform'] = $content->id;
        $check($name($content->id, $high) === 'Von der Plattform', 'makes content in it');
        $location = $repository->getLocationService()->loadLocation($contents->loadContentInfo($content->id)->mainLocationId);
        $aliases = iterator_to_array($repository->getURLAliasService()->listLocationAliases($location, false, $high));
        $check(count($aliases) === 1 && $aliases[0]->languageCodes === [$high], 'which has a URL alias');
        $check(in_array($content->id, $search('Plattform', $high), true), 'and is found by its text');
        $check(in_array($state['high'], $search('zwei', $high), true) && !in_array($state['high'], $search('Highest', $high), true), 'the edited content, too, not by its other text');

        $types = $repository->getContentTypeService();
        $type = $types->newContentTypeCreateStruct('highest_language');
        $type->mainLanguageCode = $high;
        $type->nameSchema = '<title>';
        $type->names = [$high => 'Hoechste Sprache', 'eng-GB' => 'Highest language'];
        $field = $types->newFieldDefinitionCreateStruct('title', 'ibexa_string');
        $field->names = [$high => 'Titel', 'eng-GB' => 'Title'];
        $field->position = 1;
        $type->addFieldDefinition($field);
        $field = $types->newFieldDefinitionCreateStruct('choice', 'ibexa_selection');
        $field->names = [$high => 'Auswahl', 'eng-GB' => 'Choice'];
        $field->position = 2;
        $options = [$high => ['eins', 'zwei'], 'eng-GB' => ['one', 'two']];
        $field->fieldSettings = ['isMultiple' => false, 'options' => $options[$high], 'multilingualOptions' => $options];
        $type->addFieldDefinition($field);
        $types->publishContentTypeDraft($types->createContentType($type, [$types->loadContentTypeGroup(1)]));
        $field = $types->loadContentTypeByIdentifier('highest_language', [$high])->getFieldDefinition('choice');
        $state['field'] = $field->id;
        $stored = $field->getFieldSettings()['multilingualOptions'] ?? [];
        $check($field->getName($high) === 'Auswahl' && ($stored[$high] ?? null) === $options[$high] && ($stored['eng-GB'] ?? null) === $options['eng-GB'], 'makes a content type with texts in both languages');
        break;
    case 'last':
        $check($name($state['content'], 'eng-GB') === 'Written by both', 'reads the last edit of Exponential');
        $check($contents->loadContentInfo($state['high'])->mainLanguageCode === $high, 'the content without its translation has the highest language');
        $check($contents->loadVersionInfoById($state['high'])->languageCodes === [$high], 'and no other');
        $fields = static function (string $identifier) use ($repository, $high): array {
            $type = $repository->getContentTypeService()->loadContentTypeByIdentifier($identifier, [$high]);
            $names = [];
            foreach ($type->getFieldDefinitions() as $field) {
                $names[$field->id] = $field->identifier . ' ' . $field->getName($high);
            }

            return $names;
        };
        $own = $fields('highest_language');
        $copy = $fields($state['copy']);
        $check(array_values($own) === ['title Titel', 'choice Auswahl'], 'the content type Exponential has stored has its fields');
        $check(array_values($copy) === array_values($own) && !array_intersect_key($copy, $own), 'and its copy has fields of its own');
        break;
    case 'rename':
        $edit($state['content'], 'eng-GB', 'Renamed by the platform');
        $check($name($state['content'], 'eng-GB') === 'Renamed by the platform', 'edits the content');
        break;
    default:
        throw new RuntimeException('No such step');
}
file_put_contents($file, json_encode($state));
echo "CHECKS $checks\n";
