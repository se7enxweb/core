<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase\MongoDb;

use DateTime;
use DateTimeZone;
use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\ContentTypeService;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Relation;
use Ibexa\Contracts\Core\Repository\Values\Content\VersionInfo;
use Ibexa\Core\FieldType;

/**
 * Items with versions, languages and a value of each type of field.
 */
final class ContentTest extends BaseSharedDatabaseTestCase
{
    public function testVersionsAndLanguagesOfExponential(): void
    {
        $id = $this->publishInExponential(['title' => 'First', 'body' => "One\nTwo"])['object_id'];
        $exponential = self::getExponential();
        $exponential->runStep('Content', ['mode' => 'update', 'object' => $id, 'language' => 'ger-DE', 'fields' => ['title' => 'Übersetzt']]);
        $exponential->runStep('Content', ['mode' => 'update', 'object' => $id, 'language' => 'eng-US', 'fields' => ['title' => 'Third']]);
        self::assertSame(4, $exponential->run('draft', [$id, 'ger-DE', ['title' => 'Entwurf']]));

        $contentService = $this->getService(ContentService::class);
        $contentInfo = $contentService->loadContentInfo($id);
        self::assertSame(['eng-US', 3, 'Third'], [$contentInfo->mainLanguageCode, $contentInfo->currentVersionNo, $contentInfo->name]);
        $versions = [];
        foreach ($contentService->loadVersions($contentInfo) as $version) {
            $languages = [...$version->languageCodes];
            sort($languages);
            $versions[$version->versionNo] = [$version->status, $version->initialLanguageCode, $languages, $version->getNames()];
            ksort($versions[$version->versionNo][3]);
        }
        ksort($versions);
        self::assertSame([
            1 => [VersionInfo::STATUS_ARCHIVED, 'eng-US', ['eng-US'], ['eng-US' => 'First']],
            2 => [VersionInfo::STATUS_ARCHIVED, 'ger-DE', ['eng-US', 'ger-DE'], ['eng-US' => 'First', 'ger-DE' => 'Übersetzt']],
            3 => [VersionInfo::STATUS_PUBLISHED, 'eng-US', ['eng-US', 'ger-DE'], ['eng-US' => 'Third', 'ger-DE' => 'Übersetzt']],
        ], array_slice($versions, 0, 3, true));
        // A draft of Exponential has the language it is made for. The others are added when it is published.
        self::assertSame([VersionInfo::STATUS_DRAFT, 'ger-DE', ['ger-DE']], array_slice($versions[4], 0, 3));

        $published = $this->loadContent($id);
        self::assertSame('Third', (string)$published->getFieldValue('title', 'eng-US'));
        self::assertSame('Übersetzt', (string)$published->getFieldValue('title', 'ger-DE'));
        self::assertSame("One\nTwo", (string)$published->getFieldValue('body', 'eng-US'));
        self::assertSame('First', (string)$this->loadContent($id, 1)->getFieldValue('title', 'eng-US'));

        // The draft of one is published by the other
        $draft = $this->loadContent($id, 4);
        self::assertSame('Entwurf', (string)$draft->getFieldValue('title', 'ger-DE'));
        $contentService->publishVersion($draft->versionInfo);
        $read = $this->readInExponential($id);
        self::assertSame(4, $read['current_version']);
        self::assertSame([3, 3, 3, 1], array_column($read['versions'], 'status'));
        self::assertSame('Entwurf', $read['names']['ger-DE']);
        self::assertSame('Entwurf', $read['versions'][4]['fields']['ger-DE']['title']);
        // The platform publishes the languages of the draft and, unlike Exponential, does not add the others, whatever
        // the database. They stay in the version before.
        self::assertSame(['ger-DE'], array_keys($read['names']));
        self::assertSame('Third', $read['versions'][3]['fields']['eng-US']['title']);
    }

