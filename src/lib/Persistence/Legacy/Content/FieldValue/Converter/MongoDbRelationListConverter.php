<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter;

use Ibexa\Contracts\Core\Persistence\Content\Type;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway as ContentTypeGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * @internal
 */
final class MongoDbRelationListConverter extends RelationListConverter
{
    /** @var Storage */
    private $storage;

    public function __construct(Storage $storage)
    {
        $this->storage = $storage;
    }

    /**
     * @param mixed[] $destinationContentIds
     *
     * @return array<int|string, mixed>
     */
    protected function getRelationXmlHashFromDB(array $destinationContentIds): array
    {
        if ($destinationContentIds === []) {
            return [];
        }

        $ids = array_map('intval', array_values($destinationContentIds));
        [$contents, $locations, $types] = $this->storage->readAtOnce(fn (): array => [
            $contents = $this->storage->findColumns(
                ContentGateway::CONTENT_ITEM_TABLE,
                ['id', 'remote_id', 'current_version', 'content_type_id'],
                ['id' => ['in' => $ids]]
            ),
            $this->storage->findColumns(
                LocationGateway::CONTENT_TREE_TABLE,
                ['contentobject_id', 'node_id', 'parent_node_id'],
                ['contentobject_id' => ['in' => $ids], 'node_id' => ['sameAs' => 'main_node_id']]
            ),
            $this->storage->findColumns(
                ContentTypeGateway::CONTENT_TYPE_TABLE,
                ['id', 'identifier'],
                [
                    'id' => ['in' => array_values(array_unique(array_column($contents, 'content_type_id')))],
                    'status' => Type::STATUS_DEFINED,
                ]
            ),
        ]);
        $locations = array_column($locations, null, 'contentobject_id');
        $identifiers = array_column($types, 'identifier', 'id');

        $rows = [];
        foreach ($contents as $content) {
            $location = $locations[$content['id']] ?? null;
            $rows[$content['id']][] = [
                'ibexa_content_remote_id' => $content['remote_id'],
                'ibexa_content_current_version' => $content['current_version'],
                'ibexa_content_content_type_id' => $content['content_type_id'],
                'ibexa_content_tree_node_id' => $location['node_id'] ?? null,
                'ibexa_content_tree_parent_node_id' => $location['parent_node_id'] ?? null,
                'ibexa_content_type_identifier' => $identifiers[$content['content_type_id']] ?? null,
            ];
        }

        return $rows;
    }
}
