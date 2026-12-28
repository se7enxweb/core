<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\User\Policy;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\MongoDbRelationListConverter;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldValue;
use Ibexa\Core\Persistence\Legacy\User\Role\LimitationHandler\MongoDbObjectStateHandler;
use Ibexa\Core\Persistence\Legacy\User\Role\LimitationHandler\ObjectStateHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use SimpleXMLElement;

#[CoversClass(MongoDbRelationListConverter::class)]
#[CoversClass(MongoDbObjectStateHandler::class)]
final class ConverterTest extends BaseGatewayComparisonTestCase
{
    /**
     * Exponential keeps all these attributes in the stored list.
     */
    public function testRelationsAreStoredWithAllAttributes(): void
    {
        $value = new FieldValue();
        $value->data = ['destinationContentIds' => [14, 987654, 4]];
        $value->sortKey = false;
        $stored = new StorageFieldValue();
        (new MongoDbRelationListConverter($this->storage))->toStorageValue($value, $stored);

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

    public function testStatesOfAPolicyAreSplitByGroup(): void
    {
        $limitations = [];
        foreach ([
            new ObjectStateHandler($this->getDatabaseConnection()),
            new MongoDbObjectStateHandler($this->storage),
        ] as $handler) {
            $policy = new Policy(['limitations' => ['State' => ['1', '2']]]);
            $handler->toLegacy($policy);
            $limitations[] = $policy->limitations;
        }

        self::assertNotSame(['State' => ['1', '2']], $limitations[0]);
        self::assertSame($limitations[0], $limitations[1]);
    }
}