    public function testVersionsAndLanguagesOfThePlatform(): void
    {
        $contentService = $this->getService(ContentService::class);
        $content = $this->publishOnPlatform(['title' => 'First', 'body' => "One\nTwo"]);
        foreach ([['ger-DE', 'Übersetzt'], ['eng-US', 'Third'], ['ger-DE', 'Entwurf']] as $i => [$language, $title]) {
            $struct = $contentService->newContentUpdateStruct();
            $struct->initialLanguageCode = $language;
            $struct->setField('title', $title, $language);
            $draft = $contentService->createContentDraft($content->contentInfo);
            $draft = $contentService->updateContent($draft->versionInfo, $struct);
            if ($i < 2) {
                $content = $contentService->publishVersion($draft->versionInfo);
            }
        }

        $read = $this->readInExponential($content->id);
        self::assertSame(['Third', 3, 'eng-US', 1], [$read['name'], $read['current_version'], $read['main_language'], $read['status']]);
        self::assertSame($content->contentInfo->remoteId, $read['remote_id']);
        self::assertSame(['eng-US' => 'Third', 'ger-DE' => 'Übersetzt'], $this->sort($read['names']));
        $versions = [];
        foreach ($read['versions'] as $number => $version) {
            $versions[$number] = [$version['status'], $version['initial_language'], $this->sort(array_map(static fn (array $fields): string => $fields['title'], $version['fields']))];
        }
        self::assertSame([
            1 => [3, 'eng-US', ['eng-US' => 'First']],
            2 => [3, 'ger-DE', ['eng-US' => 'First', 'ger-DE' => 'Übersetzt']],
            3 => [1, 'eng-US', ['eng-US' => 'Third', 'ger-DE' => 'Übersetzt']],
            4 => [0, 'ger-DE', ['eng-US' => 'Third', 'ger-DE' => 'Entwurf']],
        ], $versions);
        self::assertSame("One\nTwo", $read['versions'][3]['fields']['eng-US']['body']);

        $values = self::getExponential()->runStep('Content', ['mode' => 'update', 'object' => $content->id, 'language' => 'eng-US', 'fields' => ['title' => 'Fifth']]);
        self::assertSame(5, (int)$values['version']);
        self::assertSame('Fifth', (string)$this->loadContent($content->id)->getFieldValue('title', 'eng-US'));
        self::assertSame('Übersetzt', (string)$this->loadContent($content->id)->getFieldValue('title', 'ger-DE'));
    }

    public function testFieldsOfExponential(): void
    {
        $targets = [$this->publishInExponential(['title' => 'Target 1'])['object_id'], $this->publishInExponential(['title' => 'Target 2'])['object_id']];
        $picture = self::getFile('image.jpg');
        $document = self::getFile('image.png');
        $id = $this->publishInExponential([
            'title' => 'All fields',
            'related' => $targets,
            'picture' => $picture . '|A picture',
            'document' => $document . '|report.png',
            'keywords' => 'first word, Zweites Wort',
            'link' => 'https://example.com/a?b=1&c=2|Example',
            'place' => self::PLACE,
            'number' => '-42',
            'ratio' => '2.5',
            'flag' => '1',
            'day' => (string)strtotime('2026-12-30 00:00:00 UTC'),
            'moment' => (string)self::MOMENT,
        ])['object_id'];

        $content = $this->loadContent($id);
        self::assertSame($targets, array_map('intval', $this->getValue($content, 'related', FieldType\RelationList\Value::class)->destinationContentIds));
        $related = [];
        foreach ($this->getService(ContentService::class)->loadRelationList($content->versionInfo) as $item) {
            $relation = $item->getRelation();
            self::assertNotNull($relation);
            self::assertSame(Relation::FIELD, $relation->type);
            self::assertSame('related', $relation->sourceFieldDefinitionIdentifier);
            $related[] = $relation->getDestinationContentInfo()->id;
        }
        sort($related);
        self::assertSame($targets, $related);
        $reverse = $this->getService(ContentService::class)->loadReverseRelationList($this->loadContent($targets[0])->contentInfo);
        self::assertSame(1, $reverse->totalCount);

        $image = $this->getValue($content, 'picture', FieldType\Image\Value::class);
        $size = getimagesize($picture);
        self::assertNotFalse($size);
        self::assertSame(['A picture', $size[0], $size[1], filesize($picture)], [$image->alternativeText, (int)$image->width, (int)$image->height, (int)$image->fileSize]);
        self::assertStringStartsWith('/' . TestKernel::$varDirectory . '/', (string)$image->uri);
        self::assertFileEquals($picture, TestKernel::$exponentialDirectory . $image->uri);

        $file = $this->getValue($content, 'document', FieldType\BinaryFile\Value::class);
        self::assertSame(['report.png', 'image/png', filesize($document)], [$file->fileName, $file->mimeType, (int)$file->fileSize]);

        $keywords = $this->getValue($content, 'keywords', FieldType\Keyword\Value::class)->values;
        sort($keywords);
        self::assertSame(['Zweites Wort', 'first word'], $keywords);
        $link = $this->getValue($content, 'link', FieldType\Url\Value::class);
        self::assertSame(['https://example.com/a?b=1&c=2', 'Example'], [$link->link, $link->text]);
        $place = $this->getValue($content, 'place', FieldType\MapLocation\Value::class);
        self::assertSame([59.913889, 10.752222, 'Oslo'], [$place->latitude, $place->longitude, $place->address]);
        self::assertSame(-42, $this->getValue($content, 'number', FieldType\Integer\Value::class)->value);
        self::assertSame(2.5, $this->getValue($content, 'ratio', FieldType\Float\Value::class)->value);
        self::assertTrue($this->getValue($content, 'flag', FieldType\Checkbox\Value::class)->bool);
        self::assertSame('2026-12-30', $this->getValue($content, 'day', FieldType\Date\Value::class)->date?->format('Y-m-d'));
        self::assertSame(self::MOMENT, $this->getValue($content, 'moment', FieldType\DateAndTime\Value::class)->value?->getTimestamp());
    }

