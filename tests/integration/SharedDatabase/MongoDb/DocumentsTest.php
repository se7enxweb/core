<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase\MongoDb;

use Ibexa\Core\FieldType;

/**
 * What is in the database after both have written the same thing.
 */
final class DocumentsTest extends BaseSharedDatabaseTestCase
{
    /**
     * Fields only the platform has. Exponential reads the documents without them.
     */
    private const array ONLY_PLATFORM = ['ezcontentobject' => ['is_hidden'], 'ezkeyword_attribute_link' => ['version']];

    /**
     * Without a value the platform writes null to these, in every database. Exponential writes 0 and an empty text.
     */
    private const array NULL_ON_PLATFORM = ['data_float', 'data_text'];

    /**
     * MongoDB does not find 5 where "5" is stored: both have to write each field with the same type.
     */
    public function testBothWriteTheSameTypes(): void
    {
        $target = $this->publishInExponential(['title' => 'Target'])['object_id'];
        $picture = self::getFile('image.jpg');
        $document = self::getFile('image.png');
        $fromExponential = $this->publishInExponential([
            'title' => 'Twin',
            'body' => 'Text',
            'related' => [$target],
            'picture' => $picture . '|Text',
            'document' => $document . '|report.png',
            'keywords' => 'twin',
            'link' => 'https://example.com/twin|Text',
            'place' => self::PLACE,
            'number' => '5',
            'ratio' => '2.5',
            'flag' => '1',
            'day' => (string)strtotime('2026-12-30 00:00:00 UTC'),
            'moment' => (string)self::MOMENT,
        ])['object_id'];
        $fromPlatform = $this->publishOnPlatform([
            'title' => 'Twin',
            'body' => 'Text',
            'related' => new FieldType\RelationList\Value([$target]),
            'picture' => new FieldType\Image\Value(['inputUri' => $picture, 'fileName' => basename($picture), 'fileSize' => filesize($picture), 'alternativeText' => 'Text']),
            'document' => new FieldType\BinaryFile\Value(['inputUri' => $document, 'fileName' => 'report.png', 'fileSize' => filesize($document), 'mimeType' => 'image/png']),
            'keywords' => new FieldType\Keyword\Value(['twin']),
            'link' => new FieldType\Url\Value('https://example.com/twin', 'Text'),
            'place' => new FieldType\MapLocation\Value(['latitude' => 59.913889, 'longitude' => 10.752222, 'address' => 'Oslo']),
            'number' => 5,
            'ratio' => 2.5,
            'flag' => true,
            'day' => FieldType\Date\Value::fromString('2026-12-30'),
            'moment' => FieldType\DateAndTime\Value::fromTimestamp(self::MOMENT),
        ])->id;

        $documents = new StoredDocuments(self::getDatabaseUrl());
        $filters = [];
        foreach ([$fromExponential, $fromPlatform] as $side => $id) {
            $fieldIds = ['$in' => $documents->getValues('ezcontentobject_attribute', 'id', ['contentobject_id' => $id])];
            $nodeIds = $documents->getValues('ezcontentobject_tree', 'node_id', ['contentobject_id' => $id]);
            self::assertCount(13, $fieldIds['$in']);
            self::assertCount(1, $nodeIds);
            $filters[$side] = [
                'ezcontentobject' => ['id' => $id],
                'ezcontentobject_version' => ['contentobject_id' => $id],
                'ezcontentobject_name' => ['contentobject_id' => $id],
                'ezcontentobject_tree' => ['contentobject_id' => $id],
                'eznode_assignment' => ['contentobject_id' => $id],
                'ezcontentobject_link' => ['from_contentobject_id' => $id],
                'ezcobj_state_link' => ['contentobject_id' => $id],
                'ezurlalias_ml' => ['action' => 'eznode:' . $nodeIds[0]],
                'ezimagefile' => ['contentobject_attribute_id' => $fieldIds],
                'ezbinaryfile' => ['contentobject_attribute_id' => $fieldIds],
                'ezkeyword_attribute_link' => ['objectattribute_id' => $fieldIds],
                'ezurl_object_link' => ['contentobject_attribute_id' => $fieldIds],
                'ezgmaplocation' => ['contentobject_attribute_id' => $fieldIds],
            ];
        }

        $differences = [];
        foreach (array_keys($filters[0]) as $collection) {
            $this->addDifferences(
                $differences,
                $collection,
                $documents->getTypes($collection, $filters[0][$collection]),
                $documents->getTypes($collection, $filters[1][$collection])
            );
        }
        foreach (['title', 'body', 'related', 'picture', 'document', 'keywords', 'link', 'place', 'number', 'ratio', 'flag', 'day', 'moment'] as $i => $field) {
            $types = [];
            foreach ([$fromExponential, $fromPlatform] as $id) {
                $ids = $documents->getValues('ezcontentobject_attribute', 'id', ['contentobject_id' => $id]);
                $types[] = $documents->getTypes('ezcontentobject_attribute', ['id' => $ids[$i]]);
            }
            $this->addDifferences($differences, "ezcontentobject_attribute ($field)", ...$types);
        }
        self::assertSame([], $differences);
    }

