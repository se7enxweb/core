<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\Content\FieldValue\Converter;

use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\RelationListConverter;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldValue;
use Ibexa\Tests\Core\Persistence\Legacy\TestCase;
use SimpleXMLElement;

/**
 * @covers \Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\RelationListConverter
 */
final class RelationListDatabaseTest extends TestCase
{
    /**
     * The stored list has all attributes of an item.
     */
    public function testRelationsAreStoredWithAllAttributes(): void
    {
        $this->insertSharedDatabaseFixture();
        $value = new FieldValue();
        $value->data = ['destinationContentIds' => [14, 987654, 4]];
        $value->sortKey = false;
        $stored = new StorageFieldValue();
        (new RelationListConverter($this->getDatabaseConnection()))->toStorageValue($value, $stored);

        $items = (new SimpleXMLElement($stored->dataText))->xpath('relation-list/relation-item');
        self::assertIsArray($items);
        self::assertCount(2, $items);
        foreach ([14, 4] as $position => $contentId) {
            $row = $this->getDatabaseConnection()->fetchAssociative(
                'SELECT c.current_version, c.content_type_id, c.remote_id, t.node_id, t.parent_node_id, ct.identifier'
                . ' FROM ibexa_content c'
                . ' INNER JOIN ibexa_content_tree t ON t.contentobject_id = c.id AND t.node_id = t.main_node_id'
                . ' INNER JOIN ibexa_content_type ct ON ct.id = c.content_type_id AND ct.status = 0'
                . ' WHERE c.id = ' . $contentId
            );
            self::assertIsArray($row);
            $attributes = [];
            foreach ($items[$position]->attributes() as $name => $attribute) {
                $attributes[$name] = (string)$attribute;
            }
            self::assertEquals([
                'priority' => $position + 1,
                'contentobject-id' => $contentId,
                'contentobject-version' => $row['current_version'],
                'node-id' => $row['node_id'],
                'parent-node-id' => $row['parent_node_id'],
                'contentclass-id' => $row['content_type_id'],
                'contentclass-identifier' => $row['identifier'],
                'contentobject-remote-id' => $row['remote_id'],
            ], $attributes);
        }
    }

    public function testItemWithoutLocationIsStoredWithoutVersion(): void
    {
        $this->insertSharedDatabaseFixture();
        $connection = $this->getDatabaseConnection();
        $connection->executeStatement('DELETE FROM ibexa_content_tree WHERE contentobject_id = 14');
        $row = $connection->fetchAssociative(
            'SELECT c.content_type_id, c.remote_id, ct.identifier FROM ibexa_content c'
            . ' INNER JOIN ibexa_content_type ct ON ct.id = c.content_type_id AND ct.status = 0 WHERE c.id = 14'
        );
        self::assertIsArray($row);

        $value = new FieldValue();
        $value->data = ['destinationContentIds' => [14]];
        $value->sortKey = false;
        $stored = new StorageFieldValue();
        (new RelationListConverter($connection))->toStorageValue($value, $stored);

        $items = (new SimpleXMLElement($stored->dataText))->xpath('relation-list/relation-item');
        self::assertIsArray($items);
        self::assertCount(1, $items);
        $attributes = [];
        foreach ($items[0]->attributes() as $name => $attribute) {
            $attributes[$name] = (string)$attribute;
        }
        self::assertEquals([
            'priority' => 1,
            'contentobject-id' => 14,
            'contentclass-id' => $row['content_type_id'],
            'contentclass-identifier' => $row['identifier'],
            'contentobject-remote-id' => $row['remote_id'],
        ], $attributes);
    }
}