    public function testFieldsOfThePlatform(): void
    {
        $targets = [$this->publishOnPlatform(['title' => 'Target 1'])->id, $this->publishOnPlatform(['title' => 'Target 2'])->id];
        $picture = self::getFile('image.jpg');
        $document = self::getFile('image.png');
        $id = $this->publishOnPlatform($this->getPlatformFields($targets, $picture, $document))->id;

        $read = $this->readInExponential($id);
        $fields = $read['versions'][1]['fields']['eng-US'];
        self::assertSame(implode('-', $targets), $fields['related']);
        sort($read['relations']);
        self::assertSame($targets, $read['relations']);
        self::assertSame([$id], $this->readInExponential($targets[0])['reverse_relations']);
        $keywords = array_map('trim', explode(',', $fields['keywords']));
        sort($keywords);
        self::assertSame(['Zweites Wort', 'first word'], $keywords);
        self::assertSame('https://example.com/a?b=1&c=2|Example', $fields['link']);
        self::assertSame(self::PLACE, $fields['place']);
        self::assertSame(
            [-42, 2.5, 1, strtotime('2026-12-30 00:00:00 UTC'), self::MOMENT],
            [(int)$fields['number'], (float)$fields['ratio'], (int)$fields['flag'], (int)$fields['day'], (int)$fields['moment']]
        );

        $size = getimagesize($picture);
        self::assertNotFalse($size);
        $image = self::getExponential()->run('read_file', [$id, 'eng-US', 'picture']);
        // The platform puts a prefix of its own before the name of a new image
        self::assertStringEndsWith('-' . basename($picture), $image['name']);
        unset($image['name']);
        self::assertSame(
            ['text' => 'A picture', 'width' => $size[0], 'height' => $size[1], 'sha1' => sha1_file($picture)],
            $image
        );
        self::assertSame(
            ['name' => 'report.png', 'type' => 'image/png', 'size' => filesize($document), 'sha1' => sha1_file($document)],
            self::getExponential()->run('read_file', [$id, 'eng-US', 'document'])
        );
    }

    /**
     * What one writes, the other changes: nothing of the fields it does not touch may be lost.
     */
    public function testEachChangesTheOther(): void
    {
        $target = $this->publishInExponential(['title' => 'Target'])['object_id'];
        $picture = self::getFile('image.jpg');
        $fromPlatform = $this->publishOnPlatform($this->getPlatformFields([$target], $picture, self::getFile('image.png')))->id;
        $before = $this->readInExponential($fromPlatform)['versions'][1]['fields']['eng-US'];
        self::getExponential()->runStep('Content', ['mode' => 'update', 'object' => $fromPlatform, 'language' => 'eng-US', 'fields' => ['title' => 'Changed']]);
        $content = $this->loadContent($fromPlatform);
        self::assertSame('Changed', $content->getName());
        self::assertSame('A picture', $this->getValue($content, 'picture', FieldType\Image\Value::class)->alternativeText);
        self::assertSame('Oslo', $this->getValue($content, 'place', FieldType\MapLocation\Value::class)->address);
        self::assertSame([$target], array_map('intval', $this->getValue($content, 'related', FieldType\RelationList\Value::class)->destinationContentIds));

        $contentService = $this->getService(ContentService::class);
        $struct = $contentService->newContentUpdateStruct();
        $struct->setField('title', 'Changed again', 'eng-US');
        $contentService->publishVersion(
            $contentService->updateContent($contentService->createContentDraft($content->contentInfo)->versionInfo, $struct)->versionInfo
        );
        $read = $this->readInExponential($fromPlatform);
        self::assertSame('Changed again', $read['name']);
        $after = $read['versions'][3]['fields']['eng-US'];
        foreach (['related', 'keywords', 'link', 'place', 'number', 'ratio', 'flag', 'day', 'moment'] as $field) {
            self::assertSame($before[$field], $after[$field], $field);
        }
        self::assertSame(sha1_file($picture), self::getExponential()->run('read_file', [$fromPlatform, 'eng-US', 'picture'])['sha1']);
        self::assertSame([$target], $read['relations']);
    }