    /**
     * Both take the ids from the same counters.
     */
    public function testIdsOneAfterTheOther(): void
    {
        $ids = $locationIds = [];
        for ($i = 0; $i < 3; ++$i) {
            $item = $this->publishInExponential(['title' => "Turn $i"]);
            $content = $this->publishOnPlatform(['title' => "Turn $i"]);
            array_push($ids, $item['object_id'], $content->id);
            array_push($locationIds, $item['node_id'], (int)$content->contentInfo->mainLocationId);
        }
        foreach ([$ids, $locationIds] as $list) {
            self::assertCount(6, array_unique($list));
            $sorted = $list;
            sort($sorted);
            self::assertSame($sorted, $list);
        }

        $documents = new StoredDocuments(self::getDatabaseUrl());
        foreach ([
            'ezcontentobject' => 'id',
            'ezcontentobject_version' => 'id',
            'ezcontentobject_tree' => 'node_id',
            'ezcontentobject_link' => 'id',
            'eznode_assignment' => 'id',
            'ezcontentclass' => 'id',
            'ezcontentclass_attribute' => 'id',
            'ezsection' => 'id',
            'ezrole' => 'id',
            'ezpolicy' => 'id',
            'ezurl' => 'id',
            'ezkeyword' => 'id',
        ] as $collection => $field) {
            $values = $documents->getValues($collection, $field);
            // Of these, an id is there once for each status or version
            if (!in_array($collection, ['ezcontentclass', 'ezcontentclass_attribute'], true)) {
                self::assertSame(count($values), count(array_unique($values)), $collection);
            }
        }
    }

    /**
     * @param string[] $differences
     * @param array<string, list<string>> $exponential
     * @param array<string, list<string>> $platform
     */
    private function addDifferences(
        array &$differences,
        string $collection,
        array $exponential,
        array $platform
    ): void {
        self::assertNotSame([], $exponential, "Exponential wrote nothing to $collection");
        self::assertNotSame([], $platform, "The platform wrote nothing to $collection");
        foreach ($exponential + $platform as $field => $unused) {
            if (in_array($field, self::ONLY_PLATFORM[$collection] ?? [], true)) {
                continue;
            }
            if (($platform[$field] ?? []) === ['null'] && str_starts_with($collection, 'ezcontentobject_attribute')
                && in_array($field, self::NULL_ON_PLATFORM, true)) {
                continue;
            }
            $types = [implode('|', $exponential[$field] ?? ['missing']), implode('|', $platform[$field] ?? ['missing'])];
            if ($types[0] !== $types[1]) {
                $differences[] = "$collection.$field: Exponential {$types[0]}, platform {$types[1]}";
            }
        }
    }
}
