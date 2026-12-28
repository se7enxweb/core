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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

#[CoversClass(RelationListConverter::class)]
#[Group('fieldType')]
#[Group('relationlist')]
final class RelationListDatabaseTest extends TestCase
{
    public function testToStorageValueHasTheAttributesOfTheRelatedContent(): void
    {
        $connection = $this->getDatabaseConnection();
        $connection->insert('ibexa_content_type', [
            'id' => 57,
            'status' => 0,
            'identifier' => 'person',
            'contentobject_name' => '<name>',
            'remote_id' => 'class-remote',
        ]);
        $connection->insert('ibexa_content', [
            'id' => 193,
            'content_type_id' => 57,
            'current_version' => 4,
            'remote_id' => 'content-remote',
        ]);
        // Content in the trash has no location
        $connection->insert('ibexa_content', [
            'id' => 194,
            'content_type_id' => 57,
            'current_version' => 1,
            'remote_id' => 'trashed-remote',
        ]);
        $connection->insert('ibexa_content_tree', [
            'node_id' => 195,
            'main_node_id' => 195,
            'parent_node_id' => 2,
            'contentobject_id' => 193,
            'path_string' => '/1/2/195/',
            'remote_id' => 'location-remote',
        ]);

        $value = new FieldValue();
        $value->data = ['destinationContentIds' => [194, 193, 9999]];
        $storageValue = new StorageFieldValue();

        (new RelationListConverter($connection))->toStorageValue($value, $storageValue);

        self::assertXmlStringEqualsXmlString(
            '<related-objects><relation-list>' .
            '<relation-item priority="1" contentobject-id="194" contentobject-version="1" contentclass-id="57"' .
            ' contentclass-identifier="person" contentobject-remote-id="trashed-remote"/>' .
            '<relation-item priority="2" contentobject-id="193" contentobject-version="4" node-id="195"' .
            ' parent-node-id="2" contentclass-id="57" contentclass-identifier="person"' .
            ' contentobject-remote-id="content-remote"/>' .
            '</relation-list></related-objects>',
            $storageValue->dataText
        );
    }
}