    public function testContentTypeOfThePlatform(): void
    {
        $service = $this->getService(ContentTypeService::class);
        $identifier = 'platform_type_' . time();
        $struct = $service->newContentTypeCreateStruct($identifier);
        $struct->mainLanguageCode = 'eng-US';
        $struct->names = ['eng-US' => 'Platform type', 'ger-DE' => 'Plattformtyp'];
        $struct->nameSchema = '<headline>';
        $struct->isContainer = true;
        foreach (['headline' => 'ibexa_string', 'amount' => 'ibexa_integer', 'also' => 'ibexa_object_relation_list'] as $name => $type) {
            $field = $service->newFieldDefinitionCreateStruct($name, $type);
            $field->names = ['eng-US' => ucfirst($name)];
            $field->position = count($struct->fieldDefinitions) + 1;
            $struct->addFieldDefinition($field);
        }
        $service->publishContentTypeDraft($service->createContentType($struct, [$service->loadContentTypeGroupByIdentifier('Content')]));

        self::getExponential()->run('clear_class_identifiers');

        $target = $this->publishInExponential(['title' => 'Target'])['object_id'];
        $id = $this->publishInExponential(['headline' => 'By Exponential', 'amount' => '7', 'also' => [$target]], null, $identifier)['object_id'];
        $content = $this->loadContent($id);
        self::assertSame('By Exponential', $content->getName());
        self::assertSame(7, $this->getValue($content, 'amount', FieldType\Integer\Value::class)->value);
        self::assertSame([$target], array_map('intval', $this->getValue($content, 'also', FieldType\RelationList\Value::class)->destinationContentIds));

        $type = $service->loadContentTypeByIdentifier(self::TYPE);
        self::assertSame(['Shared item', 'Gemeinsames Objekt'], [$type->getName('eng-US'), $type->getName('ger-DE')]);
        self::assertSame(
            ['ibexa_string', 'ibexa_text', 'ibexa_object_relation_list', 'ibexa_image', 'ibexa_binaryfile', 'ibexa_keyword', 'ibexa_url', 'ibexa_gmap_location', 'ibexa_integer', 'ibexa_float', 'ibexa_boolean', 'ibexa_date', 'ibexa_datetime'],
            array_map(static fn ($definition): string => $definition->fieldTypeIdentifier, $type->getFieldDefinitions()->toArray())
        );
    }

    /**
     * @param int[] $targets
     *
     * @return array<string, mixed>
     */
    private function getPlatformFields(
        array $targets,
        string $picture,
        string $document
    ): array {
        return [
            'title' => 'All fields',
            'related' => new FieldType\RelationList\Value($targets),
            'picture' => new FieldType\Image\Value([
                'inputUri' => $picture,
                'fileName' => basename($picture),
                'fileSize' => filesize($picture),
                'alternativeText' => 'A picture',
            ]),
            'document' => new FieldType\BinaryFile\Value([
                'inputUri' => $document,
                'fileName' => 'report.png',
                'fileSize' => filesize($document),
                'mimeType' => 'image/png',
            ]),
            'keywords' => new FieldType\Keyword\Value(['first word', 'Zweites Wort']),
            'link' => new FieldType\Url\Value('https://example.com/a?b=1&c=2', 'Example'),
            'place' => new FieldType\MapLocation\Value(['latitude' => 59.913889, 'longitude' => 10.752222, 'address' => 'Oslo']),
            'number' => -42,
            'ratio' => 2.5,
            'flag' => true,
            'day' => new FieldType\Date\Value(new DateTime('2026-12-30', new DateTimeZone('UTC'))),
            'moment' => FieldType\DateAndTime\Value::fromTimestamp(self::MOMENT),
        ];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function getValue(
        Content $content,
        string $field,
        string $class
    ): object {
        $value = $content->getFieldValue($field, 'eng-US');
        self::assertInstanceOf($class, $value);

        return $value;
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    private function sort(array $values): array
    {
        ksort($values);

        return $values;
    }
}
